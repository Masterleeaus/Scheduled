<?php

namespace App\Http\Controllers\Central;

use App\Central\CentralException;
use App\Central\Config\CentralConfig;
use App\Central\Events\DatabaseProcessedEventStore;
use App\Central\Events\EventConsumer;
use App\Central\Events\EventIngress;
use App\Central\Events\SignedEventVerifier;
use App\Central\Session\PdoSessionRevocationStore;
use App\Central\Session\SessionRevokedHandler;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Receives signed Central outbox envelopes at POST /api/central/events. The route is registered only when
 * CENTRAL_EVENTS_ENABLED is set. Handled: session_revoked v1 (Central ends a person's sessions in Scheduled). Any
 * other verified event is refused as unsupported_event. The handler writes on the same PDO connection as the
 * idempotency claim, so both commit or roll back together.
 */
class CentralEventController extends Controller
{
    public function receive(Request $request): JsonResponse
    {
        $config = new CentralConfig();
        if (!$config->eventsEnabled()) {
            return response()->json(['error' => 'not_found'], 404);
        }
        try {
            $pdo = DB::connection()->getPdo();
            $ingress = new EventIngress(
                new EventConsumer(
                    new SignedEventVerifier($config->eventsSecret()),
                    new DatabaseProcessedEventStore($pdo),
                    CentralConfig::SCHEDULED_PRODUCT_ID,
                    [SessionRevokedHandler::EVENT => new SessionRevokedHandler(new PdoSessionRevocationStore($pdo))],
                    $config->eventsOrganisationId(),
                ),
                true,
            );
        } catch (CentralException $e) {
            return response()->json(['error' => $e->reason], 503);
        }
        [$status, $body] = $ingress->handle($request->getContent(), time());

        return response()->json($body, $status);
    }
}
