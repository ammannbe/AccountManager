<?php

namespace Tests\Feature;

use App\Enums\InvitationStatus;
use App\Enums\ModeratorLevel;
use App\Filament\Resources\AccountInvitations\AccountInvitationResource;
use App\Filament\Resources\AccountInvitations\Pages\ListAccountInvitations;
use App\Filament\Resources\Services\Pages\EditService;
use App\Models\AccountInvitation;
use App\Models\Registration;
use App\Models\Service;
use App\Models\User;
use App\Notifications\ConfirmInvitation;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The panel «Invitations»: creating with the copy dialog, the preselected services, the actions and
 * what moderators may do with crafted requests.
 */
class AccountInvitationAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Service $recipes;

    private Service $media;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->fakeIdentityProvider();
        Filament::setCurrentPanel('admin');
        $this->admin = User::factory()->admin()->create(['name' => 'Test Admin']);
        $this->recipes = Service::factory()->create(['name' => 'Recipes', 'invitation_default' => true, 'position' => 1]);
        $this->media = Service::factory()->create(['name' => 'Media', 'moderators_may_grant' => true, 'position' => 2]);
    }

    private function moderator(ModeratorLevel $level = ModeratorLevel::Invite): User
    {
        $user = User::factory()->create(['name' => 'Test Moderator', 'oidc_sub' => 'sub-mod-'.$level->value]);
        $user->moderator_level = $level;
        $user->save();

        return $user;
    }

    /**
     * @param  Testable<ListAccountInvitations>  $livewire
     */
    private function shownUrl(Testable $livewire): string
    {
        $livewire->assertActionMounted('showLink');
        /** @var ListAccountInvitations $page */
        $page = $livewire->instance();
        $url = $page->mountedActions[0]['arguments']['url'] ?? null;
        $this->assertIsString($url);

        return $url;
    }

    public function test_the_form_preselects_the_invitation_defaults_and_the_default_validity(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ListAccountInvitations::class)
            ->mountAction('createInvitation')
            ->assertActionDataSet(['service_ids' => [$this->recipes->id], 'validity_days' => 14])
            ->assertMountedActionModalSee(['Recipes', 'Media', '6 months', 'Username']);
    }

    public function test_creating_shows_the_link_once_in_a_copy_dialog(): void
    {
        $this->actingAs($this->admin);

        $livewire = Livewire::test(ListAccountInvitations::class)
            ->callAction('createInvitation', [
                'note' => 'For the neighbour',
                'service_ids' => [$this->media->id],
                'validity_days' => 30,
            ])
            ->assertHasNoActionErrors();

        $url = $this->shownUrl($livewire);
        $livewire->assertMountedActionModalSee($url);
        $token = basename($url);

        $invitation = AccountInvitation::query()->sole();
        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
        $this->assertSame([$this->media->id], $invitation->services()->pluck('services.id')->all());
        $this->assertSame('For the neighbour', $invitation->note);
        $this->assertNull($invitation->email);

        // Later the list never shows it again.
        $this->get(AccountInvitationResource::getUrl())->assertOk()->assertSee('For the neighbour')->assertDontSee($token);
        $this->get($url)->assertOk();
    }

    public function test_new_link_extend_resend_and_revoke_from_the_list(): void
    {
        $this->actingAs($this->admin);
        $created = Livewire::test(ListAccountInvitations::class)->callAction('createInvitation', ['service_ids' => [], 'validity_days' => 7]);
        $first = basename($this->shownUrl($created));
        $invitation = AccountInvitation::query()->sole();

        $renewed = Livewire::test(ListAccountInvitations::class)->callAction(TestAction::make('newLink')->table($invitation));
        $second = basename($this->shownUrl($renewed));
        $this->assertNotSame($first, $second);
        $this->assertSame(hash('sha256', $second), $this->reload($invitation)->token_hash);

        Livewire::test(ListAccountInvitations::class)
            ->assertActionHidden(TestAction::make('resendConfirmation')->table($invitation))
            ->callAction(TestAction::make('extend')->table($invitation), ['validity_days' => 90]);
        $this->assertEqualsWithDelta(now()->addDays(90)->getTimestamp(), $this->reload($invitation)->expires_at->getTimestamp(), 5);

        // Somebody entered an address: the confirmation can be sent again.
        auth()->logout();
        $this->post(route('invitations.join.store', ['token' => $second]), [
            'first_name' => 'Anna', 'last_name' => 'Muster', 'email' => 'anna.muster@example.test',
            'rendered_at' => Crypt::encryptString((string) now()->subSeconds(5)->getTimestamp()),
        ])->assertRedirect(route('invitations.join.sent'));
        $this->actingAs($this->admin);

        Livewire::test(ListAccountInvitations::class)
            ->assertTableColumnStateSet('status', InvitationStatus::Open, $invitation)
            ->assertSee('Waiting for the email confirmation')
            ->callAction(TestAction::make('resendConfirmation')->table($invitation));
        Notification::assertSentTimes(ConfirmInvitation::class, 2);

        Livewire::test(ListAccountInvitations::class)->callAction(TestAction::make('revoke')->table($invitation));
        $this->assertNotNull($this->reload($invitation)->revoked_at);
        $this->assertSame(0, Registration::query()->whereNull('confirmed_at')->count());

        Livewire::test(ListAccountInvitations::class)
            ->assertActionHidden(TestAction::make('revoke')->table($invitation))
            ->assertActionHidden(TestAction::make('newLink')->table($invitation))
            ->filterTable('status', InvitationStatus::Revoked->value)
            ->assertCanSeeTableRecords([$invitation])
            ->filterTable('status', InvitationStatus::Open->value)
            ->assertCanNotSeeTableRecords([$invitation]);
    }

    public function test_the_status_filter(): void
    {
        $make = function (array $attributes): AccountInvitation {
            $invitation = new AccountInvitation;
            $invitation->forceFill(['token_hash' => hash('sha256', AccountInvitation::newToken()), 'created_by' => $this->admin->id, 'expires_at' => now()->addDay(), ...$attributes])->save();

            return $invitation;
        };
        $open = $make([]);
        $expired = $make(['expires_at' => now()->subDay()]);
        $redeemed = $make(['completed_at' => now(), 'completed_user_id' => $this->admin->id]);
        $revoked = $make(['revoked_at' => now()]);
        $this->actingAs($this->admin);

        foreach ([[InvitationStatus::Open, $open], [InvitationStatus::Expired, $expired], [InvitationStatus::Completed, $redeemed], [InvitationStatus::Revoked, $revoked]] as [$status, $record]) {
            Livewire::test(ListAccountInvitations::class)
                ->filterTable('status', $status->value)
                ->assertCanSeeTableRecords([$record])
                ->assertCanNotSeeTableRecords(array_values(array_filter([$open, $expired, $redeemed, $revoked], fn (AccountInvitation $other): bool => $other->isNot($record))));
        }
    }

    public function test_moderators_get_neither_the_username_nor_locked_services_also_with_crafted_data(): void
    {
        $this->actingAs($this->moderator());

        Livewire::test(ListAccountInvitations::class)
            ->mountAction('createInvitation')
            ->assertActionDataSet(['service_ids' => []])
            ->assertMountedActionModalDontSee(['Recipes', 'Username'])
            ->assertMountedActionModalSee('Media');

        // A crafted username is dropped (hidden field), a crafted service is refused.
        Livewire::test(ListAccountInvitations::class)
            ->callAction('createInvitation', ['first_name' => 'Anna', 'last_name' => 'Muster', 'username' => 'anna.crafted', 'service_ids' => [$this->media->id], 'validity_days' => 14])
            ->assertHasNoActionErrors();
        $this->assertNull(AccountInvitation::query()->sole()->username);

        Livewire::test(ListAccountInvitations::class)
            ->callAction('createInvitation', ['service_ids' => [$this->recipes->id], 'validity_days' => 14])
            ->assertHasActionErrors(['service_ids']);
        $this->assertSame(1, AccountInvitation::query()->count());
    }

    public function test_the_quota_and_a_manual_provider_disable_creating(): void
    {
        config(['invitations.max_open_per_moderator' => 1]);
        $moderator = $this->moderator();
        $this->actingAs($moderator);

        Livewire::test(ListAccountInvitations::class)->assertActionEnabled('createInvitation')->callAction('createInvitation', ['validity_days' => 14]);
        Livewire::test(ListAccountInvitations::class)->assertActionDisabled('createInvitation');
        $this->assertSame(1, AccountInvitation::query()->count());

        $this->actingAs($this->admin);
        Livewire::test(ListAccountInvitations::class)->assertActionEnabled('createInvitation');
        $this->fakeIdentityProvider(manages: false);
        Livewire::test(ListAccountInvitations::class)->assertActionDisabled('createInvitation');
    }

    public function test_the_list_names_the_existing_account_when_the_names_differ(): void
    {
        $person = User::factory()->create(['name' => 'Other Name']);
        $invitation = new AccountInvitation;
        $invitation->forceFill(['created_by' => $this->admin->id, 'first_name' => 'Anna', 'last_name' => 'Muster', 'expires_at' => now()->addDay(), 'completed_at' => now(), 'completed_user_id' => $person->id])->save();
        $this->actingAs($this->admin);

        Livewire::test(ListAccountInvitations::class)
            ->assertCanSeeTableRecords([$invitation])
            ->assertSee('Other Name')
            ->assertSee('Name differs from the invitation');
    }

    public function test_admins_set_the_invitation_default_of_a_service(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(EditService::class, ['record' => $this->media->getRouteKey()])
            ->assertFormFieldVisible('invitation_default')
            ->fillForm(['invitation_default' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($this->media->fresh()?->invitation_default);
        $this->assertFalse(Service::factory()->create()->invitation_default);
    }

    private function reload(AccountInvitation $invitation): AccountInvitation
    {
        return AccountInvitation::query()->findOrFail($invitation->id);
    }
}
