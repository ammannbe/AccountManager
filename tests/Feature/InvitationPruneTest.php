<?php

namespace Tests\Feature;

use App\Models\AccountInvitation;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\PendingCommand;
use Tests\Concerns\InvitesPersons;
use Tests\Fakes\FakeIdentityProvider;
use Tests\TestCase;

/**
 * invitations:prune: unredeemed invitations go after the grace period, nothing a redeemed one created.
 */
class InvitationPruneTest extends TestCase
{
    use InvitesPersons, RefreshDatabase;

    private FakeIdentityProvider $provider;

    private User $admin;

    private Service $recipes;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->provider = $this->fakeIdentityProvider();
        $this->admin = User::factory()->admin()->create(['email' => 'admin@example.test']);
        $this->recipes = Service::factory()->create(['key' => 'recipes', 'access_group' => 'svc-recipes']);
    }

    public function test_pruning_deletes_only_unredeemed_invitations_after_the_grace_period(): void
    {
        [$expiredLong, $tokenLong] = $this->invite();
        [$expiredShort] = $this->invite();
        [$revokedLong] = $this->invite();
        [$open] = $this->invite();

        // A redeemed one with everything it created.
        [$redeemed, $token] = $this->invite();
        $this->join($token);
        $this->post(route('registrations.confirm', ['token' => $this->confirmToken()]))->assertOk();
        $person = User::query()->where('email', 'anna.muster@example.test')->sole();

        $this->join($tokenLong, ['email' => 'pending@example.test']);
        $expiredLong->forceFill(['expires_at' => now()->subDays(15)])->save();
        $expiredShort->forceFill(['expires_at' => now()->subDays(13)])->save();
        $revokedLong->forceFill(['revoked_at' => now()->subDays(15)])->save();
        $redeemed->forceFill(['expires_at' => now()->subDays(500), 'completed_at' => now()->subDays(400)])->save();

        $command = $this->artisan('invitations:prune');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertSuccessful()->run();

        $this->assertNull($expiredLong->fresh());
        $this->assertNull($revokedLong->fresh());
        $this->assertNotNull($expiredShort->fresh());
        $this->assertNotNull($open->fresh());
        $this->assertDatabaseMissing('registrations', ['email' => 'pending@example.test']);
        $this->assertDatabaseMissing('account_invitation_service', ['account_invitation_id' => $expiredLong->id]);

        // Redeemed invitations stay as a log without the link; the person and its accounts are untouched.
        $this->assertNotNull($redeemed->fresh());
        $this->assertNull($this->reload($redeemed)->token_hash);
        $this->assertNotNull($person->fresh());
        $this->assertSame($person->oidc_sub, $this->provider->users()[0]->id);
        $this->assertSame(1, ServiceAccount::query()->where('user_id', $person->id)->count());
        $this->assertSame($person->id, $this->reload($redeemed)->completed_user_id);
    }

    public function test_the_prune_is_scheduled_daily(): void
    {
        $command = $this->artisan('schedule:list');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->expectsOutputToContain('invitations:prune')->assertSuccessful();
    }

    private function reload(AccountInvitation $invitation): AccountInvitation
    {
        return AccountInvitation::query()->findOrFail($invitation->id);
    }
}
