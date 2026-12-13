<?php

namespace App\Services;

use App\Models\Expansion;
use App\Models\FileVersion;
use App\Models\User;
use App\Models\Zone;
use App\Notifications\UploadAwaitingReview;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Stores mesh and doors files and keeps each zone's Site file pinned.
 *
 * Files are stored once per content hash and never overwritten, so a
 * version's download link keeps working after it is superseded.
 */
class FileLibrary
{
    /**
     * MQ2Nav meshes start with these four bytes.
     */
    public const MESH_MAGIC = 'TESM';

    /**
     * Check that a file on disk is a valid file of the given type.
     *
     * Returns an error message, or null when the file is fine.
     */
    public function problemWith(string $type, string $path): ?string
    {
        if (! is_file($path) || filesize($path) === 0) {
            return 'The file is empty.';
        }

        if ($type === 'mesh') {
            $handle = @fopen($path, 'rb');
            if (!$handle) {
                return 'Could not open file for reading.';
            }
            $magic = fread($handle, 4);
            fclose($handle);

            return $magic === self::MESH_MAGIC
                ? null
                : 'This is not an MQ2Nav .navmesh file (it is missing the TESM header).';
        }

        if ($type === 'doors') {
            $content = @file_get_contents($path);
            if ($content === false) {
                return 'Could not read doors file content.';
            }
            $doors = json_decode($content, true);

            return is_array($doors) && array_is_list($doors)
                ? null
                : 'This is not a valid doors file (expected a JSON list of doors).';
        }

        return 'Unknown file type.';
    }

    /**
     * Store a file as a new version of a zone's mesh or doors file.
     *
     * @param  array{source: string, status?: string, user?: ?User, notes?: ?string, original_name?: ?string, depot_commit?: ?string, official?: bool, created_at?: ?\DateTimeInterface}  $attributes
     */
    public function store(Zone $zone, string $type, string $path, array $attributes): FileVersion
    {
        if (! array_key_exists($type, config('mqmesh.types'))) {
            throw new InvalidArgumentException("Unknown file type [{$type}].");
        }

        if ($problem = $this->problemWith($type, $path)) {
            throw new InvalidArgumentException($problem);
        }

        try {
            $sha256 = hash_file('sha256', $path);
            $extension = config("mqmesh.types.{$type}.extension");
            $storedPath = sprintf('%s/%s/%s.%s', substr($sha256, 0, 2), substr($sha256, 2, 2), $sha256, $extension);

            $disk = Storage::disk('meshes');

            if (!$disk->exists($storedPath)) {
                $stream = fopen($path, 'rb');
                if (!$stream) {
                    throw new \RuntimeException("Could not open file stream for $path");
                }
                $disk->writeStream($storedPath, $stream);
                fclose($stream);
            }

            $file = DB::transaction(function () use ($zone, $type, $path, $attributes, $sha256, $storedPath) {
                $version = FileVersion::where('zone_id', $zone->id)->where('type', $type)->lockForUpdate()->max('version') ?? 0;

                $file = FileVersion::create([
                    'zone_id' => $zone->id,
                    'type' => $type,
                    'version' => $version + 1,
                    'user_id' => $attributes['user']?->id ?? null,
                    'source' => $attributes['source'],
                    'status' => $attributes['status'] ?? FileVersion::STATUS_PENDING,
                    'is_official' => false,
                    'path' => $storedPath,
                    'original_name' => $attributes['original_name'] ?? null,
                    'size' => filesize($path),
                    'md5' => md5_file($path),
                    'sha256' => $sha256,
                    'notes' => $attributes['notes'] ?? null,
                    'depot_commit' => $attributes['depot_commit'] ?? null,
                ]);

                if ($createdAt = $attributes['created_at'] ?? null) {
                    $file->forceFill(['created_at' => $createdAt])->save();
                }

                if ($attributes['official'] ?? false) {
                    $this->makeSiteFile($file);
                }

                return $file;
            });

            if ($file->status === FileVersion::STATUS_PENDING) {
                $this->notifyModerators($file);
            }

            Log::info("Successfully stored $type file for zone {$zone->short_name} (version {$file->version})");
            return $file;

        } catch (\Exception $e) {
            Log::error("Failed to store $type file for zone {$zone->short_name}: " . $e->getMessage(), [
                'exception' => $e,
                'zone' => $zone->id,
                'path' => $path
            ]);
            throw $e;
        }
    }

    /**
     * Email every moderator and admin about a new upload waiting for review.
     * Sent after the response so a slow mail server never holds up the upload.
     */
    private function notifyModerators(FileVersion $file): void
    {
        dispatch(function () use ($file) {
            $moderators = User::whereIn('role', [User::ROLE_MODERATOR, User::ROLE_ADMIN])
                ->whereKeyNot($file->user_id)
                ->get();

            Notification::send($moderators, new UploadAwaitingReview($file));
        })->afterResponse();
    }

    /**
     * Make a version the zone's Site file, retiring the previous one.
     */
    public function makeSiteFile(FileVersion $file, ?User $by = null): void
    {
        DB::transaction(function () use ($file, $by) {
            FileVersion::where('zone_id', $file->zone_id)
                ->where('type', $file->type)
                ->where('is_official', true)
                ->whereKeyNot($file->id)
                ->update(['is_official' => false, 'status' => FileVersion::STATUS_SUPERSEDED]);

            $file->forceFill([
                'is_official' => true,
                'status' => FileVersion::STATUS_APPROVED,
                'reviewed_by' => $by?->id ?? $file->reviewed_by,
                'reviewed_at' => $by ? now() : $file->reviewed_at,
            ])->save();

            // The zone counts as updated when its Site file changed (the depot
            // commit date on import), or now when an admin swaps it by hand.
            $zone = $file->zone;
            $zone->timestamps = false;
            $zone->forceFill(['updated_at' => $by ? now() : $file->created_at])->save();
        });

        // Imports rebuild the old updaters' feeds once at the end; a swap made
        // on the website rebuilds them straight away.
        if ($by) {
            app(LegacyFeeds::class)->write();
        }
    }

    /**
     * Move a zone, and with it every mesh and doors version, to another expansion.
     * Stored files are named by their hash, so only the zone row changes; the
     * old updaters' feeds carry the expansion, so they are rebuilt straight away.
     *
     * @return bool Whether the zone changed expansion
     */
    public function moveZone(Zone $zone, Expansion $expansion): bool
    {
        if ($zone->expansion_id === $expansion->id) {
            return false;
        }

        $zone->update(['expansion_id' => $expansion->id]);
        $zone->setRelation('expansion', $expansion);
        app(LegacyFeeds::class)->write();

        return true;
    }

    /**
     * The absolute path of a stored version.
     */
    public function absolutePath(FileVersion $file): string
    {
        return Storage::disk('meshes')->path($file->path);
    }
}
