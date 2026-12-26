<?php

namespace Tests\Feature;

use App\Avatars\AvatarImage;
use App\Avatars\InvalidAvatar;
use App\Enums\AuditAction;
use App\Enums\AvatarSource;
use App\Enums\ModeratorLevel;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Concerns\MakesImages;
use Tests\Fakes\FakeIdentityProvider;
use Tests\TestCase;

/**
 * The own avatar in the portal: content checks, re-encoding, consent, private storage and removal.
 */
class AvatarPortalTest extends TestCase
{
    use MakesImages, RefreshDatabase;

    private User $anna;

    private FakeIdentityProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Storage::fake('local');
        Storage::fake('public');
        $this->provider = $this->fakeIdentityProvider();
        $this->anna = User::factory()->create(['name' => 'Anna Muster', 'oidc_sub' => 'sub-anna']);
    }

    /**
     * @return TestResponse<Response>
     */
    private function upload(string $bytes, string $name = 'bild.png', bool $consent = true): TestResponse
    {
        return $this->actingAs($this->anna)->from(route('profile'))->put(route('profile.avatar'), array_filter([
            'avatar' => UploadedFile::fake()->createWithContent($name, $bytes),
            'consent' => $consent ? '1' : null,
        ]));
    }

    public function test_the_profile_shows_the_upload_with_the_consent_checkbox(): void
    {
        $this->actingAs($this->anna)->get(route('profile'))
            ->assertOk()
            ->assertSee('Profile picture')
            ->assertSee('I agree that this picture is shown in my services.')
            ->assertSee('AM');
    }

    public function test_an_upload_becomes_a_private_square_jpeg_and_goes_to_the_identity(): void
    {
        $this->upload($this->pngBytes(300, 200))->assertRedirect(route('profile'))->assertSessionHasNoErrors();

        $this->anna->refresh();
        $this->assertNotNull($this->anna->avatar_path);
        $this->assertStringStartsWith('avatars/', $this->anna->avatar_path);
        $this->assertStringNotContainsString('anna', $this->anna->avatar_path);
        $this->assertSame(AvatarSource::Person, $this->anna->avatar_source);
        $this->assertNotNull($this->anna->avatar_consent_at);

        $stored = Storage::disk('local')->get($this->anna->avatar_path);
        $info = getimagesizefromstring((string) $stored);
        $this->assertSame([512, 512, 'image/jpeg'], [$info[0] ?? null, $info[1] ?? null, $info['mime'] ?? null]);
        $this->assertSame([], Storage::disk('public')->allFiles());

        // Distributed with consent: the identity provider got the same JPEG.
        $this->assertSame($stored, $this->provider->pictures['sub-anna'] ?? null);
    }

    public function test_exif_and_appended_payloads_are_stripped(): void
    {
        $this->upload($this->jpegWithExif('GPS-47.0502-8.3093-SECRET', 6), 'foto.jpg')->assertSessionHasNoErrors();

        $stored = (string) Storage::disk('local')->get((string) $this->anna->refresh()->avatar_path);

        $this->assertStringNotContainsString('SECRET', $stored);
        $this->assertStringNotContainsString('Exif', $stored);
        $this->assertStringNotContainsString('<?php', $stored);
        $this->assertStringEndsWith("\xFF\xD9", $stored);
    }

    public function test_webp_is_accepted(): void
    {
        $this->upload($this->webpBytes(), 'bild.webp')->assertSessionHasNoErrors();

        $this->assertNotNull($this->anna->refresh()->avatar_path);
    }

    public function test_the_content_decides_not_the_extension(): void
    {
        // A script named like a picture, an SVG and a GIF: none of them is a JPEG, PNG or WebP.
        $this->upload('<?php system($_GET["c"]); ?>', 'bild.jpg')->assertSessionHasErrors('avatar');
        $this->upload('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'bild.png')->assertSessionHasErrors('avatar');
        $this->upload(base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7'), 'bild.png')->assertSessionHasErrors('avatar');
        $this->upload(random_bytes(2048), 'bild.webp')->assertSessionHasErrors('avatar');

        $this->assertNull($this->anna->refresh()->avatar_path);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_decompression_bomb_is_refused_before_decoding(): void
    {
        $this->upload($this->pngHeaderClaiming(30000, 30000))->assertSessionHasErrors(['avatar' => 'The picture has too many pixels.']);

        $this->assertNull($this->anna->refresh()->avatar_path);
    }

    public function test_tiny_and_too_large_files_are_refused(): void
    {
        $this->upload($this->pngBytes(20, 20))->assertSessionHasErrors('avatar');

        config(['avatars.max_upload_kb' => 1]);
        $this->expectException(InvalidAvatar::class);
        AvatarImage::normalize(str_repeat('x', 2048));
    }

    public function test_the_consent_is_required(): void
    {
        $this->upload($this->pngBytes(), consent: false)->assertSessionHasErrors('consent');

        $this->assertNull($this->anna->refresh()->avatar_path);
        $this->assertSame([], $this->provider->pictureCalls);
    }

    public function test_the_picture_is_only_served_to_the_person_and_staff(): void
    {
        $other = User::factory()->create();
        $level1 = User::factory()->create();
        $level1->forceFill(['moderator_level' => ModeratorLevel::Invite])->save();
        $level2 = User::factory()->create();
        $level2->forceFill(['moderator_level' => ModeratorLevel::Manage])->save();

        $this->upload($this->pngBytes())->assertSessionHasNoErrors();
        $this->anna->refresh();
        $url = route('avatars.show', ['user' => $this->anna->id, 'v' => pathinfo((string) $this->anna->avatar_path, PATHINFO_FILENAME)]);

        auth()->logout();
        $this->get($url)->assertRedirect(route('login'));

        $this->actingAs($other)->get($url)->assertNotFound();
        $this->actingAs($level1)->get($url)->assertNotFound();
        $this->actingAs($level2)->get($url)->assertOk();

        $response = $this->actingAs($this->anna)->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('immutable', (string) $response->headers->get('Cache-Control'));

        // An outdated version is not cached for good; the same ETag answers 304.
        $stale = $this->actingAs($this->anna)->get(route('avatars.show', ['user' => $this->anna->id, 'v' => 'old']));
        $this->assertStringContainsString('no-cache', (string) $stale->headers->get('Cache-Control'));
        $this->actingAs($this->anna)->get($url, ['If-None-Match' => (string) $response->headers->get('ETag')])->assertStatus(304);

        // Nothing is reachable through the storage route of the local disk (signed URLs only) or the public disk.
        $this->assertContains($this->get('/storage/'.$this->anna->avatar_path)->getStatusCode(), [403, 404]);

        // Persons without a picture: the same 404.
        $this->actingAs($this->anna)->get(route('avatars.show', ['user' => $other->id]))->assertNotFound();
    }

    public function test_the_header_shows_the_avatar_or_the_initials(): void
    {
        $this->actingAs($this->anna)->get(route('portal'))->assertOk()->assertSee('AM');

        $this->upload($this->pngBytes())->assertSessionHasNoErrors();

        $this->actingAs($this->anna->refresh())->get(route('portal'))->assertOk()->assertSee(route('avatars.show', ['user' => $this->anna->id]), false);
    }

    public function test_a_new_picture_replaces_the_old_file(): void
    {
        $this->upload($this->pngBytes())->assertSessionHasNoErrors();
        $first = (string) $this->anna->refresh()->avatar_path;

        $this->upload($this->jpegBytes())->assertSessionHasNoErrors();
        $second = (string) $this->anna->refresh()->avatar_path;

        $this->assertNotSame($first, $second);
        $this->assertSame([$second], Storage::disk('local')->allFiles());
    }

    public function test_removing_deletes_the_file_and_the_profile_picture(): void
    {
        $this->upload($this->pngBytes())->assertSessionHasNoErrors();
        $path = (string) $this->anna->refresh()->avatar_path;

        $this->actingAs($this->anna)->delete(route('profile.avatar.destroy'))->assertRedirect(route('profile'));

        $this->anna->refresh();
        $this->assertNull($this->anna->avatar_path);
        $this->assertNull($this->anna->avatar_consent_at);
        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame(['set sub-anna', 'remove sub-anna'], $this->provider->pictureCalls);
    }

    public function test_removing_only_ever_touches_the_own_picture(): void
    {
        $this->upload($this->pngBytes())->assertSessionHasNoErrors();
        $other = User::factory()->create();

        // A crafted user id in the request changes nothing: the route only knows the logged in person.
        $this->actingAs($other)->delete(route('profile.avatar.destroy'), ['user' => $this->anna->id, 'user_id' => $this->anna->id]);
        $this->actingAs($other)->put(route('profile.avatar'), ['avatar' => UploadedFile::fake()->createWithContent('x.png', $this->pngBytes()), 'consent' => '1', 'user_id' => $this->anna->id]);

        $this->assertNotNull($this->anna->refresh()->avatar_path);
        $this->assertSame(AvatarSource::Person, $this->anna->avatar_source);
        $this->assertNotNull($other->refresh()->avatar_path);
    }

    public function test_the_audit_log_holds_no_picture_or_file_name(): void
    {
        $this->upload($this->pngBytes())->assertSessionHasNoErrors();
        $path = (string) $this->anna->refresh()->avatar_path;
        $this->actingAs($this->anna)->delete(route('profile.avatar.destroy'));

        $entries = AuditLog::query()->where('subject_id', $this->anna->id)->whereIn('action', [AuditAction::AvatarSet, AuditAction::AvatarRemoved, AuditAction::AvatarSynced])->orderBy('id')->get();

        $this->assertSame(['avatar.set', 'avatar.synced', 'avatar.removed', 'avatar.synced'], $entries->map(fn (AuditLog $log): string => $log->action->value)->all());
        $this->assertSame(['source' => 'self', 'consent' => true], $entries->first()?->context);

        $json = (string) json_encode($entries->pluck('context')->all());
        $this->assertStringNotContainsString(pathinfo($path, PATHINFO_FILENAME), $json);
        $this->assertStringNotContainsString('avatars/', $json);
        $this->assertStringNotContainsString('base64', $json);
    }

    public function test_deleting_the_person_deletes_the_file(): void
    {
        $this->upload($this->pngBytes())->assertSessionHasNoErrors();
        $path = (string) $this->anna->refresh()->avatar_path;

        $this->anna->delete();

        $this->assertFalse(Storage::disk('local')->exists($path));
    }
}
