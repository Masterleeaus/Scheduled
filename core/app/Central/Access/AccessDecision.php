<?php
declare(strict_types=1);

namespace App\Central\Access;

/** One answer from Central's access check. Only `allowed` opens anything. */
final class AccessDecision
{
    public const ALLOWED = 'allowed';
    public const DENIED = 'denied';
    public const REAUTHENTICATE = 'reauthenticate';
    public const UNAVAILABLE = 'unavailable';

    private function __construct(
        public readonly string $outcome,
        public readonly ?string $role,
        public readonly string $reason,
    ) {
    }

    public static function allowed(string $role): self
    {
        return new self(self::ALLOWED, $role, 'allowed');
    }

    public static function denied(string $reason): self
    {
        return new self(self::DENIED, null, $reason);
    }

    public static function reauthenticate(): self
    {
        return new self(self::REAUTHENTICATE, null, 'unauthenticated');
    }

    public static function unavailable(string $reason): self
    {
        return new self(self::UNAVAILABLE, null, $reason);
    }

    public function isAllowed(): bool
    {
        return $this->outcome === self::ALLOWED;
    }
}
