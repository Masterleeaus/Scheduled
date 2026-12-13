<?php
declare(strict_types=1);

namespace App\Central\Handback;

use App\Central\CentralException;
use App\Central\Config\CentralConfig;

/**
 * Central's company hand-back (Central docs/CONNECT_YOUR_APPS.md, "Coming back from Central's company list";
 * reference signer and verifier: Central apps/control-api/src/company-handback.mjs).
 *
 * Send: a person linked to several companies is sent to
 *   <Central>/auth/central/start?return_to=<Scheduled origin>/auth/titan/scheduled/start&state=<nonce>
 * and the nonce is kept in a short-lived HttpOnly, Secure, SameSite=Lax cookie.
 *
 * Return: Central redirects to that start address with central_company=<token>, a compact JWS (HS256) signed with
 * TITAN_CENTRAL_HANDBACK_SECRET (64 hex characters, used as 32 bytes). Scheduled accepts it only when the signature
 * checks (constant-time), alg is HS256, iss is Central's origin, aud is Scheduled's product id, purpose is
 * company_choice, exp is in the future (small clock skew allowed), iat is not in the future, and state equals the
 * cookie's nonce. Anything else is no choice, and sign-in behaves exactly as it does without the hand-back.
 *
 * Off unless TITAN_CENTRAL_HANDBACK_SECRET is set. No network calls.
 */
final class CompanyHandback
{
    /** Query parameter Central adds when it sends the person back. */
    public const PARAM = 'central_company';
    /** Scheduled's own cookie holding the state nonce between the send and the return. */
    public const COOKIE = 'scheduled_central_company_state';
    public const COOKIE_MINUTES = 10;
    /** Session key holding {subject, organisation_id} between the start and the callback of one sign-in. */
    public const SESSION_KEY = 'central_company_choice';
    public const PURPOSE = 'company_choice';
    /** Seconds of clock difference with Central tolerated on exp and iat. */
    public const CLOCK_SKEW_SECONDS = 30;

    private const STATE = '/\A[A-Za-z0-9_-]{16,128}\z/';
    private const TOKEN = '/\A[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\z/';
    private const SUBJECT = '/\A[^\s\x00-\x1f\x7f]{1,256}\z/u';
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    private readonly string $key;

    /**
     * @param string $secretHex 64 hex characters (TITAN_CENTRAL_HANDBACK_SECRET)
     * @param string $issuer Central's origin, the token's iss (TITAN_CENTRAL_ORIGIN)
     * @param string $product Scheduled's product id, the token's aud
     * @param string $returnTo Scheduled's sign-in start, exactly as Central has it on record
     * @param null|\Closure():int $clock Test seam: seconds since the epoch.
     */
    public function __construct(
        string $secretHex,
        private readonly string $issuer,
        private readonly string $product,
        private readonly string $returnTo,
        private readonly ?\Closure $clock = null,
    ) {
        if (preg_match('/\A[0-9a-fA-F]{64}\z/', $secretHex) !== 1) {
            throw new CentralException('config_invalid', 'TITAN_CENTRAL_HANDBACK_SECRET must be 64 hex characters.');
        }
        $this->key = (string) hex2bin($secretHex);
    }

    /** The hand-back from the environment, or null while TITAN_CENTRAL_HANDBACK_SECRET is unset (feature off). */
    public static function fromConfig(CentralConfig $config): ?self
    {
        $secret = $config->companyHandbackSecret();
        if ($secret === null) {
            return null;
        }

        return new self($secret, $config->centralOrigin(), $config->productId(), $config->companyHandbackReturnUrl());
    }

    /** A fresh random state nonce (32 characters of A-Z a-z 0-9 _ -). */
    public static function newState(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    }

    /** Central's company list address with Scheduled's return address and this state. */
    public function companyListUrl(string $companyListUrl, string $state): string
    {
        if (preg_match(self::STATE, $state) !== 1) {
            throw new CentralException('invalid_state', 'The company list state is malformed.');
        }

        return $companyListUrl.(str_contains($companyListUrl, '?') ? '&' : '?').http_build_query([
            'return_to' => $this->returnTo,
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Verifies Central's token against the state kept in this browser's cookie.
     * Returns the choice, or null for anything that does not pass every check. Never throws.
     */
    public function verify(mixed $token, mixed $expectedState): ?CompanyChoice
    {
        if (!is_string($token) || strlen($token) > 4096 || preg_match(self::TOKEN, $token) !== 1) {
            return null;
        }
        if (!is_string($expectedState) || preg_match(self::STATE, $expectedState) !== 1) {
            return null;
        }
        [$h, $p, $s] = explode('.', $token);
        $given = self::base64UrlDecode($s);
        $expected = hash_hmac('sha256', $h.'.'.$p, $this->key, true);
        if ($given === null || !hash_equals($expected, $given)) {
            return null;
        }
        $header = json_decode((string) self::base64UrlDecode($h), true);
        $claims = json_decode((string) self::base64UrlDecode($p), true);
        if (!is_array($header) || !is_array($claims) || ($header['alg'] ?? null) !== 'HS256') {
            return null;
        }
        if (($claims['iss'] ?? null) !== $this->issuer || ($claims['aud'] ?? null) !== $this->product
            || ($claims['purpose'] ?? null) !== self::PURPOSE) {
            return null;
        }
        $now = $this->clock !== null ? ($this->clock)() : time();
        $exp = $claims['exp'] ?? null;
        $iat = $claims['iat'] ?? null;
        if (!is_int($exp) || !is_int($iat) || $exp + self::CLOCK_SKEW_SECONDS <= $now || $iat > $now + self::CLOCK_SKEW_SECONDS) {
            return null;
        }
        $state = $claims['state'] ?? null;
        if (!is_string($state) || !hash_equals($expectedState, $state)) {
            return null;
        }
        $subject = $claims['sub'] ?? null;
        $organisationId = is_string($claims['organisation_id'] ?? null) ? strtolower($claims['organisation_id']) : null;
        if (!is_string($subject) || preg_match(self::SUBJECT, $subject) !== 1 || $organisationId === null || preg_match(self::UUID, $organisationId) !== 1) {
            return null;
        }

        return new CompanyChoice($subject, $organisationId);
    }

    private static function base64UrlDecode(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true);

        return $decoded === false ? null : $decoded;
    }
}
