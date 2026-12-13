<?php
declare(strict_types=1);

namespace App\Central\Handback;

/**
 * The company a person chose on Central's company list, as Central signed it for Scheduled.
 * A choice, not access: it is used only when its subject is the signed-in person and the company is one of their
 * approved linked companies, and Central's access check is still asked for it before any session opens.
 */
final class CompanyChoice
{
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    public function __construct(
        public readonly string $subject,
        public readonly string $organisationId,
    ) {
    }

    /** @return array{subject:string, organisation_id:string} what is kept in the session for this one sign-in */
    public function toSession(): array
    {
        return ['subject' => $this->subject, 'organisation_id' => $this->organisationId];
    }

    /** Reads what toSession() stored. Anything else (missing, tampered, malformed) is no choice. */
    public static function fromSession(mixed $value): ?self
    {
        if (!is_array($value) || !is_string($value['subject'] ?? null) || !is_string($value['organisation_id'] ?? null)) {
            return null;
        }
        $organisationId = strtolower($value['organisation_id']);
        if ($value['subject'] === '' || preg_match(self::UUID, $organisationId) !== 1) {
            return null;
        }

        return new self($value['subject'], $organisationId);
    }
}
