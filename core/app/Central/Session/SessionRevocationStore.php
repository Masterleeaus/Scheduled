<?php
declare(strict_types=1);

namespace App\Central\Session;

/**
 * Highest session generation Central has revoked, per company and Logto subject (Central session_revoked event,
 * issues #6 and #102). A Scheduled session remembers the generation it was opened at; when Central's generation is
 * higher, that session is ended. Subjects are stored as SHA-256 digests, as in central_user_links.
 */
interface SessionRevocationStore
{
    /** 0 when Central has never revoked a session for this person in this company. */
    public function currentGeneration(string $organisationId, string $subject): int;

    /** Raises the stored generation to $generation; a lower or equal generation changes nothing. */
    public function record(string $organisationId, string $subject, int $generation): void;
}
