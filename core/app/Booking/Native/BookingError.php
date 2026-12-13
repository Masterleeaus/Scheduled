<?php
declare(strict_types=1);

namespace App\Booking\Native;

/** A refused booking request. The reason is a stable, public, machine-readable code. */
final class BookingError extends \RuntimeException
{
    public const REASONS = [
        'invalid_request', 'not_found', 'slot_unavailable', 'idempotency_conflict',
        'hold_invalid', 'version_conflict', 'already_cancelled',
    ];

    public function __construct(public readonly string $reason, string $message = '')
    {
        if (!in_array($reason, self::REASONS, true)) {
            throw new \LogicException('Unknown booking error reason');
        }
        parent::__construct($message !== '' ? $message : $reason);
    }
}
