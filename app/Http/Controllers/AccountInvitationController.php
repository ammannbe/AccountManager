<?php

namespace App\Http\Controllers;

use App\Accounts\Invitations;
use App\Accounts\InvitationsWithoutEmail;
use App\Accounts\InvitationUnavailable;
use App\Connectors\ConnectorException;
use App\Connectors\Connectors;
use App\Http\Requests\JoinInvitationRequest;
use App\Models\AccountInvitation;
use App\Models\ServiceAccount;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

/**
 * The public link of an invitation (`/join/{token}`, not `/invitations/{token}` of the households):
 * guests enter the names and an address and confirm it by mail (Registrar::confirm()), logged in
 * persons add the services to their account. Invitations without an email (all services need no
 * address) are redeemed right on the page: names, optional address and the service password, the
 * person is created in the same request (InvitationsWithoutEmail). Unknown, expired, revoked and used
 * links all get the same neutral page with the same status.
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

        if (! $invitation->needsEmail()) {
            return view('invitations.join-without-email', [
                'invitation' => $invitation,
                'token' => $token,
                'usernameTaken' => $usernameTaken,
                'presetUsername' => $usernameTaken ? null : ($invitation->hasPresetName() || $invitation->username !== null
                    ? $invitations->usernameFor($invitation, $invitation->first_name, $invitation->last_name)->username
                    : null),
                'passwordServices' => app(InvitationsWithoutEmail::class)->passwordServices($invitation),
                'renderedAt' => Crypt::encryptString((string) now()->getTimestamp()),
            ]);
        }

        return view('invitations.join', [
            'invitation' => $invitation,
            'token' => $token,
            'usernameTaken' => $usernameTaken,
            'renderedAt' => Crypt::encryptString((string) now()->getTimestamp()),
        ]);
    }

    public function store(Request $request, string $token, Invitations $invitations): View|Response|RedirectResponse
    {
        $invitation = $this->find($token, $invitations);

        // Invalid links get the neutral page before any validation message.
        if ($invitation === null) {
            return $this->invalid();
        }

        if (! $invitation->needsEmail()) {
            // Logged in: the consent page adds the services to the own account instead.
            if ($request->user() !== null) {
                return redirect()->route('invitations.join', ['token' => $token]);
            }

            return $this->redeemWithoutEmail($invitation, $token);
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
     * After an invitation without an email: the username and the services (from the session, once).
     */
    public function done(Request $request): View|RedirectResponse
    {
        $joined = $request->session()->get('invitation_joined');

        if (! is_array($joined)) {
            return redirect()->route('login');
        }

        return view('invitations.done', ['joined' => $joined]);
    }

    /**
     * One step without a mail: the person, the accounts and the service password. The password is
     * never flashed back, logged or stored; a failure keeps the link usable.
     */
    private function redeemWithoutEmail(AccountInvitation $invitation, string $token): RedirectResponse|Response
    {
        /** @var JoinInvitationRequest $request */
        $request = app(JoinInvitationRequest::class);
        $back = fn (string $field, string $message): RedirectResponse => redirect()->route('invitations.join', ['token' => $token])
            ->withInput($request->except(['password', 'password_confirmation', 'rendered_at', 'website']))
            ->withErrors([$field => $message]);

        try {
            $redemption = app(InvitationsWithoutEmail::class)->redeem(
                $invitation,
                $request->string('first_name')->toString(),
                $request->string('last_name')->toString(),
                $request->string('email')->toString(),
                $request->filled('password') ? (string) $request->input('password') : null,
                app()->getLocale(),
            );
        } catch (InvitationUnavailable $exception) {
            return match ($exception->reason) {
                InvitationUnavailable::USERNAME => $back('first_name', __('No username can be set up for this name automatically. Please ask the person who invited you; they can sort it out.')),
                InvitationUnavailable::EMAIL_TAKEN => $back('email', __('This email address cannot be used here. Leave the field empty; the address can be added later.')),
                default => $this->invalid(),
            };
        } catch (ConnectorException $exception) {
            // Only the invitation and the error of the service (it never holds the password).
            Log::warning('Redeeming an invitation without an email failed in a service', ['invitation' => $invitation->id, 'permanent' => $exception->permanent, 'error' => Str::limit($exception->getMessage(), 300)]);

            return $back('password', $exception->permanent
                ? __('Your account cannot be set up automatically. Please ask the person who invited you.')
                : __('Your account could not be set up right now. Nothing was saved; please try again in a few minutes.'));
        } catch (Throwable $exception) {
            report($exception);

            return $back('password', __('Your account could not be set up right now. Nothing was saved; please try again in a few minutes.'));
        }

        $connectors = app(Connectors::class);

        return redirect()->route('invitations.join.done')->with('invitation_joined', [
            'name' => $redemption->user->first_name ?: $redemption->user->name,
            'username' => $redemption->user->username,
            'services' => collect($redemption->accounts)->map(fn (ServiceAccount $account): array => [
                'name' => $account->service->name,
                'url' => $connectors->status($account)->url ?? $account->service->url,
            ])->all(),
            'with_password' => app(InvitationsWithoutEmail::class)->passwordServices($redemption->invitation)->isNotEmpty(),
            'email_sent' => $redemption->emailConfirmationSent,
        ]);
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
