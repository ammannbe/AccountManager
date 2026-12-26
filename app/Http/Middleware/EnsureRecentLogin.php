<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sensitive pages (e.g. setting the password of a service) need a login through the identity
 * provider within the last RECENT_MINUTES; otherwise the person logs in again and comes back.
 * The time of the login is kept in the session by the OIDC callback.
 */
class EnsureRecentLogin
{
    public const SESSION_KEY = 'auth.logged_in_at';

    public const RECENT_MINUTES = 15;

    public function handle(Request $request, Closure $next): Response
    {
        $loggedInAt = (int) $request->session()->get(self::SESSION_KEY, 0);

        if ($loggedInAt >= now()->subMinutes(self::RECENT_MINUTES)->getTimestamp()) {
            return $next($request);
        }

        // Without the provider (password login of admins) there is no way to confirm it.
        abort_unless(config('login.oidc.enabled'), 403, __('Log in through the login provider to do this.'));

        // A form sent after the time ran out goes back to its page after the login.
        $request->session()->put('url.intended', $request->isMethod('GET') ? $request->fullUrl() : url()->previous());

        return redirect()->route('oidc.redirect');
    }
}
