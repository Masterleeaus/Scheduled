<?php
declare(strict_types=1);

namespace App\Central\Oidc;

use App\Central\CentralException;
use App\Central\Http\HttpTransport;
use App\Central\Http\Origin;

/**
 * Reads Logto's OIDC discovery document once per process, from <issuer>/.well-known/openid-configuration.
 * The document's issuer must equal the configured issuer exactly, and every endpoint must be on the issuer's
 * origin (Logto at https://auth.titanzero.io, not Central's own origin), so a token from another issuer is refused.
 */
final class OidcDiscovery
{
    private const REQUIRED = ['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'];

    /** @var null|array<string,mixed> */
    private ?array $document = null;

    private readonly string $origin;

    public function __construct(
        private readonly HttpTransport $http,
        private readonly string $issuer,
        private readonly bool $allowInsecureLocalhost = false,
        private readonly ?string $expectedJwksUri = null,
    ) {
        $this->origin = Origin::of($issuer, $allowInsecureLocalhost);
    }

    public function discoveryUrl(): string
    {
        return rtrim($this->issuer, '/').'/.well-known/openid-configuration';
    }

    /** @return array<string,mixed> */
    public function document(): array
    {
        if ($this->document !== null) {
            return $this->document;
        }
        $response = $this->http->getJson($this->discoveryUrl());
        if ($response['status'] !== 200 || $response['json'] === null) {
            throw new CentralException('discovery_failed', 'OIDC discovery did not return a configuration document.');
        }
        $doc = $response['json'];
        foreach (self::REQUIRED as $field) {
            if (!isset($doc[$field]) || !is_string($doc[$field]) || $doc[$field] === '') {
                throw new CentralException('discovery_incomplete', "OIDC discovery document has no {$field}.");
            }
            Origin::assertSame($doc[$field], $this->origin, $this->allowInsecureLocalhost);
        }
        if ($doc['issuer'] !== $this->issuer) {
            throw new CentralException('wrong_issuer', 'OIDC discovery names a different issuer than TITAN_OIDC_ISSUER.');
        }
        if ($this->expectedJwksUri !== null && $doc['jwks_uri'] !== $this->expectedJwksUri) {
            throw new CentralException('jwks_mismatch', 'OIDC discovery names a different JWKS address than TITAN_OIDC_JWKS_URI.');
        }
        if (isset($doc['end_session_endpoint'])) {
            if (!is_string($doc['end_session_endpoint'])) {
                throw new CentralException('discovery_incomplete', 'OIDC discovery end_session_endpoint is not a URL.');
            }
            Origin::assertSame($doc['end_session_endpoint'], $this->origin, $this->allowInsecureLocalhost);
        }

        return $this->document = $doc;
    }

    public function issuer(): string
    {
        return (string) $this->document()['issuer'];
    }

    public function authorizationEndpoint(): string
    {
        return (string) $this->document()['authorization_endpoint'];
    }

    public function tokenEndpoint(): string
    {
        return (string) $this->document()['token_endpoint'];
    }

    public function jwksUri(): string
    {
        return (string) $this->document()['jwks_uri'];
    }

    /** Logto's sign-out endpoint, or null when the document does not name one. */
    public function endSessionEndpoint(): ?string
    {
        $value = $this->document()['end_session_endpoint'] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
