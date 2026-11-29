<?php

use App\Models\Expansion;
use App\Models\FileVersion;
use App\Models\Report;
use App\Models\Zone;
use App\Services\FileLibrary;
use App\Services\LegacyFeeds;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Volt\Component;

new class extends Component {
    public Zone $zone;

    public ?int $reportingId = null;

    public string $reportReason = '';

    public string $moveTo = '';

    public string $newName = '';

    public function mount(Zone $zone): void
    {
        $this->zone = $zone->load('expansion');
    }

    public function rendering($view): void
    {
        $view->title($this->zone->name);
    }

    /**
     * Every version of the zone's files the current user may see, Site file first.
     */
    #[Computed]
    public function files()
    {
        $user = Auth::user();

        return $this->zone->versions()
            ->with(['user', 'reviewer'])
            ->withCount(['reports' => fn ($q) => $q->open()])
            ->siteFirst()
            ->get()
            ->filter(fn (FileVersion $file) => $file->isVisibleTo($user))
            ->groupBy('type');
    }

    public function openReport(int $fileId): void
    {
        abort_unless(Auth::check(), 403);
        $this->reportingId = $fileId;
        $this->reportReason = '';
        $this->modal('report')->show();
    }

    public function submitReport(): void
    {
        abort_unless(Auth::check(), 403);
        $this->validate(['reportReason' => ['required', 'string', 'min:10', 'max:2000']], [], ['reportReason' => 'reason']);

        $file = $this->zone->versions()->findOrFail($this->reportingId);

        if (RateLimiter::tooManyAttempts('report:'.Auth::id(), 10)) {
            $this->addError('reportReason', 'You have sent a lot of reports in the last hour. Please try again later.');

            return;
        }

        RateLimiter::hit('report:'.Auth::id(), 3600);

        Report::create(['file_version_id' => $file->id, 'user_id' => Auth::id(), 'reason' => $this->reportReason]);

        $this->modal('report')->close();
        Flux::toast(variant: 'success', text: 'Thanks. A moderator will take a look.');
    }

    public function makeSiteFile(int $fileId, FileLibrary $library): void
    {
        Gate::authorize('admin');

        $file = $this->zone->versions()->findOrFail($fileId);
        $library->makeSiteFile($file, Auth::user());

        unset($this->files);
        Flux::toast(variant: 'success', text: "Version {$file->version} is now the Site file.");
    }

    /**
     * Every expansion in release order, for the move menu.
     */
    #[Computed]
    public function expansions()
    {
        return Expansion::orderBy('sort_order')->get();
    }

    public function openMove(): void
    {
        Gate::authorize('admin');

        $this->moveTo = $this->zone->expansion->code;
        $this->resetErrorBag('moveTo');
        $this->modal('move-expansion')->show();
    }

    /**
     * Move the zone, and with it every mesh and doors file, to another expansion.
     */
    public function moveExpansion(FileLibrary $library): void
    {
        Gate::authorize('admin');

        $this->validate(['moveTo' => ['required', 'string', 'exists:expansions,code']], [], ['moveTo' => 'expansion']);

        $expansion = Expansion::where('code', $this->moveTo)->firstOrFail();

        $library->moveZone($this->zone, $expansion);

        $this->modal('move-expansion')->close();
        Flux::toast(variant: 'success', text: "{$this->zone->name} is now under {$expansion->name}.");
    }

    public function openRename(): void
    {
        Gate::authorize('admin');

        $this->newName = $this->zone->name;
        $this->resetErrorBag('newName');
        $this->modal('rename-zone')->show();
    }

    /**
     * Change the zone's displayed name. The short name is the zone's file name
     * in EverQuest (poknowledge for poknowledge.zone), so it never changes.
     */
    public function rename(LegacyFeeds $feeds): void
    {
        Gate::authorize('admin');

        $this->newName = trim($this->newName);
        $this->validate(['newName' => ['required', 'string', 'max:255']], [], ['newName' => 'name']);

        if ($this->newName !== $this->zone->name) {
            $this->zone->update(['name' => $this->newName]);
            // The old updaters' feeds carry the name too.
            $feeds->write();
        }

        $this->modal('rename-zone')->close();
        Flux::toast(variant: 'success', text: "Renamed to {$this->zone->name}.");
    }

    public function hide(int $fileId): void
    {
        Gate::authorize('moderate');

        $file = $this->zone->versions()->where('is_official', false)->findOrFail($fileId);
        $file->forceFill([
            'status' => FileVersion::STATUS_REJECTED,
            'rejection_reason' => 'Hidden by a moderator.',
            'reviewed_by' => Auth::id(),
            'reviewed_at' => now(),
        ])->save();

        unset($this->files);
        Flux::toast(text: "Version {$file->version} is hidden.");
    }
}; ?>

