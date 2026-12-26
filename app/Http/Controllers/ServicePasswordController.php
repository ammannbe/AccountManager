<?php

namespace App\Http\Controllers;

use App\Audit\Audit;
use App\Connectors\ConnectorException;
use App\Connectors\ConnectorRegistry;
use App\Connectors\SetsExternalPassword;
use App\Enums\AccountStatus;
use App\Enums\AuditAction;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * «Set password for <service>» in the portal (services with an own password, e.g. Emby): the person
 * sets it directly in the service, also when they forgot it. Needs an active account with a user in
 * the service and a recent login (EnsureRecentLogin), throttled. The password is sent synchronously
 * and never stored, queued, mailed or logged; the audit log only notes that it was set.
 */
class ServicePasswordController extends Controller
{
    public const MIN_LENGTH = 12;

    public function edit(Request $request, Service $service, ConnectorRegistry $registry): View
    {
        $account = $this->account($request, $service, $registry);

        return view('services.password', ['service' => $service, 'account' => $account]);
    }

    public function update(Request $request, Service $service, ConnectorRegistry $registry, Audit $audit): RedirectResponse
    {
        $account = $this->account($request, $service, $registry);

        $request->validate([
            'password' => ['required', 'string', 'confirmed', 'max:256', Password::min(self::MIN_LENGTH)],
        ]);

        $connector = $this->connector($service, $registry);
        abort_if($connector === null, 404);

        try {
            $connector->setPassword($account, (string) $request->input('password'));
        } catch (ConnectorException $exception) {
            // Only the service and the error of the service (it never holds the password).
            Log::warning('Setting a service password failed', ['service' => $service->key, 'account' => $account->id, 'error' => $exception->getMessage()]);

            return redirect()->route('services.password', $service)
                ->withErrors(['password' => __('The password could not be set in :service. Please try again later.', ['service' => $service->name])]);
        }

        $audit->record(AuditAction::ConnectorPasswordSet, $account, ['service' => $service->key, 'person_id' => $account->user_id]);

        return redirect()->route('portal')->with('status', __('Your password for :service is set.', ['service' => $service->name]));
    }

    /**
     * The own active account whose connector can set the password now; 404 otherwise.
     */
    private function account(Request $request, Service $service, ConnectorRegistry $registry): ServiceAccount
    {
        /** @var User $user */
        $user = $request->user();
        $account = $user->serviceAccounts()->where('service_id', $service->id)->with(['service', 'user'])->first();
        $connector = $this->connector($service, $registry);

        abort_unless($account !== null && $account->status === AccountStatus::Active && $connector?->canSetPassword($account), 404);

        return $account;
    }

    private function connector(Service $service, ConnectorRegistry $registry): ?SetsExternalPassword
    {
        $connector = $registry->has($service->connector) ? $registry->for($service) : null;

        return $connector instanceof SetsExternalPassword ? $connector : null;
    }
}
