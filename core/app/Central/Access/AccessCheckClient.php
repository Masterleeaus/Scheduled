<?php
declare(strict_types=1);

namespace App\Central\Access;

use App\Central\CentralException;
use App\Central\Http\HttpTransport;
use App\Central\Http\Origin;

/**
 * Asks Central whether the signed-in person may do one action in Scheduled for one company:
 *   GET <TITAN_CENTRAL_ORIGIN>/v1/access/check?organisation_id=<UUID>&application=scheduled&action=<action>
 *   Authorization: Bearer <the person's access token for urn:titan-central:app:scheduled>
 *
 * Central's answer is the only authority (Central docs/CONNECT_YOUR_APPS.md):
 *   200 {"allowed":true,"role":...}  allowed
 *   403 {"allowed":false,...}        denied; never fall back to a local login
 *   401                              reauthenticate (token missing, expired, wrong issuer or audience)
 *   anything else, or no answer      unavailable; fail closed and retry later
 * Central answers 400 for an application it does not accept yet (Central #100), which is also unavailable.
 * The token is sent only to Central's origin and never logged or put in a message.
 */
final class AccessCheckClient
{
    public const APPLICATION_ID = 'scheduled';
    /** Actions Scheduled asks about. Central's registry declares bookings:read for Scheduled (product-registry.ts). */
    public const ACTIONS = ['session:open', 'bookings:read'];

    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const ROLE = '/\A[a-z][a-z0-9_-]{0,63}\z/';

    public function __construct(
        private readonly HttpTransport $http,
        private readonly string $accessCheckUrl,
        private readonly string $centralOrigin,
        private readonly bool $allowInsecureLocalhost = false,
    ) {
        Origin::assertSame($accessCheckUrl, $centralOrigin, $allowInsecureLocalhost);
        if (str_contains($accessCheckUrl, '?')) {
            throw new CentralException('config_invalid', 'The access check URL must have no query.');
        }
    }

    public function check(string $accessToken, string $organisationId, string $action): AccessDecision
    {
        $organisationId = strtolower($organisationId);
        if (preg_match(self::UUID, $organisationId) !== 1 || !in_array($action, self::ACTIONS, true)) {
            return AccessDecision::unavailable('invalid_request');
        }
        if ($accessToken === '' || preg_match('/\A[A-Za-z0-9_\-.]+\z/', $accessToken) !== 1) {
            return AccessDecision::reauthenticate();
        }
        $query = http_build_query([
            'organisation_id' => $organisationId,
            'application' => self::APPLICATION_ID,
            'action' => $action,
        ], '', '&', PHP_QUERY_RFC3986);
        try {
            $response = $this->http->getJson($this->accessCheckUrl.'?'.$query, ['Authorization: Bearer '.$accessToken]);
        } catch (CentralException) {
            return AccessDecision::unavailable('unreachable');
        }
        $json = $response['json'];
        if ($response['status'] === 200) {
            $role = $json['role'] ?? null;
            if (($json['allowed'] ?? null) === true && is_string($role) && preg_match(self::ROLE, $role) === 1) {
                return AccessDecision::allowed($role);
            }

            return AccessDecision::unavailable('malformed_answer');
        }
        if ($response['status'] === 403) {
            $reason = $json['reason'] ?? null;

            return AccessDecision::denied(is_string($reason) && preg_match(self::ROLE, $reason) === 1 ? $reason : 'denied');
        }
        if ($response['status'] === 401) {
            return AccessDecision::reauthenticate();
        }

        return AccessDecision::unavailable('status_'.$response['status']);
    }
}
