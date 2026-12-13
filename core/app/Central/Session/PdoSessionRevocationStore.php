<?php
declare(strict_types=1);

namespace App\Central\Session;

/**
 * SessionRevocationStore on the central_session_revocations table (unique on company + subject digest).
 * record() runs on the caller's connection, so inside the event claim's transaction (DatabaseProcessedEventStore)
 * a failure rolls the claim back and Central retries the delivery.
 */
final class PdoSessionRevocationStore implements SessionRevocationStore
{
    public const TABLE = 'central_session_revocations';

    public function __construct(private readonly \PDO $pdo)
    {
    }

    public function currentGeneration(string $organisationId, string $subject): int
    {
        $statement = $this->pdo->prepare(
            'SELECT generation FROM '.self::TABLE.' WHERE central_organisation_id = ? AND subject_sha256 = ? LIMIT 1'
        );
        $statement->execute([strtolower($organisationId), hash('sha256', $subject)]);
        $value = $statement->fetchColumn();

        return $value === false ? 0 : max(0, (int) $value);
    }

    public function record(string $organisationId, string $subject, int $generation): void
    {
        $organisationId = strtolower($organisationId);
        $digest = hash('sha256', $subject);
        $now = gmdate('Y-m-d H:i:s');
        $update = $this->pdo->prepare(
            'UPDATE '.self::TABLE.' SET generation = ?, updated_at = ? '
            .'WHERE central_organisation_id = ? AND subject_sha256 = ? AND generation < ?'
        );
        $update->execute([$generation, $now, $organisationId, $digest, $generation]);
        if ($update->rowCount() > 0) {
            return;
        }
        $exists = $this->pdo->prepare(
            'SELECT 1 FROM '.self::TABLE.' WHERE central_organisation_id = ? AND subject_sha256 = ? LIMIT 1'
        );
        $exists->execute([$organisationId, $digest]);
        if ($exists->fetchColumn() !== false) {
            return; // already at this generation or higher
        }
        // A concurrent insert for the same person fails on the unique key; the claim rolls back and Central retries.
        $insert = $this->pdo->prepare(
            'INSERT INTO '.self::TABLE.' (central_organisation_id, subject_sha256, generation, created_at, updated_at) VALUES (?, ?, ?, ?, ?)'
        );
        $insert->execute([$organisationId, $digest, $generation, $now, $now]);
    }
}
