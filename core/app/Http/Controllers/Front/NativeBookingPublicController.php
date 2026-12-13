<?php

namespace App\Http\Controllers\Front;

use App\Booking\Native\BookingError;
use App\Booking\Native\NativeBookingCatalogue;
use App\Booking\Native\NativeBookingEngine;
use App\Booking\Native\NativePublicSite;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Public booking on a business's own website, on the native core (Scheduled #46, #47).
 * The company comes from the hostname only (NativePublicSite). Customers see services, staff names
 * and free slots, can hold a slot for up to ten minutes and can book it.
 */
class NativeBookingPublicController extends Controller
{
    private const STATUS = [
        'invalid_request' => 422, 'not_found' => 404, 'slot_unavailable' => 409, 'idempotency_conflict' => 409,
        'hold_invalid' => 409, 'version_conflict' => 409, 'already_cancelled' => 409,
    ];

    public function catalogue(Request $r): JsonResponse
    {
        return $this->respond($r, function (string $c): array {
            $cat = (new NativeBookingCatalogue(DB::connection()->getPdo()))->catalogue($c);
            $tz = [];
            foreach ($cat['locations'] as $l) {
                $tz[$l['id']] = ['name' => $l['name'], 'timezone' => $l['timezone']];
            }
            return [
                'contract_version' => $cat['contract_version'],
                'services' => array_map(static fn (array $s): array => [
                    'id' => $s['id'], 'name' => $s['name'], 'duration_minutes' => $s['duration_minutes'],
                    'price_cents' => $s['price_cents'], 'currency' => $s['currency'],
                    'location' => $tz[$s['location_id']] ?? null,
                ], $cat['services']),
                'staff' => array_map(static fn (array $s): array => [
                    'id' => $s['id'], 'display_name' => $s['display_name'], 'service_ids' => $s['service_ids'],
                ], $cat['staff']),
            ];
        });
    }

    public function availability(Request $r): JsonResponse
    {
        return $this->respond($r, function (string $c) use ($r): array {
            $staff = $r->query('staff_id');
            return $this->engine()->availability($c, $this->queryInt($r, 'service_id'), (string) $r->query('date', ''),
                $staff === null ? null : $this->queryInt($r, 'staff_id'));
        });
    }

    public function hold(Request $r): JsonResponse
    {
        return $this->respond($r, function (string $c) use ($r): array {
            $in = $this->input($r);
            unset($in['ttl_seconds']);
            return $this->engine()->hold($c, $in);
        }, 201);
    }

    public function commit(Request $r): JsonResponse
    {
        return $this->respond($r, function (string $c) use ($r): array {
            $b = $this->engine()->commit($c, $this->input($r));
            if ($b['replayed'] === false) {
                Log::info('native_booking.public.booking.committed', ['company_id' => $c, 'id' => $b['id'], 'host' => $r->getHost()]);
            }
            return $b;
        }, 201);
    }

    private function respond(Request $r, callable $work, int $status = 200): JsonResponse
    {
        $company = NativePublicSite::companyForHost($r->getHost());
        if ($company === null) {
            return $this->json(['error' => 'booking_not_available', 'message' => 'Online booking is not available on this website'], 404);
        }
        try {
            $result = $work($company);
        } catch (BookingError $e) {
            return $this->json(['error' => $e->reason, 'message' => $e->getMessage()], self::STATUS[$e->reason]);
        }
        if (($result['replayed'] ?? false) === true) {
            $status = 200;
        }
        return $this->json($result, $status);
    }

    private function json(array $data, int $status): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }

    private function input(Request $r): array
    {
        $data = $r->isJson() ? $r->json()->all() : [];
        if (!is_array($data)) {
            throw new BookingError('invalid_request', 'Send a JSON object');
        }
        return $data;
    }

    private function queryInt(Request $r, string $key): int
    {
        $v = $r->query($key);
        if (!is_string($v) || !preg_match('/^[1-9][0-9]{0,17}$/D', $v)) {
            throw new BookingError('invalid_request', $key.' must be a positive whole number');
        }
        return (int) $v;
    }

    private function engine(): NativeBookingEngine
    {
        return new NativeBookingEngine(DB::connection()->getPdo());
    }
}
