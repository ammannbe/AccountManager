<?php

namespace App\Http\Controllers;

use App\Accounts\Access;
use App\Connectors\ConnectorRegistry;
use App\Connectors\Connectors;
use App\Connectors\SetsExternalPassword;
use App\Entitlements\Entitlements;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PortalController extends Controller
{
    public function index(Request $request, Entitlements $entitlements, Connectors $connectors, ConnectorRegistry $registry): View
    {
        /** @var User $user */
        $user = $request->user();
        $accounts = $user->serviceAccounts()->with('service')->get()->each->setRelation('user', $user)->keyBy('service_id');

        return view('portal', [
            'services' => Service::query()->listed()->get(),
            'accounts' => $accounts,
            'entitlements' => $entitlements->overview($user),
            // Connector specific state, e.g. the Emby account.
            'externals' => $accounts->map(fn ($account) => $connectors->status($account))->filter(),
            // Services with an own password the person sets here (e.g. Emby).
            'passwords' => $accounts->filter(fn (ServiceAccount $account): bool => $this->setsPassword($registry, $account))->keys(),
        ]);
    }

    private function setsPassword(ConnectorRegistry $registry, ServiceAccount $account): bool
    {
        if (! $registry->has($account->service->connector)) {
            return false;
        }

        $connector = $registry->for($account->service);

        return $connector instanceof SetsExternalPassword && $connector->canSetPassword($account);
    }

    public function claim(Request $request, Service $service, Access $access): RedirectResponse
    {
        abort_unless($service->visible, 404);

        /** @var User $user */
        $user = $request->user();
        $access->claim($user, $service);

        return redirect()->route('portal');
    }
}
