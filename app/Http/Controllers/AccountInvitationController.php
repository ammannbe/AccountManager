<?php

namespace App\Http\Controllers;

use App\Accounts\Invitations;
use App\Accounts\InvitationUnavailable;
use App\Http\Requests\JoinInvitationRequest;
use App\Models\AccountInvitation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\View\View;

/**
 * The public link of an invitation (`/join/{token}`, not `/invitations/{token}` of the households):
 * guests enter the names and an address and confirm it by mail (Registrar::confirm()), logged in
 * persons add the services to their account. Unknown, expired, revoked and used links all get the
 * same neutral page with the same status.
 */
class AccountInvitationController extends Controller
{
    public const INVALID_STATUS = 404;

    public function show(Request $request, string $token, Invitations $invitations): View|Response
    {
        $invitation = $this->find($token, $invitations);

        if ($invitation === null) {
            return $this->invalid();
        }

        $invitation->load('services', 'creator');

        /** @var User|null $user */
        $user = $request->user();

        if ($user !== null) {
            return view('invitations.accept', [
                'invitation' => $invitation,
                'token' => $token,
                'matches' => Invitations::matchesPresetEmail($invitation, $user),
            ]);
        }

        // With preset names the username is known now: a taken one never gets a number.
        $usernameTaken = $invitation->hasPresetName() || $invitation->username !== null
            ? ! $invitations->usernameFor($invitation, $invitation->first_name, $invitation->last_name)->available()
            : false;

        return view('invitations.join', [
            'invitation' => $invitation,
            'token' => $token,
            'usernameTaken' => $usernameTaken,
            'renderedAt' => Crypt::encryptString((string) now()->getTimestamp()),
        ]);
    }

    public function store(string $token, Invitations $invitations): View|Response|RedirectResponse
    {
        $invitation = $this->find($token, $invitations);

        // Invalid links get the neutral page before any validation message.
        if ($invitation === null) {
            return $this->invalid();
        }

        /** @var JoinInvitationRequest $request */
        $request = app(JoinInvitationRequest::class);

        try {
            $invitations->start(
                $invitation,
                $token,
                $request->string('first_name')->toString(),
                $request->string('last_name')->toString(),
                $request->string('email')->toString(),
                app()->getLocale(),
            );
        } catch (InvitationUnavailable $exception) {
            return match ($exception->reason) {
                InvitationUnavailable::USERNAME => back()->withInput()->withErrors(['first_name' => __('No username can be set up for this name automatically. Please ask the person who invited you; they can sort it out.')]),
                InvitationUnavailable::MAIL_LIMIT => back()->withInput()->withErrors(['email' => __('The confirmation was sent too often for this invitation. Please ask the person who invited you for a new link.')]),
                default => $this->invalid(),
            };
        }

        return redirect()->route('invitations.join.sent');
    }

    public function sent(): View
    {
        return view('invitations.sent');
    }

    /**
     * «I already have an account»: log in and come back to the invitation.
     */
    public function login(Request $request, string $token, Invitations $invitations): RedirectResponse|Response
    {
        if ($this->find($token, $invitations) === null) {
            return $this->invalid();
        }

        $request->session()->put('url.intended', route('invitations.join', ['token' => $token]));

        return redirect()->route('login');
    }

    /**
     * Consent of a logged in person: the services are added, the username and names stay.
     */
    public function accept(Request $request, string $token, Invitations $invitations): RedirectResponse|Response
    {
        $invitation = $this->find($token, $invitations);

        /** @var User $user */
        $user = $request->user();

        if ($invitation === null) {
            return $this->invalid();
        }

        try {
            $accounts = $invitations->acceptForUser($invitation, $user);
        } catch (InvitationUnavailable $exception) {
            return $exception->reason === InvitationUnavailable::EMAIL_MISMATCH
                ? back()->withErrors(['invitation' => __('This invitation is for another email address. Log in with that address or ask the person who invited you.')])
                : $this->invalid();
        }

        return redirect()->route('portal')->with('status', $accounts === []
            ? __('The invitation was accepted.')
            : __('Added to your account: :services', ['services' => collect($accounts)->map(fn ($account) => $account->service->name)->implode(', ')]));
    }

    private function find(string $token, Invitations $invitations): ?AccountInvitation
    {
        return $invitations->available() ? AccountInvitation::findOpenByToken($token) : null;
    }

    private function invalid(): Response
    {
        return response()->view('invitations.invalid', [], self::INVALID_STATUS);
    }
}
