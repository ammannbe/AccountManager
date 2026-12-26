<?php

namespace Tests\Concerns;

use App\Accounts\Invitations;
use App\Models\AccountInvitation;
use App\Models\Service;
use App\Models\User;
use App\Notifications\ConfirmInvitation;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Helpers for invitations by link: create one as an admin, fill in the join form, read the
 * confirmation token from the faked mail (Notification::fake()).
 *
 * @property User $admin
 * @property Service $recipes
 */
trait InvitesPersons
{
    /**
     * @param  array<string, mixed>  $data
     * @return array{0: AccountInvitation, 1: string}
     */
    private function invite(array $data = [], ?User $as = null): array
    {
        $this->actingAs($as ?? $this->admin);
        $result = app(Invitations::class)->create(['service_ids' => [$this->recipes->id], ...$data]);
        auth()->logout();

        return $result;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return TestResponse<Response>
     */
    private function join(string $token, array $data = [], int $secondsAgo = 5): TestResponse
    {
        return $this->post(route('invitations.join.store', ['token' => $token]), [
            'first_name' => 'Anna',
            'last_name' => 'Muster',
            'email' => 'Anna.Muster@example.test',
            'rendered_at' => Crypt::encryptString((string) now()->subSeconds($secondsAgo)->getTimestamp()),
            ...$data,
        ]);
    }

    private function confirmToken(string $email = 'anna.muster@example.test'): string
    {
        $token = null;

        Notification::assertSentTo(new AnonymousNotifiable, ConfirmInvitation::class, function (ConfirmInvitation $notification, array $channels, AnonymousNotifiable $notifiable) use (&$token, $email): bool {
            if (($notifiable->routes['mail'] ?? null) !== $email) {
                return false;
            }

            $token = $notification->token;

            return true;
        });

        $this->assertIsString($token);

        return $token;
    }
}
