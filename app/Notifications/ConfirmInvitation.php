<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * To the address an invited person entered: the confirmation link of the registration (double
 * opt-in through Registrar::confirm(), the link only shows a button).
 */
class ConfirmInvitation extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $token, public Carbon $expiresAt, ?string $locale = null)
    {
        $this->locale($locale ?? app()->getLocale());
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Confirm your email address'))
            ->line(__('Please confirm your email address to accept the invitation to :app and set up your account.', ['app' => config('app.name')]))
            ->action(__('Confirm email address'), route('registrations.show', ['token' => $this->token]))
            ->line(__('The link is valid until :date. If you were not invited, you can ignore this email.', ['date' => $this->expiresAt->isoFormat('LL')]));
    }
}
