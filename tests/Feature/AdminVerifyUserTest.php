<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Volt\Volt;
use Tests\TestCase;

class AdminVerifyUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_admins_can_verify_a_users_email_by_hand(): void
    {
        Event::fake([Verified::class]);
        $admin = tap(User::factory()->create()->forceFill(['role' => User::ROLE_ADMIN]))->save();
        $user = User::factory()->unverified()->create();

        Volt::actingAs($admin)->test('admin.users')->call('verifyEmail', $user->id);

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        Event::assertDispatched(Verified::class);
    }

    public function test_verifying_an_already_verified_user_changes_nothing(): void
    {
        $admin = tap(User::factory()->create()->forceFill(['role' => User::ROLE_ADMIN]))->save();
        $user = User::factory()->create(['email_verified_at' => now()->subYear()]);
        $before = $user->email_verified_at->timestamp;

        Volt::actingAs($admin)->test('admin.users')->call('verifyEmail', $user->id);

        $this->assertSame($before, $user->fresh()->email_verified_at->timestamp);
    }

    public function test_moderators_cannot_verify_users(): void
    {
        $moderator = tap(User::factory()->create()->forceFill(['role' => User::ROLE_MODERATOR]))->save();
        $user = User::factory()->unverified()->create();

        Volt::actingAs($moderator)->test('admin.users')->assertForbidden();

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }
}
