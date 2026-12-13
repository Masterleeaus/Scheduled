<?php
declare(strict_types=1);

namespace App\Central\Session;

/**
 * Per-request check of a session opened through Central (the central.session middleware). Sessions opened another
 * way carry no Central data and are not this class's concern.
 *   revoked    Central revoked a later generation for this person and company: end the session now.
 *   expired    The entitlements are due to be asked again: sign in again (Logto's own session makes it quick).
 *   forbidden  The action needs a grant Central did not give at sign-in.
 *   invalid    The stored Central data is malformed: end the session.
 */
final class CentralSessionCheck
{
    public const OK = 'ok';
    public const REVOKED = 'revoked';
    public const EXPIRED = 'expired';
    public const FORBIDDEN = 'forbidden';
    public const INVALID = 'invalid';

    public static function evaluate(mixed $central, SessionRevocationStore $revocations, int $now, ?string $action = null): string
    {
        if (!is_array($central)
            || !is_string($central['subject'] ?? null) || $central['subject'] === ''
            || !is_string($central['organisation_id'] ?? null)
            || !is_int($central['generation'] ?? null) || !is_int($central['recheck_at'] ?? null)
            || !is_array($central['grants'] ?? null) || ($central['grants']['session:open'] ?? null) !== true) {
            return self::INVALID;
        }
        if ($revocations->currentGeneration($central['organisation_id'], $central['subject']) > $central['generation']) {
            return self::REVOKED;
        }
        if ($now >= $central['recheck_at']) {
            return self::EXPIRED;
        }
        if ($action !== null && ($central['grants'][$action] ?? null) !== true) {
            return self::FORBIDDEN;
        }

        return self::OK;
    }
}
