<?php
declare(strict_types=1);

namespace App\Central\Session;

use App\Central\Access\AccessCheckClient;
use App\Central\Access\AccessDecision;
use App\Central\Handback\CompanyChoice;
use App\Central\Link\CentralUserLinkResolver;

/**
 * Decides what happens after a verified Central sign-in, before any local session exists.
 *
 * Company (owner decision 2026-12-13, Central docs/integration/FRONT_DESK_COMPANY_IDENTITY_MAPPING.md 3.1):
 * Scheduled never picks a company and never takes one from a token claim, query string or form field.
 *  - no approved link for this person: refused;
 *  - a company Central handed back from its list (CompanyChoice, verified on the start route): used only when its
 *    subject is this person and the company is one of their approved linked companies; otherwise ignored;
 *  - links in several companies: the person is sent to Central's company list;
 *  - a link in exactly one company: that company, confirmed by Central's access check below.
 * Whichever company is used, Central's access check below still decides.
 *
 * Entitlements: Central must answer allowed for session:open, or nothing opens. bookings:read is asked once at
 * sign-in and kept with the session; booking pages require it. Both are asked again whenever the session reaches
 * its recheck time (at most the access token's lifetime), by signing in again.
 *
 * Revocation: the session keeps Central's current revoked generation for this person and company, so a later
 * session_revoked event with a higher generation ends it (CentralSessionCheck).
 */
final class CentralSessionStarter
{
    public const SESSION_KEY = 'central_session';
    /** Upper bound on how long entitlements are trusted without asking Central again. */
    public const MAX_RECHECK_SECONDS = 3600;

    /** @param null|\Closure():int $clock */
    public function __construct(
        private readonly CentralUserLinkResolver $links,
        private readonly AccessCheckClient $access,
        private readonly SessionRevocationStore $revocations,
        private readonly string $companyListUrl,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** @param array{iss:string, sub:string, accessToken:string, accessTokenExpiresAt:int} $verified */
    public function start(array $verified, ?CompanyChoice $choice = null): SessionStart
    {
        $companies = $this->links->organisationIds($verified['iss'], $verified['sub']);
        if ($companies === []) {
            return SessionStart::refused(SessionStart::DENIED, 'no_linked_account');
        }
        $organisationId = $this->chosenCompany($verified['sub'], $companies, $choice);
        if ($organisationId === null && count($companies) > 1) {
            return SessionStart::chooseCompany($this->companyListUrl);
        }
        $organisationId ??= $companies[0];
        $localUserId = $this->links->localUserId($verified['iss'], $verified['sub'], $organisationId);
        if ($localUserId === null) {
            return SessionStart::refused(SessionStart::DENIED, 'no_linked_account');
        }

        $open = $this->access->check($verified['accessToken'], $organisationId, 'session:open');
        if (!$open->isAllowed()) {
            return SessionStart::refused(match ($open->outcome) {
                AccessDecision::DENIED => SessionStart::DENIED,
                AccessDecision::REAUTHENTICATE => SessionStart::REAUTHENTICATE,
                default => SessionStart::UNAVAILABLE,
            }, $open->reason);
        }
        // Anything but an explicit allow leaves the booking pages closed for this session.
        $bookings = $this->access->check($verified['accessToken'], $organisationId, 'bookings:read');

        $now = $this->clock !== null ? ($this->clock)() : time();
        $recheckAt = min($verified['accessTokenExpiresAt'], $now + self::MAX_RECHECK_SECONDS);

        return SessionStart::signedIn($localUserId, [
            'issuer' => $verified['iss'],
            'subject' => $verified['sub'],
            'organisation_id' => $organisationId,
            'role' => (string) $open->role,
            'grants' => ['session:open' => true, 'bookings:read' => $bookings->isAllowed()],
            'generation' => $this->revocations->currentGeneration($organisationId, $verified['sub']),
            'recheck_at' => $recheckAt,
        ]);
    }

    /**
     * The handed-back company, only when it was chosen by this same person and is one of their linked companies.
     *
     * @param list<string> $companies
     */
    private function chosenCompany(string $subject, array $companies, ?CompanyChoice $choice): ?string
    {
        if ($choice === null || !hash_equals($subject, $choice->subject)) {
            return null;
        }
        foreach ($companies as $company) {
            if (strtolower($company) === $choice->organisationId) {
                return $company;
            }
        }

        return null;
    }
}
