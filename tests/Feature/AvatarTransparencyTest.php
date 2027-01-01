<?php

namespace Tests\Feature;

use App\Avatars\AvatarImage;
use App\Avatars\Avatars;
use App\Avatars\InvalidAvatar;
use App\Connectors\EmbyConnector;
use App\Enums\AccountStatus;
use App\Enums\AvatarSource;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Tests\Concerns\FakesEmby;
use Tests\Concerns\MakesImages;
use Tests\Fakes\FakeIdentityProvider;
use Tests\TestCase;

/**
 * Transparent PNG/WebP avatars stay transparent (stored and distributed as PNG); opaque pictures and
 * older avatars stay JPEG (docs/decisions/0026).
 */
class AvatarTransparencyTest extends TestCase
{
    use FakesEmby, MakesImages, RefreshDatabase;

    private User $anna;

    private FakeIdentityProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('local');
        $this->fakeEmby();
        $this->provider = $this->fakeIdentityProvider();
        $this->anna = User::factory()->create(['name' => 'Anna Muster', 'oidc_sub' => 'sub-anna']);
    }

    private function stored(): string
    {
        return (string) Storage::disk('local')->get((string) $this->anna->refresh()->avatar_path);
    }

    public function test_a_transparent_png_stays_a_transparent_png(): void
    {
        $this->actingAs($this->anna)->from(route('profile'))->put(route('profile.avatar'), [
            'avatar' => UploadedFile::fake()->createWithContent('bild.png', $this->transparentImageBytes('png', 400, 300)),
        ])->assertSessionHasNoErrors();

        $this->assertStringEndsWith('.png', (string) $this->anna->refresh()->avatar_path);
        $stored = $this->stored();
        $info = getimagesizefromstring($stored);

        $this->assertSame([512, 512, 'image/png'], [$info[0] ?? null, $info[1] ?? null, $info['mime'] ?? null]);
        $this->assertSame(127, $this->alphaAt($stored, 0, 0), 'The corner stays fully transparent.');
        $this->assertSame(0, $this->alphaAt($stored, 256, 256), 'The centre stays opaque.');
        $this->assertSame($stored, $this->provider->pictures['sub-anna'] ?? null);
    }

    public function test_an_opaque_png_becomes_a_jpeg(): void
    {
        app(Avatars::class)->store($this->anna, $this->pngBytes(), AvatarSource::Person);

        $this->assertStringEndsWith('.jpg', (string) $this->anna->refresh()->avatar_path);
        $this->assertSame(AvatarImage::JPEG, AvatarImage::mimeType($this->stored()));
        $this->assertSame('image/jpeg', getimagesizefromstring($this->stored())['mime'] ?? null);
    }

    public function test_a_webp_with_alpha_becomes_a_transparent_png_and_an_opaque_one_a_jpeg(): void
    {
        $png = AvatarImage::normalize($this->transparentImageBytes('webp'));

        $this->assertSame(AvatarImage::PNG, AvatarImage::mimeType($png));
        $this->assertGreaterThan(120, $this->alphaAt($png, 0, 0));
        $this->assertSame(0, $this->alphaAt($png, 256, 256));

        $this->assertSame(AvatarImage::JPEG, AvatarImage::mimeType(AvatarImage::normalize($this->webpBytes())));
    }

    public function test_palette_transparency_and_a_single_translucent_pixel_are_found(): void
    {
        $palette = AvatarImage::normalize($this->palettePngWithTransparency());
        $this->assertSame(AvatarImage::PNG, AvatarImage::mimeType($palette));
        $this->assertSame(127, $this->alphaAt($palette, 0, 0));

        // 512 × 512 from 512 × 512: no scaling, the one pixel must not be averaged away by the quick probe.
        $dot = AvatarImage::normalize($this->transparentImageBytes('png', 512, 512, dot: true));
        $this->assertSame(AvatarImage::PNG, AvatarImage::mimeType($dot));
        $this->assertGreaterThan(0, $this->alphaAt($dot, 256, 256));
        $this->assertSame(0, $this->alphaAt($dot, 0, 0));
    }

    public function test_the_png_keeps_nothing_of_the_original(): void
    {
        // A text chunk and a payload after IEND: only the decoded pixels may be written.
        $original = $this->transparentImageBytes();
        $text = 'tEXtComment'."\0".'GPS-47.05-SECRET';
        $chunk = pack('N', strlen($text) - 4).$text.pack('N', crc32($text));
        $bytes = substr($original, 0, 33).$chunk.substr($original, 33).'<?php echo "payload"; ?>';

        $png = AvatarImage::normalize($bytes);

        $this->assertSame(AvatarImage::PNG, AvatarImage::mimeType($png));
        $this->assertStringNotContainsString('SECRET', $png);
        $this->assertStringNotContainsString('<?php', $png);
        $this->assertStringNotContainsString('tEXt', $png);
        $this->assertStringEndsWith("IEND\xAE\x42\x60\x82", $png);
    }

    public function test_corrupt_and_oversized_transparent_pictures_are_refused(): void
    {
        $truncated = substr($this->transparentImageBytes(), 0, 120);

        foreach ([$truncated, $this->pngHeaderClaiming(30000, 30000)] as $bytes) {
            try {
                AvatarImage::normalize($bytes);
                $this->fail('Expected InvalidAvatar.');
            } catch (InvalidAvatar) {
                $this->addToAssertionCount(1);
            }
        }

        $this->actingAs($this->anna)->from(route('profile'))->put(route('profile.avatar'), [
            'avatar' => UploadedFile::fake()->createWithContent('bild.png', $this->pngHeaderClaiming(30000, 30000)),
        ])->assertSessionHasErrors(['avatar' => 'The picture has too many pixels.']);

        $this->assertNull($this->anna->refresh()->avatar_path);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_picture_is_served_with_its_own_type(): void
    {
        $avatars = app(Avatars::class);

        $avatars->store($this->anna, $this->transparentImageBytes(), AvatarSource::Person);
        $this->actingAs($this->anna)->get((string) $avatars->url($this->anna->refresh()))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Content-Disposition', 'inline; filename="avatar.png"')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $avatars->store($this->anna, $this->jpegBytes(), AvatarSource::Person);
        $this->actingAs($this->anna)->get((string) $avatars->url($this->anna->refresh()))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Content-Disposition', 'inline; filename="avatar.jpg"');
    }

    public function test_an_older_jpeg_avatar_keeps_working(): void
    {
        // Stored before this change: a .jpg file set directly, no format column.
        $jpeg = AvatarImage::normalize($this->jpegBytes());
        Storage::disk('local')->put('avatars/01old.jpg', $jpeg);
        $this->anna->forceFill(['avatar_path' => 'avatars/01old.jpg', 'avatar_updated_at' => now(), 'avatar_source' => AvatarSource::Person])->save();
        $avatars = app(Avatars::class);

        $this->actingAs($this->anna)->get((string) $avatars->url($this->anna))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');

        $command = $this->artisan('avatars:sync');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertSuccessful()->run();
        $this->assertSame($jpeg, $this->provider->pictures['sub-anna'] ?? null);
    }

    public function test_emby_gets_the_png_with_its_type(): void
    {
        $this->addEmbyUser('0_VORLAGE', ['IsDisabled' => true]);
        $existing = $this->addEmbyUser('anna-alt');
        $emby = Service::factory()->create([
            'key' => 'emby',
            'name' => 'Emby',
            'access_group' => null,
            'connector' => EmbyConnector::KEY,
            'connector_config' => ['base_url' => self::EMBY_URL, 'api_key' => 'emby-key', 'template_user' => '0_VORLAGE'],
        ]);
        ServiceAccount::factory()->for($this->anna)->for($emby)->create(['status' => AccountStatus::Active, 'external_id' => $existing['Id']]);

        app(Avatars::class)->store($this->anna->refresh(), $this->transparentImageBytes(), AvatarSource::Person);
        $stored = $this->stored();

        $this->assertSame(AvatarImage::PNG, AvatarImage::mimeType($stored));
        $this->assertSame($stored, $this->embyImages[$existing['Id']] ?? null);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && str_ends_with($request->url(), '/Users/'.$existing['Id'].'/Images/Primary')
            && $request->header('Content-Type') === ['image/png']
            && $request->body() === base64_encode($stored));
    }
}
