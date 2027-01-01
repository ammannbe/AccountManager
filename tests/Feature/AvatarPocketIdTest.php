<?php

namespace Tests\Feature;

use App\Avatars\AvatarImage;
use App\Identity\IdentityProviderException;
use App\Identity\PocketIdProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\MakesImages;
use Tests\TestCase;

/**
 * Profile pictures through the Pocket ID admin API (PocketIdProvider), Http::fake() only.
 */
class AvatarPocketIdTest extends TestCase
{
    use MakesImages;

    public function test_pocket_id_gets_the_picture_as_multipart_file_on_the_v3_admin_path(): void
    {
        Http::fake(['login.example.com/*' => Http::response('', 204)]);
        $provider = new PocketIdProvider('https://login.example.com', 'api-key', apiVersion: 'v3');
        $jpeg = $this->jpegBytes();

        $provider->setProfilePicture('3f2c4a1e-0000-4000-8000-000000000001', $jpeg);
        $provider->removeProfilePicture('3f2c4a1e-0000-4000-8000-000000000001');

        Http::assertSentInOrder([
            fn (Request $request): bool => $request->method() === 'PUT'
                && $request->url() === 'https://login.example.com/api/admin/users/3f2c4a1e-0000-4000-8000-000000000001/profile-picture'
                && $request->isMultipart()
                && str_starts_with($request->header('Content-Type')[0] ?? '', 'multipart/form-data; boundary=')
                && $request->hasHeader('X-API-KEY', 'api-key')
                && collect($request->data())->firstWhere('name', 'file')['contents'] === $jpeg,
            fn (Request $request): bool => $request->method() === 'DELETE'
                && $request->url() === 'https://login.example.com/api/admin/users/3f2c4a1e-0000-4000-8000-000000000001/profile-picture',
        ]);
    }

    public function test_pocket_id_v2_uses_the_old_path_and_errors_never_carry_the_picture(): void
    {
        Http::fake([
            'login.example.com/api/users/u1/profile-picture' => Http::sequence()->push('picture rejected', 500)->push('', 404),
        ]);
        $provider = new PocketIdProvider('https://login.example.com', 'api-key', apiVersion: 'v2');

        try {
            $provider->setProfilePicture('u1', 'JPEGBYTES-SECRET');
            $this->fail('Expected an exception.');
        } catch (IdentityProviderException $exception) {
            $this->assertSame('Pocket ID put /api/users/u1/profile-picture failed: HTTP 500', $exception->getMessage());
        }

        // An unknown user has nothing to remove.
        $provider->removeProfilePicture('u1');

        $this->expectException(IdentityProviderException::class);
        $provider->setProfilePicture('../users', 'x');
    }

    public function test_pocket_id_gets_a_png_as_png_and_a_jpeg_as_jpeg(): void
    {
        Http::fake(['login.example.com/*' => Http::response('', 204)]);
        $provider = new PocketIdProvider('https://login.example.com', 'api-key', apiVersion: 'v3');
        $png = AvatarImage::normalize($this->transparentImageBytes());
        $jpeg = AvatarImage::normalize($this->jpegBytes());

        $provider->setProfilePicture('u1', $png);
        $provider->setProfilePicture('u1', $jpeg);

        $part = fn (Request $request): array => (array) collect($request->data())->firstWhere('name', 'file');

        Http::assertSentInOrder([
            fn (Request $request): bool => $part($request)['contents'] === $png
                && $part($request)['filename'] === 'avatar.png'
                && ($part($request)['headers']['Content-Type'] ?? null) === 'image/png',
            fn (Request $request): bool => $part($request)['contents'] === $jpeg
                && $part($request)['filename'] === 'avatar.jpg'
                && ($part($request)['headers']['Content-Type'] ?? null) === 'image/jpeg',
        ]);
    }
}
