<?php
declare(strict_types=1);

namespace App\Central\Config;

use App\Central\CentralException;
use App\Central\Http\Origin;

/**
 * Central settings, read from the environment. No value here is a default for an operator-owned setting:
 * a missing or empty variable throws a CentralException that names the variable and never shows its value.
 *
 * The TITAN_* names are exactly the ones Central's setup tool (Central tools/logto-provision, file scheduled.env)
 * writes, so that file can be copied into Scheduled's environment as it is. The CENTRAL_* names are Scheduled's
 * own switches and the events secret, which the setup tool does not produce.
 */
final class CentralConfig
{
    /** Product id decided by the owner (Central #181). Audiences and the callback path are built from it. */
    public const SCHEDULED_PRODUCT_ID = 'scheduled';
    public const MIN_SECRET_LENGTH = 32;
    /** Callback path Central registers in Logto for Scheduled: /auth/titan/{application id}/callback. */
    public const CALLBACK_PATH = '/auth/titan/scheduled/callback';
    /** Central's sign-in start. With several companies Central shows its company list there (owner decision 2026-12-13). */
    public const COMPANY_LIST_PATH = '/auth/central/start';
    /** Scheduled's sign-in start: where Central hands the person back with the chosen company (Central oidcStartPath). */
    public const START_PATH = '/auth/titan/scheduled/start';
    /** Scopes Central's setup tool writes. openid is required; profile and email are what every app asks for. */
    public const DEFAULT_SCOPES = 'openid profile email';
    /** Scopes Scheduled may ask Logto for. Organisation scopes are left out: the company comes from Central. */
    private const ALLOWED_SCOPES = ['openid', 'profile', 'email', 'offline_access'];
    /** Permission the service client is granted on its resource by Central's setup tool. */
    public const SERVICE_SCOPE = 'service:call';

    /** @var null|\Closure(string):?string */
    private readonly ?\Closure $lookup;

    /** @param null|\Closure(string):?string $lookup Test seam. Defaults to the process environment. */
    public function __construct(?\Closure $lookup = null)
    {
        $this->lookup = $lookup;
    }

    /** Central's own origin (https://titanzero.pro): the access check and the company list live here. */
    public function centralOrigin(): string
    {
        return $this->originOnly('TITAN_CENTRAL_ORIGIN');
    }

    /** Central's company list. A person with several companies is sent here; Scheduled never picks one itself. */
    public function companyListUrl(): string
    {
        return $this->centralOrigin().self::COMPANY_LIST_PATH;
    }

    /**
     * Key for Central's company hand-back (TITAN_CENTRAL_HANDBACK_SECRET, written by Central's setup tool): 64 hex
     * characters, used as 32 bytes. Null while unset, which keeps the hand-back off.
     */
    public function companyHandbackSecret(): ?string
    {
        $value = $this->optional('TITAN_CENTRAL_HANDBACK_SECRET');
        if ($value !== null && preg_match('/\A[0-9a-fA-F]{64}\z/', $value) !== 1) {
            throw new CentralException('config_invalid', 'TITAN_CENTRAL_HANDBACK_SECRET must be 64 hex characters.');
        }

        return $value === null ? null : strtolower($value);
    }

    /** Where Central hands the person back: Scheduled's origin (from the callback) plus /auth/titan/scheduled/start. */
    public function companyHandbackReturnUrl(): string
    {
        return Origin::of($this->oidcRedirectUri(), $this->allowInsecureLocalhost()).self::START_PATH;
    }

    /**
     * Scheduled's product id, the aud of Central's company hand-back. Fixed by the owner's decision; when the setup
     * tool's TITAN_PRODUCT_ID is present it must agree.
     */
    public function productId(): string
    {
        $value = $this->optional('TITAN_PRODUCT_ID');
        if ($value !== null && $value !== self::SCHEDULED_PRODUCT_ID) {
            throw new CentralException('config_invalid', 'TITAN_PRODUCT_ID must be '.self::SCHEDULED_PRODUCT_ID.'.');
        }

        return self::SCHEDULED_PRODUCT_ID;
    }

