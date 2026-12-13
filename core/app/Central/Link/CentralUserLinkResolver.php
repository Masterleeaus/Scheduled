<?php
declare(strict_types=1);

namespace App\Central\Link;

/**
 * Resolve a verified OIDC identity and company to an explicitly approved local user.
 * The organisation must originate from a signature-verified identity token, not the browser.
 */
interface CentralUserLinkResolver
{
    public function localUserId(string $issuer, string $subject, string $organisationId): ?int;

    /**
     * Companies (Central organisation UUIDs, lower case) this verified identity has an approved, non-revoked link in.
     * Used only to decide whether there is one company or several; the company itself is then confirmed by Central.
     *
     * @return list<string>
     */
    public function organisationIds(string $issuer, string $subject): array;
}
