<?php

namespace App\Notifications;

use App\Filament\Resources\Users\UserResource;
use App\Models\AccountInvitation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the admins (not the creator): an invitation was redeemed, by a new person or an existing account
 * (with a hint when the names differ from the preset), or without an address on the join page.
 */
class InvitationRedeemed extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public AccountInvitation $invitation, public User $user, public bool $existingAccount = false, public bool $withoutEmail = false) {}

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
            ->subject(__('Invitation redeemed: :name', ['name' => $this->user->name]))
            ->line(match (true) {
                $this->existingAccount => __('The existing account :name accepted the invitation of :creator.', ['name' => $this->user->name, 'creator' => $invitation->creator->name ?? __('System')]),
                $this->withoutEmail => __(':name redeemed the invitation of :creator without an email address (listed only, no login).', ['name' => $this->user->name, 'creator' => $invitation->creator->name ?? __('System')]),
                default => __(':name confirmed the email address and redeemed the invitation of :creator.', ['name' => $this->user->name, 'creator' => $invitation->creator->name ?? __('System')]),
            });

        if (filled($invitation->note)) {
            $message->line(__('Note: :note', ['note' => $invitation->note]));
        }

        if ($this->existingAccount && $invitation->presetName() !== null && mb_strtolower($invitation->presetName()) !== mb_strtolower((string) $this->user->name)) {
            $message->line(__('Please check: the invitation was for :preset, the account is named :name.', ['preset' => $invitation->presetName(), 'name' => $this->user->name]));
        }

        return $message
            ->line($services === '' ? __('No services were set up automatically.') : __('Services set up: :services', ['services' => $services]))
            ->action(__('Show person'), UserResource::getUrl('edit', ['record' => $this->user]));
    }
}
