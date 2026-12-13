<?php
declare(strict_types=1);

namespace App\Central\Oidc;

use App\Central\CentralException;
use App\Central\Http\HttpTransport;
use App\Central\Service\ServiceTokenClient;

/**
 * Authorization-code + PKCE sign-in against Logto, Central's identity provider. The code is exchanged over the
 * back channel (server to token endpoint, client authentication, PKCE verifier, `resource`). The ID token is then
 * checked for signature (Logto JWKS), issuer, audience (the client ID), expiry, nonce and subject. The access token
 * must be a JWT for Scheduled's sign-in resource, because Central's access check accepts nothing else.
 *
 * No company comes out of this step. Logto tokens carry no Central company UUID, and the company is never taken
 * from a token claim (Central docs/CONNECT_YOUR_APPS.md); CentralSessionStarter decides it afterwards.
 * Pending state is single-use: the caller must discard it after one call to complete(), whether or not it succeeds.
 */
final class CentralSignIn
{
    public const SESSION_KEY = 'central_signin';

    /** @param null|\Closure():int $clock */
    public function __construct(
        private readonly HttpTransport $http,
        private readonly OidcDiscovery $discovery,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $redirectUri,
        private readonly string $resource,
        private readonly ?\Closure $clock = null,
        private readonly string $scope = AuthorizationRequest::SCOPE,
    ) {
    }

    public function begin(): AuthorizationRequest
    {
        return AuthorizationRequest::create($this->discovery, $this->clientId, $this->redirectUri, $this->resource, $this->scope);
    }

    /**
     * @param array<string,mixed> $pending state, nonce and code_verifier stored at begin()
     * @return array{iss:string, sub:string, accessToken:string, accessTokenExpiresAt:int} verified identity and user token
     */
    public function complete(array $pending, mixed $returnedState, mixed $code): array
    {
        $state = $pending['state'] ?? '';
        $nonce = $pending['nonce'] ?? '';
        $verifier = $pending['code_verifier'] ?? '';
        if (!is_string($state) || !is_string($nonce) || !is_string($verifier) || $nonce === '' || $verifier === '') {
            throw new CentralException('no_pending_signin', 'No sign-in is pending for this browser.');
        }
        AuthorizationRequest::assertState($state, is_string($returnedState) ? $returnedState : null);
        if (!is_string($code) || $code === '' || strlen($code) > 2048) {
            throw new CentralException('code_missing', 'Central did not return an authorization code.');
        }

        $token = $this->http->postForm(
            $this->discovery->tokenEndpoint(),
            [
                'grant_type' => 'authorization_code',
                'code' => $code,
                'redirect_uri' => $this->redirectUri,
                'code_verifier' => $verifier,
                'resource' => $this->resource,
            ],
            ['Authorization: Basic '.base64_encode(rawurlencode($this->clientId).':'.rawurlencode($this->clientSecret))],
        );
        $idToken = $token['json']['id_token'] ?? null;
        if ($token['status'] !== 200 || !is_string($idToken) || $idToken === '') {
            throw new CentralException('token_exchange_failed', 'Central did not issue an ID token.');
        }

        $jwks = $this->http->getJson($this->discovery->jwksUri());
        if ($jwks['status'] !== 200 || !is_array($jwks['json'])) {
            throw new CentralException('jwks_failed', 'Central signing keys could not be read.');
        }
        $claims = IdTokenVerifier::verify($idToken, $jwks['json']);

        $aud = $claims['aud'] ?? null;
        if (is_array($aud) && count($aud) > 1 && ($claims['azp'] ?? null) !== $this->clientId) {
            throw new CentralException('wrong_audience', 'ID token has several audiences and no matching azp.');
        }
        $now = $this->clock !== null ? ($this->clock)() : time();
        IdTokenClaims::assertValid($claims, $this->discovery->issuer(), $this->clientId, $nonce, $now);

        // The access token is passed to Central's access check, which verifies its signature. Here it only has to be
        // a JWT for Scheduled's resource that has not expired, so an opaque or misdirected token fails before use.
        $accessToken = $token['json']['access_token'] ?? null;
        if (!is_string($accessToken) || $accessToken === '' || strlen($accessToken) > 8192
            || preg_match('/\A[A-Za-z0-9_\-.]+\z/', $accessToken) !== 1) {
            throw new CentralException('access_token_missing', 'Central did not issue an access token for Scheduled.');
        }
        try {
            $expiresAt = ServiceTokenClient::assertAudience($accessToken, $this->resource, $now);
        } catch (CentralException) {
            throw new CentralException('access_token_invalid', 'Access token is not a JWT for Scheduled.');
        }
        $tokenSubject = self::payload($accessToken)['sub'] ?? null;
        if ($tokenSubject !== $claims['sub']) {
            throw new CentralException('access_token_invalid', 'Access token belongs to another subject.');
        }

        return [
            'iss' => $this->discovery->issuer(),
            'sub' => (string) $claims['sub'],
            'accessToken' => $accessToken,
            'accessTokenExpiresAt' => $expiresAt,
        ];
    }

    /** @return array<string,mixed> */
    private static function payload(string $jwt): array
    {
        $parts = explode('.', $jwt);
        $data = json_decode(base64_decode(strtr($parts[1] ?? '', '-_', '+/'), true) ?: '', true);

        return is_array($data) ? $data : [];
    }
}