<div class="space-y-8">
    <flux:breadcrumbs>
        <flux:breadcrumbs.item :href="route('zones.index')" wire:navigate>Zones</flux:breadcrumbs.item>
        <flux:breadcrumbs.item :href="route('zones.index', ['exp' => [$zone->expansion->code]])" wire:navigate>{{ $zone->expansion->name }}</flux:breadcrumbs.item>
        <flux:breadcrumbs.item>{{ $zone->name }}</flux:breadcrumbs.item>
    </flux:breadcrumbs>

    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ $zone->name }}</flux:heading>
            <div class="mt-2 flex flex-wrap items-center gap-2 text-sm text-zinc-500">
                <span
                    x-data="{ copied: false }"
                    x-on:click="navigator.clipboard.writeText('{{ $zone->short_name }}'); copied = true; setTimeout(() => copied = false, 1500)"
                    class="cursor-pointer rounded-md bg-zinc-100 px-2 py-0.5 font-mono text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300"
                    title="Copy short name"
                ><span x-text="copied ? 'copied!' : '{{ $zone->short_name }}'"></span></span>
                <flux:badge size="sm">{{ $zone->expansion->name }}{{ $zone->expansion->year ? ' · '.$zone->expansion->year : '' }}</flux:badge>
                @if ($zone->eq_zone_id)
                    <span>Zone ID {{ $zone->eq_zone_id }}</span>
                @endif
            </div>
        </div>

        <div class="flex items-center gap-1.5">
            <flux:button variant="primary" icon="arrow-up-tray" :href="route('uploads.create', ['zone' => $zone->short_name])" wire:navigate>
                Upload a version
            </flux:button>
            @can('admin')
                <flux:dropdown align="end">
                    <flux:button variant="ghost" icon="ellipsis-vertical" aria-label="Zone actions" />
                    <flux:menu>
                        <flux:menu.item icon="pencil-square" wire:click="openRename">Rename zone…</flux:menu.item>
                        <flux:menu.item icon="arrows-right-left" wire:click="openMove">Move to expansion…</flux:menu.item>
                    </flux:menu>
                </flux:dropdown>
            @endcan
        </div>
    </div>

    @foreach (config('mqmesh.types') as $type => $meta)
        @php
            $all = $this->files->get($type, collect());
            $site = $all->firstWhere('is_official', true);
            $community = $all->where('is_official', false)->where('status', '!=', 'superseded');
            $history = $all->where('status', 'superseded');
        @endphp

        <section class="space-y-3">
            <div class="flex items-baseline justify-between gap-4">
                <flux:heading size="lg" level="2">{{ $meta['label'] }} <span class="font-mono text-sm font-normal text-zinc-500">{{ sprintf($meta['download_name'], $zone->short_name) }}</span></flux:heading>
                @if ($community->count())
                    <span class="text-sm text-zinc-500">{{ $community->count() }} community {{ Str::plural('version', $community->count()) }}</span>
                @endif
            </div>

            @if (! $site && $community->isEmpty())
                <div class="rounded-xl border border-dashed border-zinc-300 px-6 py-8 text-center text-sm text-zinc-500 dark:border-zinc-700">
                    No {{ strtolower($meta['label']) }} file for this zone yet.
                    <a href="{{ route('uploads.create', ['zone' => $zone->short_name, 'type' => $type]) }}" class="text-accent-content underline" wire:navigate>Be the first to upload one.</a>
                </div>
            @endif

            <div class="space-y-3">
                @foreach (collect([$site])->filter()->concat($community) as $file)
                    @include('partials.file-card', ['file' => $file, 'zone' => $zone])
                @endforeach
            </div>

            @if ($history->isNotEmpty())
                <details class="group rounded-xl border border-zinc-200 dark:border-zinc-800">
                    <summary class="flex cursor-pointer list-none items-center gap-2 px-4 py-3 text-sm text-zinc-600 dark:text-zinc-400">
                        <flux:icon name="chevron-right" variant="micro" class="transition group-open:rotate-90" />
                        {{ $history->count() }} older Site {{ Str::plural('file', $history->count()) }}
                    </summary>
                    <div class="divide-y divide-zinc-100 border-t border-zinc-200 dark:divide-zinc-800 dark:border-zinc-800">
                        @foreach ($history as $old)
                            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-2.5 text-sm">
                                <span class="font-medium">v{{ $old->version }}</span>
                                <span class="text-zinc-500">{{ $old->created_at->format('M j, Y') }}</span>
                                <span class="text-zinc-500">{{ $old->humanSize() }}</span>
                                <span class="font-mono text-xs text-zinc-500">{{ $old->md5 }}</span>
                                <flux:spacer />
                                <flux:button size="xs" variant="ghost" icon="arrow-down-tray" :href="route('files.download', $old)">Download</flux:button>
                                @auth
                                    @if ($old->generatorUrl())
                                        <flux:button size="xs" variant="ghost" icon="cube" :href="$old->generatorUrl()" target="_blank">View Mesh</flux:button>
                                    @endif
                                @endauth
                            </div>
                        @endforeach
                    </div>
                </details>
            @endif
        </section>
    @endforeach

    @can('admin')
        <flux:modal name="rename-zone" class="md:w-[28rem]">
            <form wire:submit="rename" class="space-y-5">
                <div>
                    <flux:heading size="lg">Rename zone</flux:heading>
                    <flux:subheading>Changes the name shown on the site and in the updaters' feeds. The short name stays {{ $zone->short_name }}, the zone's file name in EverQuest.</flux:subheading>
                </div>
                <flux:input wire:model="newName" label="Display name" />
                <flux:input :value="$zone->short_name" label="Short name" disabled />
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary">Save</flux:button>
                </div>
            </form>
        </flux:modal>

        <flux:modal name="move-expansion" class="md:w-[28rem]">
            <form wire:submit="moveExpansion" class="space-y-5">
                <div>
                    <flux:heading size="lg">Move to another expansion</flux:heading>
                    <flux:subheading>Moves {{ $zone->name }} and all of its mesh and doors files. The updaters' feeds are rebuilt right away.</flux:subheading>
                </div>
                <flux:select wire:model="moveTo" label="Expansion">
                    @foreach ($this->expansions as $expansion)
                        <flux:select.option value="{{ $expansion->code }}">{{ $expansion->name }}{{ $expansion->year ? ' ('.$expansion->year.')' : '' }}</flux:select.option>
                    @endforeach
                </flux:select>
                <div class="flex justify-end gap-2">
                    <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                    <flux:button type="submit" variant="primary">Move</flux:button>
                </div>
            </form>
        </flux:modal>
    @endcan

    <flux:modal name="report" class="md:w-[28rem]">
        <form wire:submit="submitReport" class="space-y-5">
            <div>
                <flux:heading size="lg">Report a problem</flux:heading>
                <flux:subheading>Tell the moderators what's wrong with this file, such as a spot where navigation gets stuck.</flux:subheading>
            </div>
            <flux:textarea wire:model="reportReason" label="What's wrong?" rows="4" />
            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Cancel</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">Send report</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
