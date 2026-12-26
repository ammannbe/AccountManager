<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To an address that belongs to a person already when it is entered for an invitation: nothing is
 * merged, the person logs in and adds the invited services with the link (consent button).
 */
class InvitationAccountExists extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $joinUrl, ?string $locale = null)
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
            ->subject(__('You already have an account'))
            ->line(__('This email address was entered for an invitation to :app. It belongs to an account already, so no new account was created.', ['app' => config('app.name')]))
            ->line(__('Log in with your account and open the invitation again to add the invited services; your username stays the same.'))
            ->action(__('Open invitation'), $this->joinUrl)
            ->line(__('If you cannot log in, ask the person who invited you. If you did not expect this email, you can ignore it.'));
    }
}
