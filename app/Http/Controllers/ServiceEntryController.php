<?php

namespace App\Http\Controllers;

use App\Accounts\Access;
use App\Enums\AccountStatus;
use App\Enums\ServiceType;
use App\Identity\IdentityProvider;
use App\Jobs\SyncUserGroups;
use App\Models\Service;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/**
 * Entry point of the apps' "Log in with …" buttons (AUTH_OIDC_ENTRY_URL): makes sure the user has
 * an active account (claims it like the portal does) and the provider groups, then starts the
 * app's login. Without the group the OIDC client of the app would refuse the login at the provider.
 */
class ServiceEntryController extends Controller
{
    public function __invoke(Request $request, Service $service, Access $access, IdentityProvider $provider): View|RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $account = $user->serviceAccounts()->where('service_id', $service->id)->first();

        if (! $account) {
            if (! $service->visible || ! $service->self_signup) {
                return $this->page($service, 'closed');
            }

            // Same as "Activate access"/"Request access" in the portal.
            $account = $access->claim($user, $service);

            // Reduced mode (IDENTITY_DRIVER=manual): nobody sets the group yet, so the app's login would fail; show the portal like a claim there.
            if ($account->status === AccountStatus::Active && ! $provider->manages()) {
                return redirect()->route('portal');
            }
        }

        return match ($account->status) {
            AccountStatus::Requested => $this->page($service, 'requested'),
            AccountStatus::Suspended => $this->page($service, 'suspended'),
            AccountStatus::Active => $this->open($service, $user, $provider),
        };
    }

    private function open(Service $service, User $user, IdentityProvider $provider): RedirectResponse
    {
        // External services (connectors) have their own login; the portal shows invitation and state.
        if ($service->type !== ServiceType::Oidc || ! $service->openUrl()) {
            return redirect()->route('portal');
        }

        // The observer only queues the sync; the login at the provider needs the group right now
        // (run in this request, not through the queue).
        try {
            (new SyncUserGroups($user))->handle($provider);
        } catch (Throwable $exception) {
            // The queued sync retries; the login may still work if the group was set before.
            report($exception);
        }

        return redirect()->away((string) $service->openUrl());
    }

    private function page(Service $service, string $state): View
    {
        return view('services.open', ['service' => $service, 'state' => $state]);
    }
}
