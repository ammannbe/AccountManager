<?php

namespace Tests\Feature;

use App\Auth\Permissions;
use App\Avatars\Avatars;
use App\Connectors\EmbyConnector;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Enums\AvatarSource;
use App\Enums\ModeratorLevel;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\AuditLog;
use App\Models\AvatarSync;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\FakesEmby;
use Tests\Concerns\MakesImages;
use Tests\Fakes\FakeIdentityProvider;
use Tests\TestCase;

/**
 * Avatar actions on the person page and the avatar column: who may do what (admins, level 2 for the
 * persons they manage), checked again on the server.
 */
class AvatarAdminTest extends TestCase
{
    use FakesEmby, MakesImages, RefreshDatabase;

    private User $admin;

    private User $level1;

    private User $level2;

    private User $person;

    private FakeIdentityProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('local');
        $this->fakeEmby();
        Filament::setCurrentPanel('admin');
        $this->provider = $this->fakeIdentityProvider();
        $this->admin = User::factory()->admin()->create(['name' => 'Test Admin']);
        $this->level1 = User::factory()->create(['name' => 'Test Level One']);
        $this->level1->forceFill(['moderator_level' => ModeratorLevel::Invite])->save();
        $this->level2 = User::factory()->create(['name' => 'Test Level Two']);
        $this->level2->forceFill(['moderator_level' => ModeratorLevel::Manage])->save();
        $this->person = User::factory()->create(['name' => 'Test Person', 'oidc_sub' => 'sub-person']);
    }

    /**
     * @return Testable<EditUser>
     */
    private function page(User $record): Testable
    {
        return Livewire::test(EditUser::class, ['record' => $record->getRouteKey()]);
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadData(?string $bytes = null, bool $consent = true): array
    {
        return ['avatar' => UploadedFile::fake()->createWithContent('bild.png', $bytes ?? $this->pngBytes()), 'consent' => $consent];
    }

    public function test_an_admin_uploads_with_the_consent_of_the_person(): void
    {
        $this->actingAs($this->admin);

        $this->page($this->person)
            ->assertActionVisible('uploadAvatar')
            ->callAction('uploadAvatar', $this->uploadData())
            ->assertHasNoActionErrors()
            ->assertNotified('Avatar saved');

        $this->person->refresh();
        $this->assertSame(AvatarSource::Staff, $this->person->avatar_source);
        $this->assertNotNull($this->person->avatar_consent_at);
        $this->assertSame(['set sub-person'], $this->provider->pictureCalls);

        $audit = AuditLog::query()->where('action', AuditAction::AvatarSet)->sole();
        $this->assertSame($this->admin->id, $audit->actor_id);
        $this->assertSame(['source' => 'staff', 'consent' => true], $audit->context);
    }

    public function test_the_consent_and_a_real_picture_are_required(): void
    {
        $this->actingAs($this->admin);

        $this->page($this->person)->callAction('uploadAvatar', $this->uploadData(consent: false))->assertHasActionErrors(['consent']);
        $this->page($this->person)->callAction('uploadAvatar', $this->uploadData('<svg xmlns="http://www.w3.org/2000/svg"/>'));
        $this->page($this->person)->callAction('uploadAvatar', $this->uploadData($this->pngHeaderClaiming(30000, 30000)));

        $this->assertNull($this->person->refresh()->avatar_path);
        $this->assertSame([], $this->provider->pictureCalls);
    }

    public function test_level_2_manages_the_avatars_of_the_persons_it_manages(): void
    {
        $this->actingAs($this->level2);

        $this->page($this->person)->callAction('uploadAvatar', $this->uploadData())->assertHasNoActionErrors();
        $this->assertTrue($this->person->refresh()->hasAvatar());

        $this->page($this->person)
            ->assertActionVisible('redistributeAvatar')
            ->assertActionHidden('confirmAvatarConsent')
            ->assertActionHidden('importEmbyAvatar')
            ->callAction('redistributeAvatar')
            ->assertNotified('Avatar queued for 1 target(s)');

        // Moderation: remove a picture of a person it manages.
        $path = (string) $this->person->refresh()->avatar_path;
        $this->page($this->person)->callAction('removeAvatar');

        $this->assertFalse($this->person->refresh()->hasAvatar());
        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame(['set sub-person', 'set sub-person', 'remove sub-person'], $this->provider->pictureCalls);
        $this->assertSame($this->level2->id, AuditLog::query()->where('action', AuditAction::AvatarRemoved)->sole()->actor_id);
    }

    public function test_level_2_never_touches_admins_itself_or_higher_levels_also_with_crafted_calls(): void
    {
        app(Avatars::class)->store($this->admin, $this->pngBytes(), AvatarSource::Person, consent: true);
        $path = (string) $this->admin->refresh()->avatar_path;
        $this->actingAs($this->level2);

        $this->assertFalse(Permissions::canManageAvatar($this->level2, $this->admin));
        $this->assertFalse(Permissions::canManageAvatar($this->level2, $this->level2));
        $this->assertFalse(Permissions::canManageAvatar($this->level1));
        $this->assertTrue(Permissions::canManageAvatar($this->level2, $this->person));

        // The page of an admin (and the own one) does not open for level 2, and the server check of
        // the actions refuses a crafted call as well.
        $this->get(EditUser::getUrl(['record' => $this->admin]))->assertForbidden();
        $this->get(EditUser::getUrl(['record' => $this->level2]))->assertForbidden();
        $this->assertThrows(fn () => Permissions::authorize(Permissions::MANAGE_AVATARS, $this->admin), AuthorizationException::class);
        $this->assertThrows(fn () => Permissions::authorize(Permissions::MANAGE_AVATARS, $this->level2), AuthorizationException::class);

        $this->assertSame($path, $this->admin->refresh()->avatar_path);
        $this->assertTrue(Storage::disk('local')->exists($path));
        $this->assertSame(0, AuditLog::query()->where('action', AuditAction::AvatarRemoved)->count());
    }

    public function test_level_1_cannot_open_the_person_page(): void
    {
        $this->actingAs($this->level1);

        $this->get(EditUser::getUrl(['record' => $this->person]))->assertForbidden();
    }

    public function test_only_admins_take_over_from_emby_and_confirm_the_consent(): void
    {
        $emby = Service::factory()->create([
            'key' => 'emby',
            'access_group' => null,
            'connector' => EmbyConnector::KEY,
            'connector_config' => ['base_url' => self::EMBY_URL, 'api_key' => 'emby-key', 'template_user' => '0_VORLAGE'],
        ]);
        $embyUser = $this->addEmbyUser('test.person');
        $this->embyImages[$embyUser['Id']] = $this->pngBytes(256, 256);
        ServiceAccount::factory()->for($this->person)->for($emby)->create(['status' => AccountStatus::Active, 'external_id' => $embyUser['Id']]);

        $this->actingAs($this->level2);
        $this->page($this->person)->assertActionHidden('importEmbyAvatar');
        $this->page($this->person)->call('mountAction', 'importEmbyAvatar')->call('callMountedAction');
        $this->assertFalse($this->person->refresh()->hasAvatar());

        $this->actingAs($this->admin);
        $this->page($this->person)->callAction('importEmbyAvatar')->assertNotified('Avatar taken over');

        $this->person->refresh();
        $this->assertSame(AvatarSource::Emby, $this->person->avatar_source);
        $this->assertNull($this->person->avatar_consent_at);
        $this->assertSame(0, AvatarSync::query()->count());

        $this->page($this->person)
            ->assertSee('consent open (not distributed)')
            ->assertActionHidden('redistributeAvatar')
            ->assertActionVisible('confirmAvatarConsent');

        $this->actingAs($this->level2);
        $this->page($this->person)->assertActionHidden('confirmAvatarConsent');
        $this->page($this->person)->call('mountAction', 'confirmAvatarConsent')->call('callMountedAction');
        $this->assertNull($this->person->refresh()->avatar_consent_at);

        $this->actingAs($this->admin);
        $this->page($this->person)->callAction('confirmAvatarConsent')->assertNotified('Consent confirmed');

        $this->assertNotNull($this->person->refresh()->avatar_consent_at);
        $this->assertSame(['set sub-person'], $this->provider->pictureCalls);
        // The other Emby user (here the same one it came from) gets it as well.
        $this->assertSame(2, AvatarSync::query()->count());
    }

    public function test_the_list_and_the_person_page_show_the_avatar_or_the_initials(): void
    {
        app(Avatars::class)->store($this->person, $this->pngBytes(), AvatarSource::Person, consent: true);
        $url = (string) app(Avatars::class)->url($this->person->refresh());
        $this->actingAs($this->admin);

        Livewire::test(ListUsers::class)
            ->assertSee($url, false)
            ->assertSee('data:image/svg+xml;base64,', false);

        $this->page($this->person)->assertSee($url, false)->assertSee('Avatar: Uploaded by the person');
        $this->get($url)->assertOk();
    }
}
