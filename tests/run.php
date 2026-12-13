<?php
declare(strict_types=1);

/* Unit tests for the Central integration. No network, no database. Run: composer test */

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = dirname(__DIR__).'/core/app/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    if (is_file($file)) {
        require $file;
    }
});

use App\Central\Access\AccessCheckClient;
use App\Central\Access\AccessDecision;
use App\Central\CentralException;
use App\Central\Config\CentralConfig;
use App\Central\Link\CentralUserLinkResolver;
use App\Central\Session\CentralSessionCheck;
use App\Central\Session\CentralSessionStarter;
use App\Central\Session\PdoSessionRevocationStore;
use App\Central\Session\SessionRevocationStore;
use App\Central\Session\SessionRevokedHandler;
use App\Central\Session\SessionStart;
use App\Central\Events\EventConsumer;
use App\Central\Events\InMemoryProcessedEventStore;
use App\Central\Events\SignedEventVerifier;
use App\Central\Flags\FlagReader;
use App\Central\Handback\CompanyChoice;
use App\Central\Handback\CompanyHandback;
use App\Central\Http\HttpTransport;
use App\Central\Link\NoExistingLinkResolver;
use App\Central\Oidc\CentralSignIn;
use App\Central\Oidc\IdTokenVerifier;
use App\Central\Oidc\AuthorizationRequest;
use App\Central\Oidc\IdTokenClaims;
use App\Central\Oidc\OidcDiscovery;
use App\Central\Oidc\Pkce;
use App\Central\Service\ServiceTokenClient;

final class FakeHttp implements HttpTransport
{
    /** @var list<array{string,string,array}> */
    public array $calls = [];

    /** @param list<array{status:int, json:?array}> $responses */
    public function __construct(private array $responses = [])
    {
    }

    public function postForm(string $url, array $fields, array $headers = []): array
    {
        $this->calls[] = ['POST', $url, $headers, $fields];

        return array_shift($this->responses) ?? ['status' => 599, 'json' => null];
    }

    public function getJson(string $url, array $headers = []): array
    {
        $this->calls[] = ['GET', $url, $headers];

        return array_shift($this->responses) ?? ['status' => 599, 'json' => null];
    }
}

