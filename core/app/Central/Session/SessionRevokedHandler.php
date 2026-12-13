<?php
declare(strict_types=1);

namespace App\Central\Session;

use App\Central\CentralException;
use App\Central\Config\CentralConfig;

/**
 * Handler for Central's signed session_revoked event, schema version 1 (Central session-revocation-event.ts and
 * session-revocation-receiver.mjs). Payload: applicationId, logtoSubject, generation; the company is the envelope's
 * organisation. An event for another application in the same company ends nothing here, as in Central's receiver.
 * Registered with EventConsumer under "session_revoked.v1", so it runs after the signature and tenant checks and
 * inside the claim transaction.
 */
final class SessionRevokedHandler
{
    public const EVENT = 'session_revoked.v1';
    private const SUBJECT = '/\A[A-Za-z0-9:_-]{1,200}\z/';

    public function __construct(private readonly SessionRevocationStore $store)
    {
    }

    /** @param array<string,mixed> $envelope verified envelope */
    public function __invoke(array $envelope): void
    {
        if (($envelope['sourceProduct'] ?? null) !== 'central') {
            throw new CentralException('invalid_envelope', 'session_revoked must come from Central.');
        }
        $payload = $envelope['payload'] ?? null;
        if (!is_array($payload) || !is_string($payload['applicationId'] ?? null)) {
            throw new CentralException('invalid_envelope', 'session_revoked payload is invalid.');
        }
        if ($payload['applicationId'] !== CentralConfig::SCHEDULED_PRODUCT_ID) {
            return;
        }
        $subject = $payload['logtoSubject'] ?? null;
        $generation = $payload['generation'] ?? null;
        if (!is_string($subject) || preg_match(self::SUBJECT, $subject) !== 1 || !is_int($generation) || $generation < 1) {
            throw new CentralException('invalid_envelope', 'session_revoked payload is invalid.');
        }
        $this->store->record((string) $envelope['organisationId'], $subject, $generation);
    }
}