    /** Access check endpoint on Central (GET /v1/access/check). */
    public function accessCheckUrl(): string
    {
        return $this->centralOrigin().'/v1/access/check';
    }

    /** Logto issuer, for example https://auth.titanzero.io/oidc. Discovery and every endpoint must be on its origin. */
    public function oidcIssuer(): string
    {
        $issuer = $this->required('TITAN_OIDC_ISSUER');
        Origin::of($issuer, $this->allowInsecureLocalhost());
        if (str_contains($issuer, '?') || str_contains($issuer, '#') || str_ends_with($issuer, '/')) {
            throw new CentralException('config_invalid', 'TITAN_OIDC_ISSUER must be the issuer URL with no query, fragment or trailing slash.');
        }

        return $issuer;
    }

    public function oidcIssuerOrigin(): string
    {
        return Origin::of($this->oidcIssuer(), $this->allowInsecureLocalhost());
    }

    public function oidcDiscoveryUrl(): string
    {
        return $this->oidcIssuer().'/.well-known/openid-configuration';
    }

    /** Optional cross-check. When set, the discovery document must name exactly this JWKS address. */
    public function oidcJwksUri(): ?string
    {
        $value = $this->optional('TITAN_OIDC_JWKS_URI');
        if ($value !== null) {
            Origin::assertSame($value, $this->oidcIssuerOrigin(), $this->allowInsecureLocalhost());
        }

        return $value;
    }

    public function oidcClientId(): string
    {
        return $this->required('TITAN_OIDC_CLIENT_ID');
    }

    public function oidcClientSecret(): string
    {
        return $this->required('TITAN_OIDC_CLIENT_SECRET');
    }

    /** In Logto the ID token aud is the application's client ID, so that is the audience Scheduled checks. */
    public function oidcAudience(): string
    {
        return $this->oidcClientId();
    }

    /** Exact callback registered in Logto: https://<scheduled host>/auth/titan/scheduled/callback. */
    public function oidcRedirectUri(): string
    {
        $uri = $this->required('TITAN_OIDC_REDIRECT_URI');
        $this->assertAppUri('TITAN_OIDC_REDIRECT_URI', $uri);
        if (parse_url($uri, PHP_URL_PATH) !== self::CALLBACK_PATH) {
            throw new CentralException('config_invalid', 'TITAN_OIDC_REDIRECT_URI must end in '.self::CALLBACK_PATH.'.');
        }

        return $uri;
    }

    /** Where Logto sends the browser after sign-out. Must be on the same origin as the callback. */
    public function oidcPostLogoutRedirectUri(): string
    {
        $uri = $this->required('TITAN_OIDC_POST_LOGOUT_REDIRECT_URI');
        $this->assertAppUri('TITAN_OIDC_POST_LOGOUT_REDIRECT_URI', $uri);
        if (Origin::of($uri, $this->allowInsecureLocalhost()) !== Origin::of($this->oidcRedirectUri(), $this->allowInsecureLocalhost())) {
            throw new CentralException('config_invalid', 'TITAN_OIDC_POST_LOGOUT_REDIRECT_URI must be on the same origin as TITAN_OIDC_REDIRECT_URI.');
        }

        return $uri;
    }

    /** Sign-in resource. Sent as `resource` so Logto issues a JWT access token that Central's access check accepts. */
    public function oidcResource(): string
    {
        return $this->exact('TITAN_OIDC_RESOURCE', 'urn:titan-central:app:'.self::SCHEDULED_PRODUCT_ID);
    }

    public function oidcScopes(): string
    {
        $value = $this->optional('TITAN_OIDC_SCOPES') ?? self::DEFAULT_SCOPES;
        $scopes = preg_split('/\s+/', $value) ?: [];
        if (!in_array('openid', $scopes, true) || array_diff($scopes, self::ALLOWED_SCOPES) !== []) {
            throw new CentralException('config_invalid', 'TITAN_OIDC_SCOPES must include openid and only openid, profile, email or offline_access.');
        }

        return implode(' ', array_values(array_unique($scopes)));
    }