$passed = 0;
$failures = [];
function check(bool $condition, string $label): void
{
    global $passed, $failures;
    if ($condition) {
        $passed++;
    } else {
        $failures[] = $label;
    }
}
function reasonOf(callable $fn): ?string
{
    try {
        $fn();
    } catch (CentralException $e) {
        return $e->reason;
    }

    return null;
}
function b64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}
function jwt(array $payload): string
{
    return b64url('{"alg":"none"}').'.'.b64url(json_encode($payload)).'.'.b64url('sig');
}
function envFrom(array $env): CentralConfig
{
    return new CentralConfig(static fn (string $name): ?string => $env[$name] ?? null);
}
function discoveryDoc(string $origin = 'https://central.example'): array
{
    return [
        'issuer' => $origin.'/oidc',
        'authorization_endpoint' => $origin.'/oidc/auth',
        'token_endpoint' => $origin.'/oidc/token',
        'jwks_uri' => $origin.'/oidc/jwks',
    ];
}
function signedBody(array $unsigned, string $secret): string
{
    $object = json_decode(json_encode($unsigned), false, 32, JSON_THROW_ON_ERROR);
    $object->signature = hash_hmac('sha256', SignedEventVerifier::canonicalJson($object), $secret);

    return json_encode($object, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

// --- Config -----------------------------------------------------------------
// Names and values are the ones Central's setup tool writes for Scheduled (Central tools/logto-provision).
$provisioned = [
    'TITAN_CENTRAL_ORIGIN' => 'https://titanzero.pro',
    'TITAN_OIDC_ISSUER' => 'https://auth.titanzero.io/oidc',
    'TITAN_OIDC_JWKS_URI' => 'https://auth.titanzero.io/oidc/jwks',
    'TITAN_OIDC_CLIENT_ID' => 'scheduled-client',
    'TITAN_OIDC_CLIENT_SECRET' => 'client-secret-value',
    'TITAN_OIDC_REDIRECT_URI' => 'https://app.scheduledat.work/auth/titan/scheduled/callback',
    'TITAN_OIDC_POST_LOGOUT_REDIRECT_URI' => 'https://app.scheduledat.work/',
    'TITAN_OIDC_RESOURCE' => 'urn:titan-central:app:scheduled',
    'TITAN_OIDC_SCOPES' => 'openid profile email',
    'TITAN_SERVICE_TOKEN_URL' => 'https://auth.titanzero.io/oidc/token',
    'TITAN_SERVICE_CLIENT_ID' => 'scheduled-svc',
    'TITAN_SERVICE_CLIENT_SECRET' => 'svc-secret-value',
    'TITAN_SERVICE_RESOURCE' => 'urn:titan-central:product:scheduled',
];
$cfgOk = envFrom($provisioned);
$cfgWith = fn (array $over) => envFrom(array_merge($provisioned, $over));
$cfg = envFrom([]);
$e = null;
try {
    $cfg->centralOrigin();
} catch (CentralException $e) {
}
check($e?->reason === 'config_missing' && str_contains($e->getMessage(), 'TITAN_CENTRAL_ORIGIN'), 'config: missing Central origin names the variable');
check(reasonOf(fn () => envFrom(['TITAN_CENTRAL_ORIGIN' => 'http://titanzero.pro'])->centralOrigin()) === 'insecure_url', 'config: http origin refused');
check(reasonOf(fn () => envFrom(['TITAN_CENTRAL_ORIGIN' => 'https://titanzero.pro/central'])->centralOrigin()) === 'config_invalid', 'config: origin with a path refused');
check(envFrom(['TITAN_CENTRAL_ORIGIN' => 'https://titanzero.pro/'])->centralOrigin() === 'https://titanzero.pro', 'config: origin normalised');
check(envFrom(['TITAN_CENTRAL_ORIGIN' => 'http://localhost:8787', 'TITAN_ALLOW_INSECURE_LOCALHOST' => '1'])->centralOrigin() === 'http://localhost:8787', 'config: localhost http allowed only in dev');
check($cfgOk->companyListUrl() === 'https://titanzero.pro/auth/central/start', "config: Central's company list is on Central's origin");
check($cfgOk->accessCheckUrl() === 'https://titanzero.pro/v1/access/check', 'config: access check is on Central\'s origin');
check($cfgOk->oidcDiscoveryUrl() === 'https://auth.titanzero.io/oidc/.well-known/openid-configuration', 'config: discovery derived from the Logto issuer');
check($cfgOk->oidcIssuerOrigin() === 'https://auth.titanzero.io', 'config: Logto origin is separate from Central origin');
check(reasonOf(fn () => $cfgWith(['TITAN_OIDC_ISSUER' => 'https://auth.titanzero.io/oidc/'])->oidcIssuer()) === 'config_invalid', 'config: issuer with trailing slash refused');
check(reasonOf(fn () => $cfgWith(['TITAN_OIDC_JWKS_URI' => 'https://titanzero.pro/oidc/jwks'])->oidcJwksUri()) === 'origin_mismatch', 'config: JWKS off the issuer origin refused');
check($cfgWith(['TITAN_OIDC_JWKS_URI' => ''])->oidcJwksUri() === null, 'config: JWKS cross-check is optional');
check($cfgOk->oidcRedirectUri() === 'https://app.scheduledat.work/auth/titan/scheduled/callback', 'config: registered callback accepted');
check(reasonOf(fn () => $cfgWith(['TITAN_OIDC_REDIRECT_URI' => 'https://app.scheduledat.work/auth/titan/callback'])->oidcRedirectUri()) === 'config_invalid', 'config: callback on another path refused');
check(reasonOf(fn () => $cfgWith(['TITAN_OIDC_REDIRECT_URI' => 'https://app.scheduledat.work/auth/titan/scheduled/callback?x=1'])->oidcRedirectUri()) === 'config_invalid', 'config: callback with a query refused');
check($cfgOk->oidcPostLogoutRedirectUri() === 'https://app.scheduledat.work/', 'config: post-logout address accepted');
check(reasonOf(fn () => $cfgWith(['TITAN_OIDC_POST_LOGOUT_REDIRECT_URI' => 'https://evil.example/'])->oidcPostLogoutRedirectUri()) === 'config_invalid', 'config: post-logout on another origin refused');
check($cfgOk->oidcResource() === 'urn:titan-central:app:scheduled', 'config: sign-in resource accepted');
check(reasonOf(fn () => $cfgWith(['TITAN_OIDC_RESOURCE' => 'urn:titan-central:app:sorted'])->oidcResource()) === 'config_invalid', "config: another app's sign-in resource refused");
check($cfgOk->oidcAudience() === 'scheduled-client', 'config: ID token audience is the client ID (Logto)');
check($cfgWith(['TITAN_OIDC_SCOPES' => ''])->oidcScopes() === 'openid profile email', 'config: default scopes');
check(reasonOf(fn () => $cfgWith(['TITAN_OIDC_SCOPES' => 'openid urn:logto:scope:organizations'])->oidcScopes()) === 'config_invalid', 'config: organisation scope refused (company comes from Central)');
check(reasonOf(fn () => $cfgWith(['TITAN_OIDC_SCOPES' => 'profile email'])->oidcScopes()) === 'config_invalid', 'config: scopes without openid refused');
check($cfgOk->serviceTokenUrl() === 'https://auth.titanzero.io/oidc/token', 'config: service token URL accepted');
check(reasonOf(fn () => $cfgWith(['TITAN_SERVICE_TOKEN_URL' => 'https://titanzero.pro/oidc/token'])->serviceTokenUrl()) === 'origin_mismatch', 'config: service token URL off the issuer origin refused');
check($cfgOk->serviceResource() === 'urn:titan-central:product:scheduled', 'config: service resource accepted');
check(reasonOf(fn () => $cfgWith(['TITAN_SERVICE_RESOURCE' => 'urn:titan-central:product:sorted'])->serviceResource()) === 'config_invalid', "config: another product's service resource refused");
check(reasonOf(fn () => envFrom(['CENTRAL_EVENTS_HMAC_SECRET' => 'short'])->eventsSecret()) === 'config_invalid', 'config: short event secret refused');
check(envFrom(['CENTRAL_EVENTS_HMAC_SECRET' => str_repeat('k', 32)])->eventsSecret() === str_repeat('k', 32), 'config: 32-char secret accepted');
check(envFrom([])->serviceAudience() === 'urn:titan-central:product:scheduled', 'config: service audience from product id');
check(reasonOf(fn () => envFrom(['TITAN_OIDC_CLIENT_SECRET' => '   '])->oidcClientSecret()) === 'config_missing', 'config: blank value treated as unset');

// --- PKCE and authorization request ----------------------------------------
check(Pkce::challenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk') === 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', 'pkce: RFC 7636 S256 vector');
check(strlen(Pkce::verifier()) === 43, 'pkce: verifier length');
check(reasonOf(fn () => Pkce::assertVerifier('too-short')) === 'pkce_invalid', 'pkce: short verifier refused');

$http = new FakeHttp([['status' => 200, 'json' => discoveryDoc()]]);
$discovery = new OidcDiscovery($http, 'https://central.example/oidc');
$request = AuthorizationRequest::create($discovery, 'scheduled-client', 'https://scheduled.example/auth/titan/scheduled/callback', 'urn:titan-central:app:scheduled');
parse_str((string) parse_url($request->url, PHP_URL_QUERY), $q);
check($http->calls[0][1] === 'https://central.example/oidc/.well-known/openid-configuration', 'oidc: discovery read from the issuer');
check(str_starts_with($request->url, 'https://central.example/oidc/auth?'), 'oidc: authorize endpoint from discovery');
check(($q['resource'] ?? '') === 'urn:titan-central:app:scheduled', 'oidc: sign-in resource sent so the access token is a JWT');
check(($q['scope'] ?? '') === 'openid profile email', 'oidc: scopes sent');
check(($q['code_challenge_method'] ?? '') === 'S256' && ($q['response_type'] ?? '') === 'code', 'oidc: PKCE S256 code flow');
check(($q['state'] ?? '') === $request->state && ($q['nonce'] ?? '') === $request->nonce, 'oidc: state and nonce sent');
check(!str_contains($request->url, $request->codeVerifier), 'oidc: code verifier not in browser URL');
check(reasonOf(fn () => AuthorizationRequest::assertState('abc', 'abd')) === 'state_mismatch', 'oidc: state mismatch refused');
check(reasonOf(fn () => AuthorizationRequest::assertState('abc', null)) === 'state_mismatch', 'oidc: missing state refused');
AuthorizationRequest::assertState('abc', 'abc');
check(true, 'oidc: matching state accepted');

$discoveryWith = fn (array $doc, ?string $jwks = null) => (new OidcDiscovery(new FakeHttp([['status' => 200, 'json' => $doc]]), 'https://central.example/oidc', false, $jwks))->document();
check(reasonOf(fn () => $discoveryWith(array_merge(discoveryDoc(), ['token_endpoint' => 'https://evil.example/token']))) === 'origin_mismatch', 'oidc: cross-origin endpoint refused');
check(reasonOf(fn () => $discoveryWith(['issuer' => 'https://central.example/oidc'])) === 'discovery_incomplete', 'oidc: incomplete discovery refused');
check(reasonOf(fn () => $discoveryWith(array_merge(discoveryDoc(), ['issuer' => 'https://central.example/other']))) === 'wrong_issuer', 'oidc: discovery for another issuer refused');
check(reasonOf(fn () => $discoveryWith(discoveryDoc(), 'https://central.example/oidc/other-jwks')) === 'jwks_mismatch', 'oidc: JWKS other than TITAN_OIDC_JWKS_URI refused');
check(reasonOf(fn () => $discoveryWith(array_merge(discoveryDoc(), ['end_session_endpoint' => 'https://evil.example/session/end']))) === 'origin_mismatch', 'oidc: cross-origin end-session endpoint refused');
check((new OidcDiscovery(new FakeHttp([['status' => 200, 'json' => array_merge(discoveryDoc(), ['end_session_endpoint' => 'https://central.example/oidc/session/end'])]]), 'https://central.example/oidc'))->endSessionEndpoint() === 'https://central.example/oidc/session/end', 'oidc: end-session endpoint read from discovery');

// --- ID token claims --------------------------------------------------------
$now = 1_800_000_000;
$good = ['iss' => 'https://central.example/oidc', 'aud' => 'scheduled-client', 'exp' => $now + 300, 'iat' => $now - 5, 'nonce' => 'n1', 'sub' => 'user-1', 'titan_organisation_id' => '0f8fad5b-d9cb-469f-a165-70867728950e'];
$idCheck = fn (array $c, string $nonce = 'n1') => IdTokenClaims::assertValid($c, 'https://central.example/oidc', 'scheduled-client', $nonce, $now);
$idCheck($good);
check(true, 'id token: valid claims accepted');
$idCheck(array_merge($good, ['aud' => ['other', 'scheduled-client']]));
check(true, 'id token: audience list accepted');
check(reasonOf(fn () => $idCheck(array_merge($good, ['iss' => 'https://evil.example/oidc']))) === 'wrong_issuer', 'id token: wrong issuer refused');
check(reasonOf(fn () => $idCheck(array_merge($good, ['aud' => 'sorted-client']))) === 'wrong_audience', 'id token: wrong audience refused');
check(reasonOf(fn () => $idCheck(array_merge($good, ['exp' => $now - 61]))) === 'expired', 'id token: expired refused');
check(reasonOf(fn () => $idCheck($good, 'other-nonce')) === 'nonce_mismatch', 'id token: state/nonce mismatch refused');
check(reasonOf(fn () => $idCheck(array_diff_key($good, ['sub' => 1]))) === 'missing_subject', 'id token: missing subject refused');

// --- Service token client ---------------------------------------------------
$svcUrl = 'https://central.example/oidc/token';
$accessFor = fn (string $aud, int $exp) => jwt(['aud' => $aud, 'exp' => $exp, 'sub' => 'svc']);
$t = 1_000;
$clock = function () use (&$t): int { return $t; };
$http = new FakeHttp([
    ['status' => 200, 'json' => ['access_token' => $accessFor('urn:titan-central:product:scheduled', 1300), 'expires_in' => 300]],
    ['status' => 200, 'json' => ['access_token' => $accessFor('urn:titan-central:product:scheduled', 1000 + 2000), 'expires_in' => 2000]],
]);
$svc = new ServiceTokenClient($http, $svcUrl, 'https://central.example', 'scheduled-svc', 'svc-secret-value', 'urn:titan-central:product:scheduled', false, $clock);
$first = $svc->accessToken();
$second = $svc->accessToken();
check($first === $second && count(array_filter($http->calls, fn ($c) => $c[0] === 'POST')) === 1, 'service: token cached');
check($http->calls[0][1] === $svcUrl, 'service: token from TITAN_SERVICE_TOKEN_URL');
check(str_contains(implode(' ', $http->calls[0][2]), 'Authorization: Basic '), 'service: client credentials sent as basic auth');
check(($http->calls[0][3]['resource'] ?? null) === 'urn:titan-central:product:scheduled' && !isset($http->calls[0][3]['audience']), 'service: Logto resource sent, not audience');
check(($http->calls[0][3]['scope'] ?? null) === 'service:call' && ($http->calls[0][3]['grant_type'] ?? null) === 'client_credentials', 'service: service:call scope with client credentials');
$t = 1_000 + 300 - 30; // inside the 60 s refresh margin
$svc->accessToken();
check(count(array_filter($http->calls, fn ($c) => $c[0] === 'POST')) === 2, 'service: refreshed before expiry');

$wrong = new FakeHttp([
    ['status' => 200, 'json' => ['access_token' => $accessFor('urn:titan-central:product:sorted', 2000), 'expires_in' => 300]],
]);
$wrongSvc = new ServiceTokenClient($wrong, $svcUrl, 'https://central.example', 'scheduled-svc', 'svc-secret-value', 'urn:titan-central:product:scheduled', false, fn () => 1_000);
check(reasonOf(fn () => $wrongSvc->accessToken()) === 'wrong_audience', 'service: token for another product refused');
$opaque = new FakeHttp([
    ['status' => 200, 'json' => ['access_token' => 'opaque-token', 'expires_in' => 300]],
]);
$opaqueSvc = new ServiceTokenClient($opaque, $svcUrl, 'https://central.example', 'scheduled-svc', 'svc-secret-value', 'urn:titan-central:product:scheduled', false, fn () => 1_000);
check(reasonOf(fn () => $opaqueSvc->accessToken()) === 'token_not_jwt', 'service: opaque token refused');
$failing = new FakeHttp([
    ['status' => 401, 'json' => ['error' => 'invalid_client', 'secret' => 'svc-secret-value']],
]);
$failingSvc = new ServiceTokenClient($failing, $svcUrl, 'https://central.example', 'scheduled-svc', 'svc-secret-value', 'urn:titan-central:product:scheduled', false, fn () => 1_000);
$msg = '';
try {
    $failingSvc->accessToken();
} catch (CentralException $ex) {
    $msg = $ex->getMessage();
}
check($msg !== '' && !str_contains($msg, 'svc-secret-value'), 'service: failure message has no secret');
check(reasonOf(fn () => $svc->getJson('https://central.example/v1/x?organisation_id=abc')) === 'tenant_param_forbidden', 'service: tenant in query refused before send');
check(reasonOf(fn () => ServiceTokenClient::assertNoTenantParams(['filter' => ['cohort' => 'pilot']])) === 'tenant_param_forbidden', 'service: nested cohort in body refused');
ServiceTokenClient::assertNoTenantParams(['flag' => 'batch_size', 'environment' => 'staging']);
check(true, 'service: clean params accepted');

// --- Feature flags ----------------------------------------------------------
$decl = [
    'sample_flag' => ['type' => 'boolean', 'default' => false],
    'plan_tier' => ['type' => 'enum', 'default' => 'basic', 'allowed' => ['basic', 'pro']],
    'batch_size' => ['type' => 'integer', 'default' => 20, 'min' => 1, 'max' => 100],
];
$flags = new FlagReader($decl);
check($flags->read('sample_flag') === false && $flags->read('plan_tier') === 'basic' && $flags->read('batch_size') === 20, 'flags: declared defaults with no remote');
$answer = fn (array $a) => new FlagReader($decl, static fn (string $k) => $a);
check((new FlagReader($decl, static function (string $k): never { throw new RuntimeException('down'); }))->read('batch_size') === 20, 'flags: remote error returns default');
check($answer(['value' => true, 'source' => 'fallback'])->read('sample_flag') === false, 'flags: fallback answer returns default');
check($answer(['value' => 'enterprise', 'source' => 'global'])->read('plan_tier') === 'basic', 'flags: value outside enum returns default');
check($answer(['value' => 500, 'source' => 'global'])->read('batch_size') === 20, 'flags: out-of-range integer returns default');
check($answer(['value' => true, 'source' => 'override'])->read('sample_flag') === true, 'flags: valid remote value used');
check(reasonOf(fn () => $flags->read('not_declared')) === 'undeclared_flag', 'flags: undeclared flag refused');
check(reasonOf(fn () => new FlagReader(['x' => ['type' => 'boolean', 'default' => 'yes']])) === 'flag_declaration_invalid', 'flags: bad declared default refused');

// --- Signed events ----------------------------------------------------------
$secret = 'scheduled-test-only-secret-0123456789';
// Produced by Node with Central's canonicalJson (packages/control-plane/src/outbox.ts) and HMAC-SHA256.
$fixture = '{"eventId":"8f14e45f-ceea-4672-9c2a-1d2b3c4d5e6f","organisationId":"6f1d2c3b-4a59-4e6f-8a7b-9c0d1e2f3a4b","sourceProduct":"sorted","eventType":"example","schemaVersion":1,"correlationId":"corr-1","idempotencyKey":"example-1","occurredAt":"2026-11-15T00:00:00Z","payload":{"b":1,"a":{"y":[2,"x/é"],"x":true}},"signature":"5688b3d0b3e506472d5406f80b499ba6a3ad1e3515ccf6afb40ad3d007a6932a"}';
$verifier = new SignedEventVerifier($secret);
$nowOk = strtotime('2026-11-15T00:10:00Z');
check($verifier->verify($fixture, $nowOk)['eventType'] === 'example', 'events: Central-signed fixture verifies');
check(reasonOf(fn () => $verifier->verify(str_replace('"b":1', '"b":2', $fixture), $nowOk)) === 'bad_signature', 'events: tampered payload rejected');
check(reasonOf(fn () => (new SignedEventVerifier(str_repeat('z', 32)))->verify($fixture, $nowOk)) === 'bad_signature', 'events: wrong secret rejected');
check(reasonOf(fn () => $verifier->verify(preg_replace('/,"signature":"[0-9a-f]+"/', '', $fixture), $nowOk)) === 'unsigned', 'events: unsigned rejected');
check(reasonOf(fn () => $verifier->verify($fixture, strtotime('2026-11-17T00:00:00Z'))) === 'stale', 'events: stale rejected');
check(reasonOf(fn () => $verifier->verify($fixture, strtotime('2026-11-14T00:00:00Z'))) === 'from_future', 'events: future-dated rejected');
check(reasonOf(fn () => $verifier->verify(str_repeat(' ', 16385), $nowOk)) === 'body_too_large', 'events: oversized body rejected');

$base = [
    'eventId' => '8f14e45f-ceea-4672-9c2a-1d2b3c4d5e6f', 'organisationId' => '6f1d2c3b-4a59-4e6f-8a7b-9c0d1e2f3a4b',
    'sourceProduct' => 'sorted', 'eventType' => 'example', 'schemaVersion' => 1, 'correlationId' => 'c1',
    'idempotencyKey' => 'k-1', 'occurredAt' => '2026-11-15T00:00:00Z', 'payload' => ['n' => 1],
];
check(reasonOf(fn () => $verifier->verify(signedBody(array_merge($base, ['payload' => ['big' => str_repeat('x', 5000)]]), $secret), $nowOk)) === 'payload_too_large', 'events: oversized payload rejected');

$calls = 0;
$fail = true;
$consumer = new EventConsumer($verifier, new InMemoryProcessedEventStore(), 'scheduled', [
    'example.v1' => function (array $env) use (&$calls, &$fail): void {
        if ($fail) {
            $fail = false;
            throw new RuntimeException('effect failed');
        }
        $calls++;
    },
]);
$body = signedBody($base, $secret);
$threw = false;
try {
    $consumer->handle($body, $nowOk);
} catch (RuntimeException) {
    $threw = true;
}
check($threw && $calls === 0, 'consumer: failed effect propagates and runs nothing');
check($consumer->handle($body, $nowOk) === 'processed' && $calls === 1, 'consumer: retry after failure processes once');
check($consumer->handle($body, $nowOk) === 'duplicate' && $calls === 1, 'consumer: duplicate returns without effect');
check(reasonOf(fn () => $consumer->handle(signedBody(array_merge($base, ['schemaVersion' => 2]), $secret), $nowOk)) === 'unsupported_event', 'consumer: unsupported version refused');
check(reasonOf(fn () => $consumer->handle(str_replace('"n":1', '"n":9', $body), $nowOk)) === 'bad_signature' && $calls === 1, 'consumer: tampered event never reaches the handler');

// --- Internal booking client allowlist --------------------------------------
$bookingConfig = [];
if (!function_exists('config')) {
    function config(string $key, mixed $default = null): mixed
    {
        global $bookingConfig;

        return $bookingConfig[$key] ?? $default;
    }
}
function bookingRefusal(string $operation): ?string
{
    try {
        (new App\Booking\InternalBookingClient())->call(['instance_key' => 'tenant-a'], $operation, []);
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }

    return null;
}
$bookingConfig['booking_internal.contract_operations_enabled'] = false;
foreach (['booking_create', 'booking_cancel', 'booking_reschedule'] as $contract) {
    check(bookingRefusal($contract) === 'Booking contract writes must go through BookingOwnerGateway', "booking client: {$contract} refused without gateway while flag off");
}
$bookingConfig['booking_internal.contract_operations_enabled'] = true;
foreach (['booking_create', 'booking_cancel', 'booking_reschedule'] as $contract) {
    // Flag on still refuses: contract writes never reach the sidecar without BookingOwnerGateway routing.
    check(bookingRefusal($contract) === 'Booking contract writes must go through BookingOwnerGateway', "booking client: {$contract} refused without gateway while flag on");
}
$gatewayRefusal = static function (string $operation): ?string {
    try {
        (new App\Booking\BookingOwnerGateway(new App\Booking\BookingTenantRegistry(), new App\Booking\InternalBookingClient()))->call(1, $operation, []);
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }

    return null;
};
foreach (['booking_create', 'booking_cancel', 'booking_reschedule'] as $contract) {
    check($gatewayRefusal($contract) === 'Unsupported operation', "booking gateway: {$contract} is not a gateway operation");
}
check(bookingRefusal('booking_delete_all') === 'Unsupported booking operation', 'booking client: unknown operation still refused with flag on');
check(bookingRefusal('owner_booking_cancel_all') === 'Unsupported booking operation', 'booking client: near-miss operation still refused');
check(str_contains((string) file_get_contents(dirname(__DIR__).'/core/config/booking_internal.php'), "'contract_operations_enabled'=>env('BOOKING_CONTRACT_OPERATIONS_ENABLED',false)"), 'booking config: contract flag defaults to false');

// --- Central sign-in (flag-gated, Logto ID token, back channel) -------------
function signJws(array $header, array $payload, string $secretKey): string
{
    $h = b64url(json_encode($header));
    $p = b64url(json_encode($payload));

    return $h.'.'.$p.'.'.b64url(sodium_crypto_sign_detached($h.'.'.$p, $secretKey));
}
function jwksFor(string $publicKey, string $kid = 'k1'): array
{
    return ['keys' => [['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => b64url($publicKey), 'kid' => $kid]]];
}
/** Signs with an OpenSSL key; ES* signatures are turned from DER into the JWS r||s form. */
function signOpenssl(array $header, array $payload, \OpenSSLAsymmetricKey $key, int $digest, int $coordinate = 0): string
{
    $h = b64url(json_encode($header));
    $p = b64url(json_encode($payload));
    openssl_sign($h.'.'.$p, $der, $key, $digest);
    if ($coordinate > 0) {
        $offset = 2 + ((ord($der[1]) & 0x80) ? (ord($der[1]) & 0x7f) : 0);
        $rLen = ord($der[$offset + 1]);
        $r = substr($der, $offset + 2, $rLen);
        $sLen = ord($der[$offset + 2 + $rLen + 1]);
        $sv = substr($der, $offset + 2 + $rLen + 2, $sLen);
        $der = str_pad(ltrim($r, "\0"), $coordinate, "\0", STR_PAD_LEFT).str_pad(ltrim($sv, "\0"), $coordinate, "\0", STR_PAD_LEFT);
    }

    return $h.'.'.$p.'.'.b64url($der);
}
function opensslJwk(\OpenSSLAsymmetricKey $key, string $kid): array
{
    $d = openssl_pkey_get_details($key);
    if (isset($d['rsa'])) {
        return ['kty' => 'RSA', 'n' => b64url($d['rsa']['n']), 'e' => b64url($d['rsa']['e']), 'kid' => $kid, 'use' => 'sig'];
    }
    $crv = ['prime256v1' => 'P-256', 'secp384r1' => 'P-384'][$d['ec']['curve_name']];

    return ['kty' => 'EC', 'crv' => $crv, 'x' => b64url($d['ec']['x']), 'y' => b64url($d['ec']['y']), 'kid' => $kid];
}
function signInFor(array $responses, int $now): array
{
    $http = new FakeHttp($responses);
    $discovery = new OidcDiscovery($http, 'https://central.example/oidc');
    $svc = new CentralSignIn($http, $discovery, 'scheduled-client', 'client-secret-value', 'https://scheduled.example/auth/titan/scheduled/callback', 'urn:titan-central:app:scheduled', fn () => $now);

    return [$svc, $http];
}
$sNow = 1_800_000_000;
$kp = sodium_crypto_sign_keypair();
$sk = sodium_crypto_sign_secretkey($kp);
$pk = sodium_crypto_sign_publickey($kp);
$otherPk = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
$claimsBase = ['iss' => 'https://central.example/oidc', 'aud' => 'scheduled-client', 'exp' => $sNow + 300, 'iat' => $sNow - 5, 'nonce' => 'n1', 'sub' => 'user-1'];
$header = ['alg' => 'EdDSA', 'kid' => 'k1', 'typ' => 'JWT'];
$goodIdToken = signJws($header, $claimsBase, $sk);
$pending = ['state' => 'st1', 'nonce' => 'n1', 'code_verifier' => str_repeat('v', 43)];
$discResp = ['status' => 200, 'json' => discoveryDoc()];
$userAccess = jwt(['aud' => 'urn:titan-central:app:scheduled', 'sub' => 'user-1', 'exp' => $sNow + 3600]);
$tokenOk = fn (string $idToken, ?string $access = null) => ['status' => 200, 'json' => ['id_token' => $idToken, 'access_token' => $access ?? $GLOBALS['userAccess'], 'token_type' => 'Bearer']];
$jwksOk = ['status' => 200, 'json' => jwksFor($pk)];

// Flag: off unless exactly on.
check(envFrom([])->signInEnabled() === false, 'signin flag: unset is off');
check(envFrom(['CENTRAL_SIGNIN_ENABLED' => '1'])->signInEnabled() === true, 'signin flag: 1 is on');
check(envFrom(['CENTRAL_SIGNIN_ENABLED' => 'TRUE'])->signInEnabled() === true, 'signin flag: TRUE is on');
check(envFrom(['CENTRAL_SIGNIN_ENABLED' => 'yes'])->signInEnabled() === false && envFrom(['CENTRAL_SIGNIN_ENABLED' => ''])->signInEnabled() === false, 'signin flag: other values stay off');

// ID token signature (EdDSA).
check(IdTokenVerifier::verify($goodIdToken, jwksFor($pk))['sub'] === 'user-1', 'id sig: valid EdDSA token verifies');
$tampered = explode('.', $goodIdToken);
$tampered[1] = b64url(json_encode(array_merge($claimsBase, ['sub' => 'user-2'])));
check(reasonOf(fn () => IdTokenVerifier::verify(implode('.', $tampered), jwksFor($pk))) === 'bad_signature', 'id sig: tampered payload refused');
check(reasonOf(fn () => IdTokenVerifier::verify(signJws($header, $claimsBase, $sk), jwksFor($otherPk))) === 'bad_signature', 'id sig: wrong key refused');
check(reasonOf(fn () => IdTokenVerifier::verify(signJws(['alg' => 'HS256', 'kid' => 'k1'], $claimsBase, $sk), jwksFor($pk))) === 'bad_algorithm', 'id sig: HS256 refused');
check(reasonOf(fn () => IdTokenVerifier::verify(b64url('{"alg":"none"}').'.'.b64url(json_encode($claimsBase)).'.', jwksFor($pk))) === 'token_malformed', 'id sig: alg none with empty signature refused');
check(reasonOf(fn () => IdTokenVerifier::verify(signJws(['alg' => 'none'], $claimsBase, $sk), jwksFor($pk))) === 'bad_algorithm', 'id sig: alg none refused');
check(reasonOf(fn () => IdTokenVerifier::verify($goodIdToken, jwksFor($pk, 'other-kid'))) === 'unknown_key', 'id sig: unknown kid refused');
check(reasonOf(fn () => IdTokenVerifier::verify($goodIdToken, ['keys' => [['kty' => 'RSA', 'n' => 'x', 'e' => 'AQAB', 'kid' => 'k1']]])) === 'unknown_key', 'id sig: key of another type ignored');
check(reasonOf(fn () => IdTokenVerifier::verify('a.b', jwksFor($pk))) === 'token_malformed', 'id sig: two-part token refused');
check(reasonOf(fn () => IdTokenVerifier::verify(str_repeat('a', 9000), jwksFor($pk))) === 'token_malformed', 'id sig: oversized token refused');
check(reasonOf(fn () => IdTokenVerifier::verify(signJws(['alg' => 'EdDSA', 'kid' => 'k1', 'jku' => 'https://evil.example/keys'], $claimsBase, $sk), jwksFor($pk))) === 'token_malformed', 'id sig: jku header refused');

// ID token signature (RS256 and ES384, the RSA and EC keys Logto signs with).
$rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
$ec384 = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
$ec256 = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$rsaWeak = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 1024]);
$logtoJwks = ['keys' => [opensslJwk($rsa, 'rsa1'), opensslJwk($ec384, 'ec1'), opensslJwk($ec256, 'ec2')]];
$rsToken = signOpenssl(['alg' => 'RS256', 'kid' => 'rsa1', 'typ' => 'JWT'], $claimsBase, $rsa, OPENSSL_ALGO_SHA256);
$esToken = signOpenssl(['alg' => 'ES384', 'kid' => 'ec1', 'typ' => 'JWT'], $claimsBase, $ec384, OPENSSL_ALGO_SHA384, 48);
$es256Token = signOpenssl(['alg' => 'ES256', 'kid' => 'ec2', 'typ' => 'JWT'], $claimsBase, $ec256, OPENSSL_ALGO_SHA256, 32);
check(IdTokenVerifier::verify($rsToken, $logtoJwks)['sub'] === 'user-1', 'id sig: valid RS256 token verifies');
check(IdTokenVerifier::verify($esToken, $logtoJwks)['sub'] === 'user-1', 'id sig: valid ES384 token verifies');
check(IdTokenVerifier::verify($es256Token, $logtoJwks)['sub'] === 'user-1', 'id sig: valid ES256 token verifies');
$rsTampered = explode('.', $rsToken);
$rsTampered[1] = b64url(json_encode(array_merge($claimsBase, ['sub' => 'user-2'])));
check(reasonOf(fn () => IdTokenVerifier::verify(implode('.', $rsTampered), $logtoJwks)) === 'bad_signature', 'id sig: tampered RS256 payload refused');
$esTampered = explode('.', $esToken);
$esTampered[1] = b64url(json_encode(array_merge($claimsBase, ['sub' => 'user-2'])));
check(reasonOf(fn () => IdTokenVerifier::verify(implode('.', $esTampered), $logtoJwks)) === 'bad_signature', 'id sig: tampered ES384 payload refused');
check(reasonOf(fn () => IdTokenVerifier::verify(signOpenssl(['alg' => 'RS256', 'kid' => 'ec1'], $claimsBase, $rsa, OPENSSL_ALGO_SHA256), $logtoJwks)) === 'unknown_key', 'id sig: RS256 header with an EC key refused');
check(reasonOf(fn () => IdTokenVerifier::verify(signOpenssl(['alg' => 'ES256', 'kid' => 'ec1'], $claimsBase, $ec384, OPENSSL_ALGO_SHA256, 48), $logtoJwks)) === 'unknown_key', 'id sig: ES256 header with a P-384 key refused');
check(reasonOf(fn () => IdTokenVerifier::verify(signOpenssl(['alg' => 'RS256', 'kid' => 'weak'], $claimsBase, $rsaWeak, OPENSSL_ALGO_SHA256), ['keys' => [opensslJwk($rsaWeak, 'weak')]])) === 'unknown_key', 'id sig: RSA key under 2048 bits refused');
check(reasonOf(fn () => IdTokenVerifier::verify($rsToken, ['keys' => [array_merge(opensslJwk($rsa, 'rsa1'), ['use' => 'enc'])]])) === 'unknown_key', 'id sig: encryption key refused');

// Full back-channel sign-in.
[$svc, $http] = signInFor([$discResp, $tokenOk($goodIdToken), $jwksOk], $sNow);
$verified = $svc->complete($pending, 'st1', 'auth-code-value');
check($verified === ['iss' => 'https://central.example/oidc', 'sub' => 'user-1', 'accessToken' => $userAccess, 'accessTokenExpiresAt' => $sNow + 3600], 'signin: verified issuer, subject and access token returned');
check($http->calls[1][0] === 'POST' && $http->calls[1][1] === 'https://central.example/oidc/token', 'signin: code exchanged at token endpoint over POST');
check(str_starts_with($http->calls[1][2][0] ?? '', 'Authorization: Basic '), 'signin: client authenticated with basic auth');
check(($http->calls[1][3]['resource'] ?? null) === 'urn:titan-central:app:scheduled', 'signin: resource sent with the code exchange');
check(($http->calls[1][3]['redirect_uri'] ?? null) === 'https://scheduled.example/auth/titan/scheduled/callback', 'signin: registered callback sent with the code exchange');
[$svc] = signInFor([$discResp, $tokenOk(signOpenssl(['alg' => 'RS256', 'kid' => 'rsa1'], $claimsBase, $rsa, OPENSSL_ALGO_SHA256)), ['status' => 200, 'json' => $logtoJwks]], $sNow);
check(($svc->complete($pending, 'st1', 'code')['sub'] ?? null) === 'user-1', 'signin: RS256 Logto ID token accepted end to end');
// A company claim in the token is never used: the company comes from Central, not a token claim.
[$svc] = signInFor([$discResp, $tokenOk(signJws($header, array_merge($claimsBase, ['titan_organisation_id' => '0f8fad5b-d9cb-469f-a165-70867728950e', 'organizations' => ['org_x']]), $sk)), $jwksOk], $sNow);
check(!array_key_exists('organisationId', $svc->complete($pending, 'st1', 'code')), 'signin: company claims in the token are ignored');

[$svc, $http] = signInFor([], $sNow);
check(reasonOf(fn () => $svc->complete($pending, 'other-state', 'code')) === 'state_mismatch' && count($http->calls) === 0, 'signin: state mismatch refused before any request');
[$svc] = signInFor([], $sNow);
check(reasonOf(fn () => $svc->complete($pending, null, 'code')) === 'state_mismatch', 'signin: missing returned state refused');
check(reasonOf(fn () => $svc->complete([], 'st1', 'code')) === 'no_pending_signin', 'signin: no pending sign-in refused');
check(reasonOf(fn () => $svc->complete($pending, 'st1', null)) === 'code_missing', 'signin: missing code refused');
check(reasonOf(fn () => $svc->complete($pending, 'st1', ['array'])) === 'code_missing', 'signin: array code refused');

[$svc] = signInFor([$discResp, ['status' => 400, 'json' => ['error' => 'invalid_grant', 'code' => 'secret-code']]], $sNow);
check(reasonOf(fn () => $svc->complete($pending, 'st1', 'bad-code')) === 'token_exchange_failed', 'signin: failed token exchange refused');

[$svc] = signInFor([$discResp, $tokenOk(signJws($header, array_merge($claimsBase, ['nonce' => 'other']), $sk)), $jwksOk], $sNow);
check(reasonOf(fn () => $svc->complete($pending, 'st1', 'code')) === 'nonce_mismatch', 'signin: nonce mismatch refused');

[$svc] = signInFor([$discResp, $tokenOk(signJws($header, array_merge($claimsBase, ['exp' => $sNow - 100]), $sk)), $jwksOk], $sNow);
check(reasonOf(fn () => $svc->complete($pending, 'st1', 'code')) === 'expired', 'signin: expired ID token refused');

[$svc] = signInFor([$discResp, $tokenOk(signJws($header, array_merge($claimsBase, ['iss' => 'https://evil.example/oidc']), $sk)), $jwksOk], $sNow);
check(reasonOf(fn () => $svc->complete($pending, 'st1', 'code')) === 'wrong_issuer', 'signin: wrong issuer refused');

[$svc] = signInFor([$discResp, $tokenOk(signJws($header, array_merge($claimsBase, ['aud' => ['other', 'scheduled-client']]), $sk)), $jwksOk], $sNow);
check(reasonOf(fn () => $svc->complete($pending, 'st1', 'code')) === 'wrong_audience', 'signin: multi-audience token without azp refused');

[$svc] = signInFor([$discResp, $tokenOk(signJws($header, array_merge($claimsBase, ['aud' => 'sorted-client']), $sk)), $jwksOk], $sNow);
check(reasonOf(fn () => $svc->complete($pending, 'st1', 'code')) === 'wrong_audience', 'signin: token for another client refused');

[$svc] = signInFor([$discResp, $tokenOk($goodIdToken), ['status' => 503, 'json' => null]], $sNow);
check(reasonOf(fn () => $svc->complete($pending, 'st1', 'code')) === 'jwks_failed', 'signin: unreadable JWKS refused');

// The access token must be a JWT for Scheduled's resource and this subject, or Central's access check cannot use it.
[$svc] = signInFor([$discResp, ['status' => 200, 'json' => ['id_token' => $goodIdToken]], $jwksOk], $sNow);
check(reasonOf(fn () => $svc->complete($pending, 'st1', 'code')) === 'access_token_missing', 'signin: missing access token refused');
foreach ([
    'opaque' => 'opaque-access-token',
    'another app' => jwt(['aud' => 'urn:titan-central:app:sorted', 'sub' => 'user-1', 'exp' => $sNow + 3600]),
    'another subject' => jwt(['aud' => 'urn:titan-central:app:scheduled', 'sub' => 'user-2', 'exp' => $sNow + 3600]),
    'expired' => jwt(['aud' => 'urn:titan-central:app:scheduled', 'sub' => 'user-1', 'exp' => $sNow - 1]),
] as $label => $badAccess) {
    [$svc] = signInFor([$discResp, $tokenOk($goodIdToken, $badAccess), $jwksOk], $sNow);
    check(reasonOf(fn () => $svc->complete($pending, 'st1', 'code')) === 'access_token_invalid', "signin: {$label} access token refused");
}

// Link resolution: no existing link means no local user.
check((new NoExistingLinkResolver())->localUserId('https://central.example/oidc', 'user-1', '0f8fad5b-d9cb-469f-a165-70867728950e') === null, 'link: no existing link maps to no local user');

// Wiring: routes, controller and gating (source contract, no Laravel boot needed).
$webRoutes = (string) file_get_contents(dirname(__DIR__).'/core/routes/web.php');
$controller = (string) file_get_contents(dirname(__DIR__).'/core/app/Http/Controllers/Central/CentralSignInController.php');
check(str_contains($webRoutes, "'prefix' => 'auth/titan/scheduled'") && str_contains($webRoutes, "Route::get('/start', 'Central\\CentralSignInController@login')")
    && str_contains($webRoutes, "Route::get('/callback', 'Central\\CentralSignInController@callback')")
    && str_contains($webRoutes, "Route::post('/logout', 'Central\\CentralSignInController@logout')"), 'wiring: central routes mounted at the paths Central registers');
check(!str_contains($webRoutes, "'prefix' => 'auth/titan', "), 'wiring: old unregistered /auth/titan/callback path removed');
check(str_contains($webRoutes, "Route::get('/login/google', 'User\\LoginController@redirectToGoogle'") && str_contains($webRoutes, "Route::get('/login/facebook/callback', 'User\\LoginController@handleFacebookCallback'"), 'wiring: local, Google and Facebook login routes unchanged');
check(str_contains($controller, 'signInEnabled()') && str_contains($controller, 'abort(404)'), 'wiring: every Central action gated by flag');
check(!str_contains($controller, 'User::create') && !str_contains($controller, 'create(') && !str_contains($controller, "guard('admin')") && !str_contains($controller, 'Admin\\'), 'wiring: no user creation and no admin guard');
// R3 minors: begin() failure is caught, and logout ends the local session whatever the flag says.
$methodBody = static function (string $source, string $name): string {
    $start = strpos($source, "public function {$name}(");
    if ($start === false) {
        return '';
    }
    $next = preg_match('/\n    (?:public|private|protected) function /', $source, $m, PREG_OFFSET_CAPTURE, $start + 1)
        ? $m[0][1]
        : false;

    return substr($source, $start, $next === false ? null : $next - $start);
};
$loginBody = $methodBody($controller, 'login');
$logoutBody = $methodBody($controller, 'logout');
check(preg_match('/try\s*\{\s*\$authorization = \$signIn->begin\(\);\s*\}\s*catch \(CentralException \$e\)\s*\{\s*(?:\/\/[^\n]*\s*)*return \\$this->failed\(\$request\);\s*\}/', $loginBody) === 1, 'wiring: begin() failure caught and sent to the safe redirect');
check(str_contains($loginBody, "redirect()->away(\$authorization->url)") && substr_count($loginBody, '->begin()') === 1, 'wiring: login still redirects to Central only after begin() succeeds');
check($logoutBody !== '' && !str_contains($logoutBody, 'signIn(') && !str_contains($logoutBody, 'abort(') && !str_contains($logoutBody, 'CentralConfig'), 'wiring: logout does not read the Central flag');
check(str_contains($logoutBody, "Auth::guard('web')->logout()") && str_contains($logoutBody, 'invalidate()') && str_contains($logoutBody, "redirect()->route('user.login')"), 'wiring: logout clears the local web session and redirects to login');
check(strpos($logoutBody, 'invalidate()') < strpos($logoutBody, 'logtoSignOutUrl()'), 'wiring: local session ends before the Logto sign-out step');
$signOutStart = (int) strpos($controller, 'private function logtoSignOutUrl(');
$signOutBody = substr($controller, $signOutStart, (int) strpos($controller, 'private function stringInput(') - $signOutStart);
check(str_contains($signOutBody, 'catch (\\Throwable') && str_contains($signOutBody, 'oidcPostLogoutRedirectUri()') && str_contains($signOutBody, "'client_id'"), 'wiring: Logto sign-out uses the registered post-logout address and never throws');
$callbackBody = $methodBody($controller, 'callback');
check(str_contains($callbackBody, 'SessionStart::CHOOSE_COMPANY') && str_contains($callbackBody, '$this->toCompanyList($config, (string) $start->redirectUrl)'), "wiring: several companies are sent to Central's list");
check(strpos($callbackBody, '->start($verified, $choice)') < strpos($callbackBody, "Auth::guard('web')->login(\$user)") && str_contains($callbackBody, 'SessionStart::SIGNED_IN'), 'wiring: login happens only after Central allowed session:open');
check(!str_contains($callbackBody, "query('organisation") && !str_contains($callbackBody, "input('organisation"), 'wiring: no company taken from the request');
// --- Access check client (Central GET /v1/access/check) ---------------------
$orgA = '0f8fad5b-d9cb-469f-a165-70867728950e';
$orgB = '7c9e6679-7425-40de-944b-e07fc1f90ae7';
$accessClient = fn (array $responses) => [new AccessCheckClient($h = new FakeHttp($responses), 'https://titanzero.pro/v1/access/check', 'https://titanzero.pro'), $h];
[$ac, $acHttp] = $accessClient([['status' => 200, 'json' => ['allowed' => true, 'role' => 'owner', 'reason' => 'allowed']]]);
$decision = $ac->check('user.access.token', strtoupper($orgA), 'session:open');
check($decision->isAllowed() && $decision->role === 'owner', 'access: 200 allowed opens with the role');
parse_str((string) parse_url($acHttp->calls[0][1], PHP_URL_QUERY), $acQuery);
check(str_starts_with($acHttp->calls[0][1], 'https://titanzero.pro/v1/access/check?') && $acQuery === ['organisation_id' => $orgA, 'application' => 'scheduled', 'action' => 'session:open'], 'access: asks Central for scheduled, the company and the action');
check($acHttp->calls[0][2] === ['Authorization: Bearer user.access.token'], "access: the person's token goes only in the Authorization header");
[$ac] = $accessClient([['status' => 403, 'json' => ['allowed' => false, 'role' => null, 'reason' => 'no_entitlement']]]);
$decision = $ac->check('t.t.t', $orgA, 'bookings:read');
check($decision->outcome === AccessDecision::DENIED && $decision->reason === 'no_entitlement', 'access: 403 is denied');
[$ac] = $accessClient([['status' => 401, 'json' => ['error' => 'unauthenticated']]]);
check($ac->check('t.t.t', $orgA, 'session:open')->outcome === AccessDecision::REAUTHENTICATE, 'access: 401 means sign in again');
foreach ([429, 503, 400, 500] as $status) {
    [$ac] = $accessClient([['status' => $status, 'json' => ['error' => 'x']]]);
    check($ac->check('t.t.t', $orgA, 'session:open')->outcome === AccessDecision::UNAVAILABLE, "access: {$status} fails closed");
}
[$ac] = $accessClient([['status' => 200, 'json' => ['allowed' => false, 'role' => 'owner']]]);
check(!$ac->check('t.t.t', $orgA, 'session:open')->isAllowed(), 'access: 200 without allowed true is not an allow');
[$ac] = $accessClient([['status' => 200, 'json' => ['allowed' => true, 'role' => '<script>']]]);
check(!$ac->check('t.t.t', $orgA, 'session:open')->isAllowed(), 'access: malformed role is not an allow');
[$ac, $acHttp] = $accessClient([]);
check($ac->check('t.t.t', 'not-a-uuid', 'session:open')->outcome === AccessDecision::UNAVAILABLE && $ac->check('t.t.t', $orgA, 'admin:all')->outcome === AccessDecision::UNAVAILABLE && count($acHttp->calls) === 0, 'access: bad company or unknown action never leaves the process');
check($ac->check('', $orgA, 'session:open')->outcome === AccessDecision::REAUTHENTICATE, 'access: missing token means sign in again');
$throwing = new class () implements \App\Central\Http\HttpTransport {
    public function postForm(string $url, array $fields, array $headers = []): array { throw new CentralException('transport_failed', 'down'); }
    public function getJson(string $url, array $headers = []): array { throw new CentralException('transport_failed', 'down'); }
};
check((new AccessCheckClient($throwing, 'https://titanzero.pro/v1/access/check', 'https://titanzero.pro'))->check('t.t.t', $orgA, 'session:open')->outcome === AccessDecision::UNAVAILABLE, 'access: unreachable Central fails closed');
check(reasonOf(fn () => new AccessCheckClient(new FakeHttp(), 'https://evil.example/v1/access/check', 'https://titanzero.pro')) === 'origin_mismatch', 'access: token never sent off Central\'s origin');

// --- Company choice and entitlements at sign-in (CentralSessionStarter) ------
final class FakeLinks implements CentralUserLinkResolver
{
    /** @param array<string,int> $links organisation => local user id */
    public function __construct(private array $links)
    {
    }

    public function localUserId(string $issuer, string $subject, string $organisationId): ?int
    {
        return $this->links[$organisationId] ?? null;
    }

    public function organisationIds(string $issuer, string $subject): array
    {
        return array_keys($this->links);
    }
}
final class MemoryRevocations implements SessionRevocationStore
{
    /** @var array<string,int> */
    public array $rows = [];

    public function currentGeneration(string $organisationId, string $subject): int
    {
        return $this->rows[strtolower($organisationId).'|'.$subject] ?? 0;
    }

    public function record(string $organisationId, string $subject, int $generation): void
    {
        $key = strtolower($organisationId).'|'.$subject;
        $this->rows[$key] = max($this->rows[$key] ?? 0, $generation);
    }
}
$verifiedUser = ['iss' => 'https://auth.titanzero.io/oidc', 'sub' => 'user-1', 'accessToken' => 'user.access.token', 'accessTokenExpiresAt' => 10_000];
$starterFor = function (array $links, array $responses, ?MemoryRevocations $rev = null) use (&$starterHttp): CentralSessionStarter {
    $starterHttp = new FakeHttp($responses);

    return new CentralSessionStarter(new FakeLinks($links), new AccessCheckClient($starterHttp, 'https://titanzero.pro/v1/access/check', 'https://titanzero.pro'), $rev ?? new MemoryRevocations(), 'https://titanzero.pro/auth/central/start', fn () => 9_000);
};
$allow = ['status' => 200, 'json' => ['allowed' => true, 'role' => 'manager', 'reason' => 'allowed']];
$deny = ['status' => 403, 'json' => ['allowed' => false, 'role' => null, 'reason' => 'no_entitlement']];

$rev = new MemoryRevocations();
$rev->record($orgA, 'user-1', 3);
$start = $starterFor([$orgA => 42], [$allow, $allow], $rev)->start($verifiedUser);
check($start->kind === SessionStart::SIGNED_IN && $start->localUserId === 42, 'starter: one linked company signs in after Central allows session:open');
check($start->session['organisation_id'] === $orgA && $start->session['role'] === 'manager' && $start->session['grants'] === ['session:open' => true, 'bookings:read' => true], 'starter: company, role and grants kept with the session');
check($start->session['generation'] === 3 && $start->session['recheck_at'] === 10_000, 'starter: current revoked generation and recheck time kept');
check(!array_key_exists('accessToken', $start->session) && !in_array('user.access.token', $start->session, true), 'starter: the access token is not kept in the session');
parse_str((string) parse_url($starterHttp->calls[1][1], PHP_URL_QUERY), $q2);
check(count($starterHttp->calls) === 2 && ($q2['action'] ?? '') === 'bookings:read', 'starter: bookings:read asked at sign-in');

$start = $starterFor([$orgA => 42], [$allow, $deny])->start($verifiedUser);
check($start->kind === SessionStart::SIGNED_IN && $start->session['grants']['bookings:read'] === false, 'starter: bookings:read denied keeps booking pages closed');
$start = $starterFor([$orgA => 42], [$allow, ['status' => 503, 'json' => null]])->start($verifiedUser);
check($start->kind === SessionStart::SIGNED_IN && $start->session['grants']['bookings:read'] === false, 'starter: bookings:read unanswered keeps booking pages closed');
$start = $starterFor([$orgA => 42], [$allow, $allow])->start(array_merge($verifiedUser, ['accessTokenExpiresAt' => 99_999]));
check($start->session['recheck_at'] === 9_000 + CentralSessionStarter::MAX_RECHECK_SECONDS, 'starter: entitlements asked again within an hour at most');

$start = $starterFor([$orgA => 42, $orgB => 43], [])->start($verifiedUser);
check($start->kind === SessionStart::CHOOSE_COMPANY && $start->redirectUrl === 'https://titanzero.pro/auth/central/start' && count($starterHttp->calls) === 0, "starter: several companies go to Central's list, no company is picked");
$start = $starterFor([], [])->start($verifiedUser);
check($start->kind === SessionStart::DENIED && $start->reason === 'no_linked_account' && count($starterHttp->calls) === 0, 'starter: no linked account is refused before Central is asked');
$start = $starterFor([$orgA => 42], [$deny])->start($verifiedUser);
check($start->kind === SessionStart::DENIED && $start->localUserId === null && count($starterHttp->calls) === 1, 'starter: Central denying session:open refuses sign-in');
$start = $starterFor([$orgA => 42], [['status' => 401, 'json' => null]])->start($verifiedUser);
check($start->kind === SessionStart::REAUTHENTICATE, 'starter: 401 from Central means sign in again');
$start = $starterFor([$orgA => 42], [['status' => 400, 'json' => ['error' => 'invalid_parameters']]])->start($verifiedUser);
check($start->kind === SessionStart::UNAVAILABLE, 'starter: Central not yet accepting scheduled (400) fails closed');

// --- Company hand-back from Central's company list --------------------------
// Contract: Central docs/CONNECT_YOUR_APPS.md "Coming back from Central's company list"; reference signer
// signCompanyChoice in Central apps/control-api/src/company-handback.mjs. Test key only, never a real one.
$hbSecret = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';
$hbState = 'stateNonce_0123456789abcdef';
$hbNow = 1_800_000_100;
$hbFor = fn (?int $now = null) => new CompanyHandback($hbSecret, 'https://titanzero.pro', 'scheduled', 'https://app.scheduledat.work/auth/titan/scheduled/start', fn () => $now ?? $hbNow);
$hb = $hbFor();
// Produced by Central's own signCompanyChoice (Node), so Scheduled's verifier is checked against the reference.
$referenceToken = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJpc3MiOiJodHRwczovL3RpdGFuemVyby5wcm8iLCJhdWQiOiJzY2hlZHVsZWQiLCJzdWIiOiJ1c2VyLTEiLCJvcmdhbmlzYXRpb25faWQiOiI3YzllNjY3OS03NDI1LTQwZGUtOTQ0Yi1lMDdmYzFmOTBhZTciLCJwdXJwb3NlIjoiY29tcGFueV9jaG9pY2UiLCJpYXQiOjE4MDAwMDAwMDAsImV4cCI6MTgwMDAwMDMwMCwianRpIjoiZml4ZWQtanRpLTEiLCJzdGF0ZSI6InN0YXRlTm9uY2VfMDEyMzQ1Njc4OWFiY2RlZiJ9.sC7Mz_5tu6jCnALKoyvBO6AM40mYlPNvqSiSmp5yc5s';
$b64url = static fn (string $v): string => rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
/** Same layout as Central's signCompanyChoice; overrides change one claim, header or the key. */
$hbSign = function (array $over = [], array $header = ['alg' => 'HS256', 'typ' => 'JWT'], ?string $secret = null) use ($hbSecret, $hbState, $orgB, $b64url): string {
    $claims = array_merge(['iss' => 'https://titanzero.pro', 'aud' => 'scheduled', 'sub' => 'user-1', 'organisation_id' => $orgB,
        'purpose' => 'company_choice', 'iat' => 1_800_000_000, 'exp' => 1_800_000_300, 'jti' => 'jti-1', 'state' => $hbState], $over);
    $claims = array_filter($claims, static fn ($v) => $v !== null);
    $input = $b64url(json_encode($header)).'.'.$b64url(json_encode($claims));

    return $input.'.'.$b64url(hash_hmac('sha256', $input, (string) hex2bin($secret ?? $hbSecret), true));
};

$choice = $hb->verify($referenceToken, $hbState);
check($choice instanceof CompanyChoice && $choice->subject === 'user-1' && $choice->organisationId === $orgB, "handback: Central's reference token verifies");
check($hb->verify($hbSign(), $hbState)?->organisationId === $orgB, 'handback: a token signed the same way in PHP verifies');
check($hb->verify($hbSign(['organisation_id' => strtoupper($orgB)]), $hbState)?->organisationId === $orgB, 'handback: the company id is compared in lower case');

$refused = [
    'bad signature' => [substr($referenceToken, 0, -2).(str_ends_with($referenceToken, 'AA') ? 'BB' : 'AA'), $hbState],
    'other key' => [$hbSign([], ['alg' => 'HS256', 'typ' => 'JWT'], str_repeat('ab', 32)), $hbState],
    'wrong aud' => [$hbSign(['aud' => 'sorted']), $hbState],
    'aud as a list' => [$hbSign(['aud' => ['scheduled']]), $hbState],
    'wrong iss' => [$hbSign(['iss' => 'https://evil.example']), $hbState],
    'wrong purpose' => [$hbSign(['purpose' => 'sign_in']), $hbState],
    'expired' => [$hbSign(['iat' => $hbNow - 400, 'exp' => $hbNow - CompanyHandback::CLOCK_SKEW_SECONDS - 1]), $hbState],
    'issued in the future' => [$hbSign(['iat' => $hbNow + 120, 'exp' => $hbNow + 420]), $hbState],
    'no exp' => [$hbSign(['exp' => null]), $hbState],
    'wrong state' => [$hbSign(), 'anotherNonce_0123456789abcdef'],
    'no state in the token' => [$hbSign(['state' => null]), $hbState],
    'missing cookie' => [$hbSign(), null],
    'cookie not a string' => [$hbSign(), ['x']],
    'alg none' => [$hbSign([], ['alg' => 'none', 'typ' => 'JWT']), $hbState],
    'alg HS512 header' => [$hbSign([], ['alg' => 'HS512', 'typ' => 'JWT']), $hbState],
    'bad company id' => [$hbSign(['organisation_id' => 'not-a-uuid']), $hbState],
    'empty subject' => [$hbSign(['sub' => '']), $hbState],
    'not a token' => ['abc', $hbState],
    'token not a string' => [['a.b.c'], $hbState],
    'oversized token' => [str_repeat('a', 4097).'.b.c', $hbState],
];
foreach ($refused as $label => [$token, $state]) {
    check($hb->verify($token, $state) === null, "handback: {$label} is refused");
}
check($hbFor($hbNow + 300 + CompanyHandback::CLOCK_SKEW_SECONDS - 1)->verify($hbSign(['iat' => $hbNow, 'exp' => $hbNow + 300]), $hbState) !== null, 'handback: a few seconds of clock skew on exp is tolerated');

// Sending: Central's list with Scheduled's exact start address as return_to and the state nonce.
$listUrl = $hb->companyListUrl('https://titanzero.pro/auth/central/start', $hbState);
parse_str((string) parse_url($listUrl, PHP_URL_QUERY), $listQuery);
check(str_starts_with($listUrl, 'https://titanzero.pro/auth/central/start?') && $listQuery === ['return_to' => 'https://app.scheduledat.work/auth/titan/scheduled/start', 'state' => $hbState], "handback: company list asked to hand back to Scheduled's start with the state");
$fresh = CompanyHandback::newState();
check(preg_match('/\A[A-Za-z0-9_-]{16,128}\z/', $fresh) === 1 && $fresh !== CompanyHandback::newState(), "handback: state nonces are random and fit Central's state rule");
check(reasonOf(fn () => $hb->companyListUrl('https://titanzero.pro/auth/central/start', 'short')) === 'invalid_state', 'handback: a malformed state is never sent');

// Settings: off unless the key is set; the key is 64 hex characters; aud and return_to come from Scheduled's own settings.
check(CompanyHandback::fromConfig($cfgOk) === null, 'handback: off while TITAN_CENTRAL_HANDBACK_SECRET is unset');
check(CompanyHandback::fromConfig($cfgWith(['TITAN_CENTRAL_HANDBACK_SECRET' => ''])) === null, 'handback: off while TITAN_CENTRAL_HANDBACK_SECRET is empty');
check(reasonOf(fn () => CompanyHandback::fromConfig($cfgWith(['TITAN_CENTRAL_HANDBACK_SECRET' => 'abc']))) === 'config_invalid', 'handback: a key that is not 64 hex characters is refused');
check(reasonOf(fn () => $cfgWith(['TITAN_PRODUCT_ID' => 'sorted'])->productId()) === 'config_invalid' && $cfgWith(['TITAN_PRODUCT_ID' => 'scheduled'])->productId() === 'scheduled', 'handback: TITAN_PRODUCT_ID must be scheduled when present');
$hbFromConfig = CompanyHandback::fromConfig($cfgWith(['TITAN_CENTRAL_HANDBACK_SECRET' => strtoupper($hbSecret)]));
check($hbFromConfig !== null && $cfgOk->companyHandbackReturnUrl() === 'https://app.scheduledat.work/auth/titan/scheduled/start'
    && $hbFromConfig->verify($hbSign(['iat' => time(), 'exp' => time() + 300]), $hbState)?->organisationId === $orgB, 'handback: settings build the verifier for Central origin, product scheduled and the start address');

// Session copy: only what toSession() wrote is read back.
check(CompanyChoice::fromSession($choice->toSession())?->organisationId === $orgB, 'handback: the choice survives the session for this sign-in');
foreach (['missing' => null, 'string' => 'x', 'bad id' => ['subject' => 'user-1', 'organisation_id' => 'x'], 'no subject' => ['subject' => '', 'organisation_id' => $orgB]] as $label => $stored) {
    check(CompanyChoice::fromSession($stored) === null, "handback: a stored choice that is {$label} is ignored");
}

// Use at the callback: same person, linked company, and Central's access check still decides.
$start = $starterFor([$orgA => 42, $orgB => 43], [$allow, $allow])->start($verifiedUser, $choice);
parse_str((string) parse_url($starterHttp->calls[0][1] ?? '', PHP_URL_QUERY), $hbQ);
check($start->kind === SessionStart::SIGNED_IN && $start->localUserId === 43 && $start->session['organisation_id'] === $orgB
    && ($hbQ['organisation_id'] ?? '') === $orgB && ($hbQ['action'] ?? '') === 'session:open', 'handback: a valid choice signs in to the chosen linked company after the access check');
$start = $starterFor([$orgA => 42, $orgB => 43], [$deny])->start($verifiedUser, $choice);
check($start->kind === SessionStart::DENIED && count($starterHttp->calls) === 1, 'handback: the access check still refuses a chosen company');
$start = $starterFor([$orgA => 42, $orgB => 43], [])->start(array_merge($verifiedUser, ['sub' => 'user-2']), $choice);
check($start->kind === SessionStart::CHOOSE_COMPANY && count($starterHttp->calls) === 0, "handback: another person's choice is ignored and Central's list is shown again");
$start = $starterFor([$orgA => 42, '9b2f3c1e-1d2a-4c5b-8e7f-0a1b2c3d4e5f' => 44], [])->start($verifiedUser, $choice);
check($start->kind === SessionStart::CHOOSE_COMPANY && count($starterHttp->calls) === 0, "handback: a company that is not linked is ignored and Central's list is shown again");
$start = $starterFor([$orgA => 42], [$allow, $allow])->start($verifiedUser, $choice);
check($start->kind === SessionStart::SIGNED_IN && $start->session['organisation_id'] === $orgA, 'handback: with one linked company an unlinked choice changes nothing');
// Every refused token falls back to today's behaviour: no choice, so several companies go to Central's list.
$fallbacks = 0;
foreach ($refused as [$token, $state]) {
    $start = $starterFor([$orgA => 42, $orgB => 43], [])->start($verifiedUser, $hb->verify($token, $state));
    $fallbacks += ($start->kind === SessionStart::CHOOSE_COMPANY && $start->redirectUrl === 'https://titanzero.pro/auth/central/start' && count($starterHttp->calls) === 0) ? 1 : 0;
}
check($fallbacks === count($refused), "handback: every refused token falls back to Central's list, as without the hand-back");

// Wiring (source contract, no Laravel boot needed).
$privateBody = static fn (string $name): string => $methodBody(str_replace("private function {$name}(", "public function {$name}(", $controller), $name);
$toListBody = $privateBody('toCompanyList');
$handedBackBody = $privateBody('handedBackCompany');
$failedBody = $privateBody('failed');
check($toListBody !== '' && $handedBackBody !== '' && $failedBody !== '', 'handback wiring: controller helpers found');
check(str_contains($loginBody, 'session()->forget(CompanyHandback::SESSION_KEY)') && strpos($loginBody, 'forget(CompanyHandback::SESSION_KEY)') < strpos($loginBody, 'handedBackCompany('), 'handback wiring: start drops any older choice first');
check(str_contains($loginBody, 'if ($choice !== null)') && strpos($loginBody, 'put(CompanyHandback::SESSION_KEY') > strpos($loginBody, '->begin()'), 'handback wiring: only a verified choice is kept, after Logto sign-in begins');
check(str_contains($loginBody, 'Cookie::forget(CompanyHandback::COOKIE)'), 'handback wiring: the state cookie is single use');
check(str_contains($handedBackBody, 'query(CompanyHandback::PARAM)') && str_contains($handedBackBody, '->verify($token, $request->cookie(CompanyHandback::COOKIE))') && str_contains($handedBackBody, 'catch (CentralException'), 'handback wiring: the token is checked against the cookie and a bad setting means no choice');
check(strpos($callbackBody, 'pull(CompanyHandback::SESSION_KEY)') < strpos($callbackBody, "filled('error')"), 'handback wiring: the callback clears the choice before anything else');
check(str_contains($toListBody, "CompanyHandback::COOKIE, \$state, CompanyHandback::COOKIE_MINUTES, '/', null, true, true, false, 'lax'") && CompanyHandback::COOKIE_MINUTES === 10, 'handback wiring: state cookie is HttpOnly, Secure, SameSite=Lax, 10 minutes');
check(str_contains($toListBody, 'if ($handback === null)') && str_contains($toListBody, 'return redirect()->away($companyListUrl)'), 'handback wiring: off, the plain company list is used as before');
check(str_contains($failedBody, 'CompanyHandback::SESSION_KEY'), 'handback wiring: a failed sign-in drops the choice');

// --- Session revocation (Central session_revoked v1) and per-request check ---
$revPdo = new PDO('sqlite::memory:');
$revPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$revPdo->exec('CREATE TABLE central_session_revocations (id INTEGER PRIMARY KEY AUTOINCREMENT, central_organisation_id CHAR(36) NOT NULL, subject_sha256 CHAR(64) NOT NULL, generation INTEGER NOT NULL, created_at TEXT, updated_at TEXT, UNIQUE (central_organisation_id, subject_sha256))');
$revPdo->exec('CREATE TABLE central_processed_events (id INTEGER PRIMARY KEY AUTOINCREMENT, consumer VARCHAR(64) NOT NULL, idempotency_key VARCHAR(200) NOT NULL, event_id VARCHAR(36) NOT NULL, created_at TEXT NOT NULL, UNIQUE (consumer, idempotency_key))');
$revStore = new PdoSessionRevocationStore($revPdo);
check($revStore->currentGeneration($orgA, 'user-1') === 0, 'revocation store: nothing revoked reads 0');
$revStore->record(strtoupper($orgA), 'user-1', 2);
$revStore->record($orgA, 'user-1', 1);
check($revStore->currentGeneration($orgA, 'user-1') === 2, 'revocation store: generation only goes up');
$revStore->record($orgA, 'user-1', 5);
check($revStore->currentGeneration($orgA, 'user-1') === 5 && $revStore->currentGeneration($orgB, 'user-1') === 0, 'revocation store: per company');
check($revPdo->query("SELECT COUNT(*) FROM central_session_revocations WHERE subject_sha256 = '".hash('sha256', 'user-1')."'")->fetchColumn() == 1
    && (int) $revPdo->query("SELECT COUNT(*) FROM central_session_revocations WHERE subject_sha256 = 'user-1'")->fetchColumn() === 0, 'revocation store: subject stored as a digest only');

$revSecret = str_repeat('r', 40);
$revEnvelope = fn (array $payload, string $org, string $key = 'k-rev-1', string $source = 'central') => signedBody([
    'eventId' => '3b241101-e2bb-4255-8caf-4136c566a962', 'organisationId' => $org, 'sourceProduct' => $source,
    'eventType' => 'session_revoked', 'schemaVersion' => 1, 'idempotencyKey' => $key, 'correlationId' => 'session_revoked',
    'occurredAt' => gmdate('Y-m-d\TH:i:s\Z', 1_800_000_000), 'payload' => $payload,
], $revSecret);
$revConsumer = new EventConsumer(new SignedEventVerifier($revSecret), new \App\Central\Events\DatabaseProcessedEventStore($revPdo), 'scheduled',
    [SessionRevokedHandler::EVENT => new SessionRevokedHandler($revStore)], $orgA);
check($revConsumer->handle($revEnvelope(['applicationId' => 'scheduled', 'logtoSubject' => 'user-1', 'generation' => 7], $orgA), 1_800_000_010) === 'processed' && $revStore->currentGeneration($orgA, 'user-1') === 7, 'session_revoked: raises the generation for this company');
check($revConsumer->handle($revEnvelope(['applicationId' => 'scheduled', 'logtoSubject' => 'user-1', 'generation' => 7], $orgA), 1_800_000_010) === 'duplicate', 'session_revoked: a repeated delivery runs once');
check($revConsumer->handle($revEnvelope(['applicationId' => 'desk', 'logtoSubject' => 'user-2', 'generation' => 9], $orgA, 'k-rev-2'), 1_800_000_010) === 'processed' && $revStore->currentGeneration($orgA, 'user-2') === 0, 'session_revoked: another application ends nothing here');
check(reasonOf(fn () => $revConsumer->handle($revEnvelope(['applicationId' => 'scheduled', 'logtoSubject' => 'user-3', 'generation' => 2], $orgB, 'k-rev-3'), 1_800_000_010)) === 'tenant_mismatch' && $revStore->currentGeneration($orgB, 'user-3') === 0, 'session_revoked: another company is refused');
foreach ([['generation' => 0], ['generation' => '3'], ['logtoSubject' => 'bad subject'], ['logtoSubject' => null]] as $i => $bad) {
    $payload = array_merge(['applicationId' => 'scheduled', 'logtoSubject' => 'user-4', 'generation' => 3], $bad);
    check(reasonOf(fn () => $revConsumer->handle($revEnvelope($payload, $orgA, 'k-bad-'.$i), 1_800_000_010)) === 'invalid_envelope'
        && (int) $revPdo->query("SELECT COUNT(*) FROM central_processed_events WHERE idempotency_key = 'k-bad-{$i}'")->fetchColumn() === 0, 'session_revoked: invalid payload refused and its claim rolled back');
}
check(reasonOf(fn () => $revConsumer->handle($revEnvelope(['applicationId' => 'scheduled', 'logtoSubject' => 'user-1', 'generation' => 9], $orgA, 'k-src', 'sorted'), 1_800_000_010)) === 'invalid_envelope', 'session_revoked: only Central may revoke');

$sessionData = ['issuer' => 'https://auth.titanzero.io/oidc', 'subject' => 'user-1', 'organisation_id' => $orgA, 'role' => 'manager', 'grants' => ['session:open' => true, 'bookings:read' => false], 'generation' => 7, 'recheck_at' => 5_000];
check(CentralSessionCheck::evaluate($sessionData, $revStore, 4_000) === CentralSessionCheck::OK, 'session check: current session passes');
check(CentralSessionCheck::evaluate($sessionData, $revStore, 4_000, 'bookings:read') === CentralSessionCheck::FORBIDDEN, 'session check: booking pages need bookings:read');
check(CentralSessionCheck::evaluate(array_merge($sessionData, ['grants' => ['session:open' => true, 'bookings:read' => true]]), $revStore, 4_000, 'bookings:read') === CentralSessionCheck::OK, 'session check: bookings:read granted opens booking pages');
check(CentralSessionCheck::evaluate($sessionData, $revStore, 5_000) === CentralSessionCheck::EXPIRED, 'session check: entitlements asked again at recheck time');
$revStore->record($orgA, 'user-1', 8);
check(CentralSessionCheck::evaluate($sessionData, $revStore, 4_000) === CentralSessionCheck::REVOKED, 'session check: a later revocation ends the session');
check(CentralSessionCheck::evaluate(array_merge($sessionData, ['generation' => 8]), $revStore, 4_000) === CentralSessionCheck::OK, 'session check: a session opened after the revocation continues');
check(CentralSessionCheck::evaluate(['subject' => 'user-1'], $revStore, 4_000) === CentralSessionCheck::INVALID && CentralSessionCheck::evaluate('x', $revStore, 4_000) === CentralSessionCheck::INVALID, 'session check: malformed Central data ends the session');

// Wiring for entitlements and revocation (source contract, no Laravel boot needed).
$kernel = (string) file_get_contents(dirname(__DIR__).'/core/app/Http/Kernel.php');
$eventController = (string) file_get_contents(dirname(__DIR__).'/core/app/Http/Controllers/Central/CentralEventController.php');
check(str_contains($kernel, "'central.session' => \\App\\Http\\Middleware\\CentralSession::class"), 'wiring: central.session middleware registered');
check(str_contains($webRoutes, "['auth', 'userstatus', 'setlang', 'central.session']"), 'wiring: user area checks Central sessions on every request');
preg_match_all("/Route::(?:get|post)\\('\\/booking\\/(?:manage|catalogue)[^\\n]*/", $webRoutes, $bookingRoutes);
check(count($bookingRoutes[0]) === 9 && count(array_filter($bookingRoutes[0], fn ($l) => str_contains($l, "middleware('central.session:bookings:read')"))) === 9, 'wiring: every booking management route needs bookings:read');
check(str_contains($eventController, 'SessionRevokedHandler::EVENT => new SessionRevokedHandler(new PdoSessionRevocationStore($pdo))') && str_contains($eventController, 'new DatabaseProcessedEventStore($pdo)'), 'wiring: session_revoked handled on the claim connection');

// --- Inbound event route: tenant, replay, freshness, flag, store -------------
use App\Central\Events\DatabaseProcessedEventStore;
use App\Central\Events\EventIngress;

$orgId = '6f1d2c3b-4a59-4e6f-8a7b-9c0d1e2f3a4b';
$otherOrg = '1a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d';
check(envFrom(['CENTRAL_EVENTS_ORGANISATION_ID' => strtoupper($orgId)])->eventsOrganisationId() === $orgId, 'config: organisation id normalised to lowercase');
check(reasonOf(fn () => envFrom(['CENTRAL_EVENTS_ORGANISATION_ID' => 'not-a-uuid'])->eventsOrganisationId()) === 'config_invalid', 'config: organisation id must be a UUID');
check(reasonOf(fn () => envFrom([])->eventsOrganisationId()) === 'config_missing', 'config: organisation id required');
check(envFrom([])->eventsEnabled() === false && envFrom(['CENTRAL_EVENTS_ENABLED' => 'yes'])->eventsEnabled() === false, 'config: events flag off by default and for non-truthy values');
check(envFrom(['CENTRAL_EVENTS_ENABLED' => '1'])->eventsEnabled() && envFrom(['CENTRAL_EVENTS_ENABLED' => 'TRUE'])->eventsEnabled(), 'config: events flag on for 1 and true');

$handled = [];
$handler = function (array $env) use (&$handled): void {
    $handled[] = $env['eventId'];
};
$makeConsumer = fn (?string $org, array $handlers) => new EventConsumer(
    new SignedEventVerifier($secret), new InMemoryProcessedEventStore(), 'scheduled', $handlers, $org
);
$validBody = signedBody($base, $secret);

// Tenant: a correctly signed event for another organisation is refused and never claimed or handled.
$tenant = $makeConsumer($orgId, ['example.v1' => $handler]);
$foreign = signedBody(array_merge($base, ['organisationId' => $otherOrg]), $secret);
check(reasonOf(fn () => $tenant->handle($foreign, $nowOk)) === 'tenant_mismatch' && $handled === [], 'tenant: signed event for another organisation refused');
// Order: a foreign org with a bad signature must fail on the signature, not on the tenant.
$forgedForeign = str_replace('"n":1', '"n":2', $foreign);
check(reasonOf(fn () => $tenant->handle($forgedForeign, $nowOk)) === 'bad_signature', 'tenant: signature is checked before the tenant');
check($tenant->handle($validBody, $nowOk) === 'processed' && count($handled) === 1, 'tenant: event for the configured organisation processed');

// Replay: the same delivery twice runs the handler once.
$replay = $makeConsumer($orgId, ['example.v1' => $handler]);
check($replay->handle($validBody, $nowOk) === 'processed' && $replay->handle($validBody, $nowOk) === 'duplicate' && count($handled) === 2, 'replay: second delivery is a duplicate and runs nothing');

// Ingress: HTTP status mapping and the flag.
$ingressOn = new EventIngress($makeConsumer($orgId, ['example.v1' => $handler]), true);
$ingressOff = new EventIngress($makeConsumer($orgId, ['example.v1' => $handler]), false);
check($ingressOff->handle($validBody, $nowOk) === [404, ['error' => 'not_found']] && count($handled) === 2, 'ingress: disabled flag answers 404 and handles nothing');
[$status, $body] = $ingressOn->handle(str_replace('"n":1', '"n":9', $validBody), $nowOk);
check($status === 401 && $body === ['error' => 'bad_signature'], 'ingress: bad signature answers 401');
$before = count($handled);
[$status, $body] = $ingressOn->handle($validBody, $nowOk);
check($status === 200 && $body === ['status' => 'processed'] && count($handled) === $before + 1, 'ingress: valid event answers 200 processed');
[$status, $body] = $ingressOn->handle($validBody, $nowOk);
check($status === 200 && $body === ['status' => 'duplicate'] && count($handled) === $before + 1, 'ingress: replayed valid event answers 200 duplicate');
$fresh = signedBody(array_merge($base, ['eventId' => '9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d', 'idempotencyKey' => 'k-future']), $secret);
$before = count($handled);
[$status, $body] = $ingressOn->handle($fresh, $nowOk);
check($status === 200 && $body === ['status' => 'processed'] && count($handled) === $before + 1, 'ingress: new event with a fresh key answers 200 processed');
$future = signedBody(array_merge($base, ['eventId' => '9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6e', 'idempotencyKey' => 'k-far-future']), $secret);
$before = count($handled);
[$status, $body] = $ingressOn->handle($future, strtotime('2026-11-14T23:00:00Z'));
check($status === 400 && $body === ['error' => 'from_future'] && count($handled) === $before, 'ingress: future-dated event answers 400 and is not handled');
[$status] = $ingressOn->handle(signedBody(array_merge($base, ['schemaVersion' => 2, 'idempotencyKey' => 'k-v2']), $secret), $nowOk);
check($status === 422, 'ingress: unsupported event version answers 422');
$failing = new EventIngress($makeConsumer($orgId, ['example.v1' => function (): void {
    throw new RuntimeException('effect failed');
}]), true);
[$status, $body] = $failing->handle(signedBody(array_merge($base, ['idempotencyKey' => 'k-fail']), $secret), $nowOk);
check($status === 500 && $body === ['error' => 'handler_failed'], 'ingress: handler failure answers 500 so Central retries');

// Database store: claim, duplicate, release. SQLite stands in for the migration's table here.
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE central_processed_events (id INTEGER PRIMARY KEY AUTOINCREMENT, consumer VARCHAR(64) NOT NULL, idempotency_key VARCHAR(200) NOT NULL, event_id VARCHAR(36) NOT NULL, created_at TIMESTAMP NOT NULL, UNIQUE (consumer, idempotency_key))');
$store = new DatabaseProcessedEventStore($pdo);
$eid = '8f14e45f-ceea-4672-9c2a-1d2b3c4d5e6f';
check($store->claim('scheduled', 'key-a', $eid) === true, 'db store: first claim succeeds');
check($store->claim('scheduled', 'key-a', $eid) === false, 'db store: duplicate claim refused by unique key');
check($store->claim('other', 'key-a', $eid) === true, 'db store: same key under another consumer is independent');
$store->release('scheduled', 'key-a');
check($store->claim('scheduled', 'key-a', $eid) === true, 'db store: released claim can be taken again');
$durable = new DatabaseProcessedEventStore($pdo);
check($durable->claim('scheduled', 'key-a', $eid) === false, 'db store: claim survives a new store instance');
$dbConsumer = new EventConsumer(new SignedEventVerifier($secret), $store, 'scheduled', ['example.v1' => $handler], $orgId);
$dbBody = signedBody(array_merge($base, ['idempotencyKey' => 'k-db']), $secret);
check($dbConsumer->handle($dbBody, $nowOk) === 'processed' && $dbConsumer->handle($dbBody, $nowOk) === 'duplicate', 'db store: consumer replay protection through the database');

// Claim and effect share one transaction: a failed effect leaves no claim and no write, so the retry is processed.
$atomicPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$atomicPdo->exec('CREATE TABLE central_processed_events (id INTEGER PRIMARY KEY AUTOINCREMENT, consumer VARCHAR(64) NOT NULL, idempotency_key VARCHAR(200) NOT NULL, event_id VARCHAR(36) NOT NULL, created_at TIMESTAMP NOT NULL, UNIQUE (consumer, idempotency_key))');
$atomicPdo->exec('CREATE TABLE side_effects (id INTEGER PRIMARY KEY AUTOINCREMENT, label VARCHAR(64) NOT NULL)');
$effectFails = true;
$atomicConsumer = new EventConsumer(new SignedEventVerifier($secret), new DatabaseProcessedEventStore($atomicPdo), 'scheduled', [
    'example.v1' => function (array $env) use ($atomicPdo, &$effectFails): void {
        $atomicPdo->prepare('INSERT INTO side_effects (label) VALUES (?)')->execute([$env['eventId']]);
        if ($effectFails) {
            $effectFails = false;
            throw new RuntimeException('effect failed after its write');
        }
    },
], $orgId);
$atomicBody = signedBody(array_merge($base, ['idempotencyKey' => 'k-atomic']), $secret);
$atomicThrew = false;
try {
    $atomicConsumer->handle($atomicBody, $nowOk);
} catch (RuntimeException) {
    $atomicThrew = true;
}
$rowCount = static fn (string $table): int => (int) $atomicPdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
check($atomicThrew && $rowCount('central_processed_events') === 0 && $rowCount('side_effects') === 0 && !$atomicPdo->inTransaction(), 'db store: failed effect rolls back its claim and its write');
check($atomicConsumer->handle($atomicBody, $nowOk) === 'processed' && $rowCount('side_effects') === 1, 'db store: retry after a failed effect is processed, not reported as duplicate');
check($atomicConsumer->handle($atomicBody, $nowOk) === 'duplicate' && $rowCount('side_effects') === 1, 'db store: effect applied once, replay is duplicate');

// Narrowed duplicate check: a non-duplicate integrity failure (SQLSTATE 23000) must surface as an error.
$strictPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$strictPdo->exec('CREATE TABLE central_processed_events (id INTEGER PRIMARY KEY AUTOINCREMENT, consumer VARCHAR(64) NOT NULL, idempotency_key VARCHAR(200) NOT NULL, event_id VARCHAR(36) NOT NULL, created_at TIMESTAMP NOT NULL, UNIQUE (consumer, idempotency_key))');
$strictPdo->exec("CREATE TRIGGER block_consumer BEFORE INSERT ON central_processed_events WHEN NEW.consumer = 'blocked' BEGIN SELECT RAISE(ABORT, 'consumer blocked'); END");
$strictStore = new DatabaseProcessedEventStore($strictPdo);
$integrityError = null;
try {
    $strictStore->claim('blocked', 'k-x', $eid);
} catch (PDOException $e) {
    $integrityError = $e;
}
check($integrityError !== null && $integrityError->getCode() === '23000', 'db store: non-duplicate integrity failure is thrown, not reported as duplicate');
$blockedRun = false;
$blockedThrew = false;
try {
    $strictStore->claimAndRun('blocked', 'k-x', $eid, function () use (&$blockedRun): void {
        $blockedRun = true;
    });
} catch (PDOException) {
    $blockedThrew = true;
}
check($blockedThrew && !$blockedRun, 'db store: effect never runs when the claim fails for a non-duplicate reason');
check($strictStore->claim('scheduled', 'k-x', $eid) === true && $strictStore->claim('scheduled', 'k-x', $eid) === false, 'db store: a real duplicate key still returns false');
// --- Env template: every variable CentralConfig reads must be declared in core/.env.example ---
$configSource = (string) file_get_contents(dirname(__DIR__).'/core/app/Central/Config/CentralConfig.php');
$template = (string) file_get_contents(dirname(__DIR__).'/core/.env.example');
preg_match_all("/(?:required|lookup|optional|exact|originOnly)\\(\\s*'([A-Z][A-Z0-9_]*)'/", $configSource, $readMatches);
$readNames = array_values(array_unique($readMatches[1]));
preg_match_all('/^([A-Z][A-Z0-9_]*)=/m', $template, $templateMatches);
$declared = $templateMatches[1];
check(count($readNames) >= 9, 'env template: CentralConfig read set was found by the scan');
foreach ($readNames as $name) {
    check(in_array($name, $declared, true), "env template: {$name} is read by CentralConfig but missing from core/.env.example");
}
// Each comment sits directly above the variable it describes.
$envLines = explode("\n", $template);
$lineBefore = static function (array $lines, string $var): string {
    foreach ($lines as $i => $line) {
        if (str_starts_with($line, $var.'=')) {
            return $i > 0 ? $lines[$i - 1] : '';
        }
    }

    return '';
};
check(str_contains($lineBefore($envLines, 'CENTRAL_SIGNIN_ENABLED'), 'sign-in routes stay off'), 'env template: sign-in comment sits above CENTRAL_SIGNIN_ENABLED');
check(str_contains($lineBefore($envLines, 'TITAN_SERVICE_TOKEN_URL'), 'Server-to-server calls to Central'), 'env template: service client comment sits above TITAN_SERVICE_TOKEN_URL');
check(!str_contains($lineBefore($envLines, 'CENTRAL_SIGNIN_ENABLED'), 'Server-to-server'), 'env template: service client comment is not above the sign-in flag');
// Every name Central's setup tool writes into scheduled.env (Central tools/logto-provision/env-files.mjs), and the
// contract-level names of Central deploy/scheduled.env.example, must be in both example files.
$setupToolNames = ['TITAN_CENTRAL_ORIGIN', 'TITAN_OIDC_ISSUER', 'TITAN_OIDC_JWKS_URI', 'TITAN_OIDC_CLIENT_ID', 'TITAN_OIDC_CLIENT_SECRET',
    'TITAN_OIDC_REDIRECT_URI', 'TITAN_OIDC_POST_LOGOUT_REDIRECT_URI', 'TITAN_OIDC_RESOURCE', 'TITAN_OIDC_SCOPES',
    'TITAN_SERVICE_TOKEN_URL', 'TITAN_SERVICE_CLIENT_ID', 'TITAN_SERVICE_CLIENT_SECRET', 'TITAN_SERVICE_RESOURCE', 'TITAN_CENTRAL_HANDBACK_SECRET'];
$contractNames = ['TITAN_PRODUCT_ID', 'TITAN_DEPLOYMENT_MODE', 'TITAN_PRODUCT_DATABASE_URL', 'TITAN_OIDC_AUDIENCE', 'TITAN_CENTRAL_PROBE_URL', 'TITAN_CENTRAL_EVENTS_URL'];
$rootTemplate = (string) file_get_contents(dirname(__DIR__).'/.env.example');
foreach (array_merge($setupToolNames, $contractNames) as $name) {
    check(preg_match('/^'.$name.'=/m', $template) === 1 && preg_match('/^'.$name.'=/m', $rootTemplate) === 1, "env template: {$name} from Central's setup is in both example files");
}
foreach (['TITAN_OIDC_CLIENT_ID', 'TITAN_OIDC_CLIENT_SECRET', 'TITAN_SERVICE_CLIENT_ID', 'TITAN_SERVICE_CLIENT_SECRET', 'CENTRAL_EVENTS_HMAC_SECRET', 'TITAN_CENTRAL_HANDBACK_SECRET'] as $secretName) {
    check(preg_match('/^'.$secretName.'=$/m', $template) === 1 && preg_match('/^'.$secretName.'=$/m', $rootTemplate) === 1, "env template: {$secretName} has no value committed");
}
// The example values must pass CentralConfig as they stand (secrets filled in on the server).
$exampleEnv = [];
foreach (explode("\n", $template) as $line) {
    if (preg_match('/^([A-Z][A-Z0-9_]*)=(.*)$/', $line, $m)) {
        $exampleEnv[$m[1]] = trim($m[2], '"');
    }
}
$exampleCfg = envFrom(array_merge($exampleEnv, ['TITAN_OIDC_CLIENT_ID' => 'id', 'TITAN_OIDC_CLIENT_SECRET' => 's', 'TITAN_SERVICE_CLIENT_ID' => 'id', 'TITAN_SERVICE_CLIENT_SECRET' => 's']));
check($exampleCfg->centralOrigin() === 'https://titanzero.pro' && $exampleCfg->oidcIssuer() === 'https://auth.titanzero.io/oidc'
    && $exampleCfg->oidcRedirectUri() === 'https://app.scheduledat.work/auth/titan/scheduled/callback'
    && $exampleCfg->oidcPostLogoutRedirectUri() === 'https://app.scheduledat.work/' && $exampleCfg->oidcResource() === 'urn:titan-central:app:scheduled'
    && $exampleCfg->serviceResource() === 'urn:titan-central:product:scheduled' && $exampleCfg->serviceTokenUrl() === 'https://auth.titanzero.io/oidc/token'
    && $exampleCfg->oidcJwksUri() === 'https://auth.titanzero.io/oidc/jwks' && $exampleCfg->oidcScopes() === 'openid profile email'
    && $exampleCfg->signInEnabled() === false && $exampleCfg->eventsEnabled() === false, 'env template: example values are valid and the switches are off');
check(CompanyHandback::fromConfig($exampleCfg) === null && $exampleCfg->companyHandbackReturnUrl() === 'https://app.scheduledat.work/auth/titan/scheduled/start'
    && $exampleCfg->productId() === 'scheduled', 'env template: the company hand-back is off in the example and returns to Scheduled\'s start');

require_once __DIR__.'/booking_event_outbox_test.php';
require_once __DIR__.'/booking_owner_cancel_guard_test.php';

// --- Report -----------------------------------------------------------------
$total = $passed + count($failures);
foreach ($failures as $label) {
    fwrite(STDERR, "FAIL: {$label}\n");
}
echo "{$passed}/{$total} Central integration checks passed\n";
exit($failures === [] ? 0 : 1);
