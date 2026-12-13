<?php
declare(strict_types=1);

namespace App\Central\Session;

/** Outcome of CentralSessionStarter::start(). Only SIGNED_IN carries a local user. */
final class SessionStart
{
    public const SIGNED_IN = 'signed_in';
    public const CHOOSE_COMPANY = 'choose_company';
    public const DENIED = 'denied';
    public const REAUTHENTICATE = 'reauthenticate';
    public const UNAVAILABLE = 'unavailable';

    /** @param array<string,mixed> $session */
    private function __construct(
        public readonly string $kind,
        public readonly string $reason,
        public readonly ?int $localUserId = null,
        public readonly array $session = [],
        public readonly ?string $redirectUrl = null,
    ) {
    }

    /** @param array<string,mixed> $session what is kept under CentralSessionStarter::SESSION_KEY */
    public static function signedIn(int $localUserId, array $session): self
    {
        return new self(self::SIGNED_IN, 'allowed', $localUserId, $session);
    }

    public static function chooseCompany(string $companyListUrl): self
    {
        return new self(self::CHOOSE_COMPANY, 'several_companies', null, [], $companyListUrl);
    }

    public static function refused(string $kind, string $reason): self
    {
        return new self($kind, $reason);
    }
}
