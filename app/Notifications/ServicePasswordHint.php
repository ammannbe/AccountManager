<?php

namespace App\Notifications;

use App\Models\ServiceAccount;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the person, sent by an admin or moderator («Password hint»): how to set or reset the password
 * of a service with its own login (e.g. Emby) in the portal. Never contains a password.
 */
class ServicePasswordHint extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public ServiceAccount $account) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $service = $this->account->service;

        $mail = (new MailMessage)
            ->subject(__('Set your password for :service', ['service' => $service->name]))
            ->line(__('You can set a new password for :service yourself, also if you forgot the old one: log in to the portal and choose «Set password for :service».', ['service' => $service->name]));

        if ($this->account->external_username) {
            $mail->line(__('Your username in :service: :name', ['service' => $service->name, 'name' => $this->account->external_username]));
        }

        return $mail->action(__('Set password for :service', ['service' => $service->name]), route('services.password', $service));
    }
}
