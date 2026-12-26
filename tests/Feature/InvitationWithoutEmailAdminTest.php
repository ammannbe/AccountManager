<?php

namespace Tests\Feature;

use App\Accounts\Invitations;
use App\Connectors\EmbyConnector;
use App\Enums\AuditAction;
use App\Enums\ModeratorLevel;
use App\Filament\Resources\AccountInvitations\AccountInvitationResource;
use App\Filament\Resources\AccountInvitations\Pages\ListAccountInvitations;
use App\Models\AccountInvitation;
use App\Models\AuditLog;
use App\Models\Service;
use App\Models\User;
use App\Notifications\InvitationCreated;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Creating invitations without an email address in the panel: the switch «Require email
 * confirmation» follows the services, switching it off is refused for services that need an address
 * (form and server), the shorter default validity, the copy dialog, the badge and the moderators.
 */
class InvitationWithoutEmailAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Service $recipes;

    private Service $emby;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->fakeIdentityProvider();
        Filament::setCurrentPanel('admin');
        $this->admin = User::factory()->admin()->create(['name' => 'Test Admin']);
        $this->recipes = Service::factory()->create(['name' => 'Recipes', 'position' => 1]);
        $this->emby = Service::factory()->create([
            'key' => 'emby',
            'name' => 'Emby',
            'requires_email' => false,
            'moderators_may_grant' => true,
            'position' => 2,
            'connector' => EmbyConnector::KEY,
            'connector_config' => ['base_url' => 'http://emby.test:8096', 'api_key' => 'emby-key', 'template_user' => '0_VORLAGE'],
        ]);
    }

    private function moderator(ModeratorLevel $level = ModeratorLevel::Invite): User
    {
        $user = User::factory()->create(['name' => 'Test Moderator', 'oidc_sub' => 'sub-mod-'.$level->value]);
        $user->moderator_level = $level;
        $user->save();

        return $user;
    }

    public function test_the_switch_defaults_to_off_when_no_preselected_service_needs_an_address(): void
    {
        $this->emby->update(['invitation_default' => true]);
        $this->actingAs($this->admin);

        Livewire::test(ListAccountInvitations::class)
            ->mountAction('createInvitation')
            ->assertActionDataSet(['service_ids' => [$this->emby->id], 'requires_email' => false, 'validity_days' => 7])
            ->assertMountedActionModalSee(['Require email confirmation', 'the link is the only proof']);
    }

    public function test_the_switch_follows_the_chosen_services(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListAccountInvitations::class)
            ->mountAction('createInvitation')
            ->assertActionDataSet(['service_ids' => [], 'requires_email' => true, 'validity_days' => 14])
            ->fillForm(['service_ids' => [$this->emby->id]])
            ->assertActionDataSet(['requires_email' => false, 'validity_days' => 7])
            ->fillForm(['service_ids' => [$this->emby->id, $this->recipes->id]])
            ->assertActionDataSet(['requires_email' => true, 'validity_days' => 14]);
    }

    public function test_creating_one_without_email_stores_it_and_shows_the_warning_with_the_link(): void
    {
        $this->actingAs($this->admin);
        $other = User::factory()->admin()->create(['name' => 'Other Admin']);

        Livewire::test(ListAccountInvitations::class)
            ->callAction('createInvitation', ['note' => 'For grandpa', 'service_ids' => [$this->emby->id], 'requires_email' => false, 'validity_days' => 7])
            ->assertHasNoActionErrors()
            ->assertActionMounted('showLink')
            ->assertMountedActionModalSee('without an email the link is the only proof');

        $invitation = AccountInvitation::query()->sole();
        $this->assertFalse($invitation->requires_email);
        $this->assertFalse($invitation->needsEmail());
        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestamp(), $invitation->expires_at->getTimestamp(), 5);
        $this->assertFalse(AuditLog::query()->where('action', AuditAction::InvitationCreated)->sole()->context['requires_email']);
        Notification::assertSentTo($other, InvitationCreated::class, fn (InvitationCreated $mail): bool => str_contains((string) json_encode($mail->toMail($other)->toArray()), 'Without an email address'));

        $this->get(AccountInvitationResource::getUrl())->assertOk()->assertSee('For grandpa')->assertSee('without email');
    }

    public function test_switching_it_off_for_a_service_that_needs_an_address_is_refused_in_the_form(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListAccountInvitations::class)
            ->callAction('createInvitation', ['service_ids' => [$this->emby->id, $this->recipes->id], 'requires_email' => false, 'validity_days' => 14])
            ->assertHasActionErrors(['requires_email']);

        $this->assertSame(0, AccountInvitation::query()->count());
    }

    public function test_the_server_refuses_it_for_services_that_need_an_address_no_services_or_a_preset_address(): void
    {
        $this->actingAs($this->admin);
        $invitations = app(Invitations::class);

        foreach ([
            ['service_ids' => [$this->recipes->id, $this->emby->id], 'requires_email' => false],
            ['service_ids' => [], 'requires_email' => '0'],
            ['service_ids' => [$this->emby->id], 'requires_email' => false, 'email' => 'someone@example.test'],
        ] as $data) {
            try {
                $invitations->create($data);
                $this->fail('Created an invitation without email for '.json_encode($data));
            } catch (\DomainException) {
                // expected
            }
        }

        $this->assertSame(0, AccountInvitation::query()->count());
    }

    public function test_the_server_derives_the_mode_from_the_services_and_honours_an_explicit_on(): void
    {
        $this->actingAs($this->admin);
        $invitations = app(Invitations::class);

        [$auto] = $invitations->create(['service_ids' => [$this->emby->id]]);
        [$on] = $invitations->create(['service_ids' => [$this->emby->id], 'requires_email' => true]);
        [$withEmailService] = $invitations->create(['service_ids' => [$this->recipes->id]]);
        [$empty] = $invitations->create(['service_ids' => []]);

        $this->assertFalse($auto->requires_email);
        $this->assertEqualsWithDelta(now()->addDays(7)->getTimestamp(), $auto->expires_at->getTimestamp(), 5);
        $this->assertTrue($on->requires_email);
        $this->assertEqualsWithDelta(now()->addDays(14)->getTimestamp(), $on->expires_at->getTimestamp(), 5);
        $this->assertTrue($withEmailService->requires_email);
        $this->assertTrue($empty->requires_email);

        config(['invitations.lifetime_days_no_email' => 3]);
        [$short] = $invitations->create(['service_ids' => [$this->emby->id]]);
        $this->assertEqualsWithDelta(now()->addDays(3)->getTimestamp(), $short->expires_at->getTimestamp(), 5);
    }

    public function test_moderators_of_level_1_create_them_only_for_services_they_may_offer(): void
    {
        $moderator = $this->moderator();
        $this->actingAs($moderator);

        Livewire::test(ListAccountInvitations::class)
            ->callAction('createInvitation', ['service_ids' => [$this->emby->id], 'requires_email' => false, 'validity_days' => 7])
            ->assertHasNoActionErrors();
        $this->assertFalse(AccountInvitation::query()->sole()->requires_email);

        $hidden = Service::factory()->create(['name' => 'Hidden', 'requires_email' => false]);
        $this->expectException(AuthorizationException::class);
        app(Invitations::class)->create(['service_ids' => [$hidden->id], 'requires_email' => false]);
    }

    public function test_extending_uses_the_default_of_the_mode(): void
    {
        $this->actingAs($this->admin);
        [$invitation] = app(Invitations::class)->create(['service_ids' => [$this->emby->id]]);

        Livewire::test(ListAccountInvitations::class)
            ->mountTableAction('extend', $invitation)
            ->assertTableActionDataSet(['validity_days' => 7]);
    }
}
