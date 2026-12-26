<?php

namespace App\Notifications;

use App\Models\Registration;
use App\Models\Service;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ConfirmRegistration extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  bool  $addedByAdmin  an admin added the address to a listed person (App\Accounts\PersonEmail)
     */
    public function __construct(public ?Service $service, public string $token, ?string $locale = null, public bool $addedByAdmin = false)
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
        if ($this->addedByAdmin) {
            return (new MailMessage)
                ->subject(__('Confirm your email address'))
                ->line(__('An admin of :app added this email address for you. Please confirm it to set up your account.', ['app' => config('app.name')]))
                ->action(__('Confirm email address'), route('registrations.show', ['token' => $this->token]))
                ->line(__('The link is valid for :days days. If you do not know what this is about, you can ignore this email.', ['days' => Registration::LIFETIME_DAYS]));
        }

        $message = $this->service
            ? (new MailMessage)
                ->subject(__('Confirm your registration for :service', ['service' => $this->service->name]))
                ->line(__('Please confirm your email address to complete the registration for :service.', ['service' => $this->service->name]))
            : (new MailMessage)
                ->subject(__('Confirm your registration'))
                ->line(__('Please confirm your email address to complete the registration of your account.'));

        return $message
            ->action(__('Confirm registration'), route('registrations.show', ['token' => $this->token]))
            ->line(__('The link is valid for :days days. If you did not register, you can ignore this email.', ['days' => Registration::LIFETIME_DAYS]));
    }
}
