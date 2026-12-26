<?php

namespace App\Notifications;

use App\Filament\Resources\AccountInvitations\AccountInvitationResource;
use App\Models\AccountInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the admins (not the creator): somebody created an invitation link. Never contains the link.
 */
class InvitationCreated extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public AccountInvitation $invitation) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $invitation = $this->invitation;
        $services = $invitation->services->pluck('name')->implode(', ');

        $message = (new MailMessage)
            ->subject(__('New invitation by :name', ['name' => $invitation->creator->name ?? __('System')]))
            ->line(__(':name created an invitation, valid until :date.', [
                'name' => $invitation->creator->name ?? __('System'),
                'date' => $invitation->expires_at->isoFormat('LL'),
            ]));

        if (filled($invitation->note)) {
            $message->line(__('Note: :note', ['note' => $invitation->note]));
        }

        if ($invitation->presetName() !== null) {
            $message->line(__('For: :name', ['name' => $invitation->presetName()]));
        }

        if (! $invitation->requires_email) {
            $message->line(__('Without an email address: the invited person sets the service password on the invitation page and is set up right away; the link is the only proof.'));
        }

        return $message
            ->line($services === '' ? __('No services are set up automatically.') : __('Services set up automatically: :services', ['services' => $services]))
            ->action(__('Show invitations'), AccountInvitationResource::getUrl());
    }
}