    /** Logto token endpoint for the client-credentials grant. Must be on the issuer's origin. */
    public function serviceTokenUrl(): string
    {
        $url = $this->required('TITAN_SERVICE_TOKEN_URL');
        Origin::assertSame($url, $this->oidcIssuerOrigin(), $this->allowInsecureLocalhost());

        return $url;
    }

    public function serviceClientId(): string
    {
        return $this->required('TITAN_SERVICE_CLIENT_ID');
    }

    public function serviceClientSecret(): string
    {
        return $this->required('TITAN_SERVICE_CLIENT_SECRET');
    }

    /** Client-credentials resource for Scheduled: urn:titan-central:product:<product id>. Logto takes `resource`. */
    public function serviceResource(): string
    {
        return $this->exact('TITAN_SERVICE_RESOURCE', $this->serviceAudience());
    }

    /** The service audience is fixed by the product id; it is not an operator choice. */
    public function serviceAudience(): string
    {
        return 'urn:titan-central:product:'.self::SCHEDULED_PRODUCT_ID;
    }

    public function eventsSecret(): string
    {
        $secret = $this->required('CENTRAL_EVENTS_HMAC_SECRET');
        if (strlen($secret) < self::MIN_SECRET_LENGTH) {
            throw new CentralException('config_invalid', 'CENTRAL_EVENTS_HMAC_SECRET must be at least '.self::MIN_SECRET_LENGTH.' characters.');
        }

        return $secret;
    }

    /**
     * Central sign-in is off unless CENTRAL_SIGNIN_ENABLED is exactly 1 or true (case-insensitive).
     * Any other value, including empty or unset, keeps the Central routes inert.
     */
    public function signInEnabled(): bool
    {
        $value = $this->lookup('CENTRAL_SIGNIN_ENABLED');

        return $value !== null && in_array(strtolower(trim($value)), ['1', 'true'], true);
    }

    /** The one organisation whose signed events this Scheduled installation accepts. */
    public function eventsOrganisationId(): string
    {
        $id = strtolower($this->required('CENTRAL_EVENTS_ORGANISATION_ID'));
        if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $id)) {
            throw new CentralException('config_invalid', 'CENTRAL_EVENTS_ORGANISATION_ID must be a UUID.');
        }

        return $id;
    }

    /** The inbound event route is off unless CENTRAL_EVENTS_ENABLED is exactly 1 or true. */
    public function eventsEnabled(): bool
    {
        return in_array(strtolower((string) $this->lookup('CENTRAL_EVENTS_ENABLED')), ['1', 'true'], true);
    }

    public function allowInsecureLocalhost(): bool
    {
        return $this->lookup('TITAN_ALLOW_INSECURE_LOCALHOST') === '1';
    }

    private function originOnly(string $name): string
    {
        $value = $this->required($name);
        $origin = Origin::of($value, $this->allowInsecureLocalhost());
        if (strtolower(rtrim($value, '/')) !== $origin) {
            throw new CentralException('config_invalid', "{$name} must be an origin with no path, query or fragment.");
        }

        return $origin;
    }

    private function assertAppUri(string $name, string $uri): void
    {
        Origin::of($uri, $this->allowInsecureLocalhost());
        if (str_contains($uri, '?') || str_contains($uri, '#')) {
            throw new CentralException('config_invalid', "{$name} must have no query or fragment.");
        }
    }

    private function exact(string $name, string $expected): string
    {
        $value = $this->required($name);
        if ($value !== $expected) {
            throw new CentralException('config_invalid', "{$name} must be {$expected}.");
        }

        return $value;
    }

    private function optional(string $name): ?string
    {
        $value = $this->lookup($name);

        return $value === null || trim($value) === '' ? null : trim($value);
    }

    private function required(string $name): string
    {
        $value = $this->lookup($name);
        if ($value === null || trim($value) === '') {
            throw new CentralException('config_missing', "Missing required environment variable {$name}.");
        }

        return trim($value);
    }

    private function lookup(string $name): ?string
    {
        if ($this->lookup !== null) {
            return ($this->lookup)($name);
        }
        $value = getenv($name);

        return $value === false ? null : $value;
    }
}
