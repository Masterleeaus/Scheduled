<?php

namespace App\Http\Middleware;

use App\Central\Config\CentralConfig;
use App\Central\Session\CentralSessionCheck;
use App\Central\Session\CentralSessionStarter;
use App\Central\Session\PdoSessionRevocationStore;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * central.session[:action] — for sessions opened through Titan Central only.
 *  - Central revoked this person's session for this company (session_revoked event): the session ends now.
 *  - The entitlements are due to be asked again: the session ends and the person signs in again through Central,
 *    which asks Central's access check again; the page they wanted is kept as the intended URL.
 *  - With an action (for example central.session:bookings:read): Central must have allowed it at sign-in.
 * Sessions opened by local login carry no Central data and pass through unchanged. If the revocation table
 * cannot be read the request fails with 503; it never continues unchecked.
 */
class CentralSession
{
    public function handle(Request $request, Closure $next, ?string $action = null)
    {
        $central = $request->session()->get(CentralSessionStarter::SESSION_KEY);
        if ($central === null) {
            return $next($request);
        }
        try {
            $result = CentralSessionCheck::evaluate(
                $central,
                new PdoSessionRevocationStore(DB::connection()->getPdo()),
                time(),
                $action,
            );
        } catch (\Throwable $e) {
            abort(503);
        }

        if ($result === CentralSessionCheck::OK) {
            return $next($request);
        }
        if ($result === CentralSessionCheck::FORBIDDEN) {
            abort(403);
        }

        $intended = $request->isMethod('GET') ? $request->fullUrl() : null;
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($result === CentralSessionCheck::EXPIRED && (new CentralConfig())->signInEnabled()) {
            if ($intended !== null) {
                $request->session()->put('url.intended', $intended);
            }

            return redirect()->route('central.signin.login');
        }

        return redirect()->route('user.login')->with('error', 'Your session has ended. Please sign in again.');
    }
}
