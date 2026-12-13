<?php

namespace App\Http\Controllers\Central;

use App\Central\Access\AccessCheckClient;
use App\Central\CentralException;
use App\Central\Config\CentralConfig;
use App\Central\Http\CurlHttpTransport;
use App\Central\Link\DatabaseCentralUserLinkResolver;
use App\Central\Oidc\CentralSignIn;
use App\Central\Oidc\OidcDiscovery;
use App\Central\Session\CentralSessionStarter;
use App\Central\Session\PdoSessionRevocationStore;
use App\Central\Session\SessionStart;
use App\Http\Controllers\Controller;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Central sign-in for the web user guard, at the paths Central registers in Logto for Scheduled:
 *   GET  /auth/titan/scheduled/start     send the browser to Logto (Central's sign-in)
 *   GET  /auth/titan/scheduled/callback  verify, pick the company the Central way, ask Central's access check
 *   POST /auth/titan/scheduled/logout    end the local session, then Logto's session
 * start and callback return 404 unless CENTRAL_SIGNIN_ENABLED is on.
 * logout always ends the local session, whatever the flag says, so a Central session can never be stuck.
 * Only an existing local user reached through an approved non-revoked database link can sign in, and only when
 * Central allows session:open for that company. A person linked in several companies is sent to Central's company
 * list. This controller never creates users and never touches the admin guard. Local, Google and Facebook login
 * are separate and unchanged.
 */
class CentralSignInController extends Controller
{
    private const FAILURE_MESSAGE = 'Sign-in with Central failed. Please try again.';
    private const UNAVAILABLE_MESSAGE = 'Central could not confirm your access just now. Please try again shortly.';

    public function login(Request $request)
    {
        [, $signIn] = $this->signIn();
        try {
            $authorization = $signIn->begin();
        } catch (CentralException $e) {
            // Discovery or transport failure: send the user back to login with a generic message, never a 500.
            return $this->failed($request);
        }
        $request->session()->put(CentralSignIn::SESSION_KEY, [
            'state' => $authorization->state,
            'nonce' => $authorization->nonce,
            'code_verifier' => $authorization->codeVerifier,
        ]);

        return redirect()->away($authorization->url);
    }

    public function callback(Request $request)
    {
        [$config, $signIn] = $this->signIn();
        $pending = $request->session()->pull(CentralSignIn::SESSION_KEY, []);

        if ($request->filled('error')) {
            return $this->failed($request);
        }

        try {
            $verified = $signIn->complete(
                is_array($pending) ? $pending : [],
                $this->stringInput($request->query('state')),
                $this->stringInput($request->query('code')),
            );
        } catch (CentralException $e) {
            return $this->failed($request);
        }

        try {
            $start = $this->starter($config)->start($verified);
            $user = $start->kind === SessionStart::SIGNED_IN ? User::find($start->localUserId) : null;
        } catch (\Throwable $e) {
            // Missing migrations, an unavailable database or Central never bypass the checks: no sign-in.
            return $this->failed($request, self::UNAVAILABLE_MESSAGE);
        }

        if ($start->kind === SessionStart::CHOOSE_COMPANY) {
            // Several companies: Central's list decides (owner decision 2026-12-13). Scheduled never picks one.
            return redirect()->away((string) $start->redirectUrl);
        }
        if ($start->kind === SessionStart::UNAVAILABLE) {
            return $this->failed($request, self::UNAVAILABLE_MESSAGE);
        }
        if ($start->kind !== SessionStart::SIGNED_IN || $user === null || (string) $user->status === '0') {
            return $this->failed($request);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put(CentralSessionStarter::SESSION_KEY, $start->session);

        return redirect()->intended(route('user-dashboard'));
    }

    public function logout(Request $request)
    {
        // Local logout first. It does not read the Central flag, so it works whether sign-in is on or off.
        $wasCentral = is_array($request->session()->get(CentralSessionStarter::SESSION_KEY));
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        $endSession = $wasCentral ? $this->logtoSignOutUrl() : null;
        if ($endSession !== null) {
            return redirect()->away($endSession);
        }

        return redirect()->route('user.login');
    }

    /**
     * Logto's end-session URL with Scheduled's registered post-logout address, or null when it cannot be built.
     * Never throws: the local session is already gone, and a missing setting only skips the Logto step.
     */
    private function logtoSignOutUrl(): ?string
    {
        try {
            $config = new CentralConfig();
            $endpoint = $this->discovery($config)->endSessionEndpoint();
            if ($endpoint === null) {
                return null;
            }

            return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').http_build_query([
                'client_id' => $config->oidcClientId(),
                'post_logout_redirect_uri' => $config->oidcPostLogoutRedirectUri(),
            ], '', '&', PHP_QUERY_RFC3986);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function stringInput(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private function failed(Request $request, string $message = self::FAILURE_MESSAGE)
    {
        $request->session()->forget(CentralSignIn::SESSION_KEY);

        return redirect()->route('user.login')->with('error', $message);
    }

    private function discovery(CentralConfig $config): OidcDiscovery
    {
        return new OidcDiscovery(
            new CurlHttpTransport(10, $config->allowInsecureLocalhost()),
            $config->oidcIssuer(),
            $config->allowInsecureLocalhost(),
            $config->oidcJwksUri(),
        );
    }

    private function starter(CentralConfig $config): CentralSessionStarter
    {
        return new CentralSessionStarter(
            new DatabaseCentralUserLinkResolver(),
            new AccessCheckClient(
                new CurlHttpTransport(10, $config->allowInsecureLocalhost()),
                $config->accessCheckUrl(),
                $config->centralOrigin(),
                $config->allowInsecureLocalhost(),
            ),
            new PdoSessionRevocationStore(DB::connection()->getPdo()),
            $config->companyListUrl(),
        );
    }

    /**
     * Builds the sign-in service from the environment. Aborts with 404 while the flag is off, so the routes
     * look absent. Only a 404 is returned in that case, with no configuration detail. A setting that is missing
     * or invalid fails the sign-in with the generic message instead of a 500.
     *
     * @return array{0:CentralConfig, 1:CentralSignIn}
     */
    private function signIn(): array
    {
        $config = new CentralConfig();
        if (!$config->signInEnabled()) {
            abort(404);
        }
        try {
            $signIn = new CentralSignIn(
                new CurlHttpTransport(10, $config->allowInsecureLocalhost()),
                $this->discovery($config),
                $config->oidcClientId(),
                $config->oidcClientSecret(),
                $config->oidcRedirectUri(),
                $config->oidcResource(),
                null,
                $config->oidcScopes(),
            );
        } catch (CentralException $e) {
            abort(redirect()->route('user.login')->with('error', self::FAILURE_MESSAGE));
        }

        return [$config, $signIn];
    }
}
