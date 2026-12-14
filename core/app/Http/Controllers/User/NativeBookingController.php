<?php

namespace App\Http\Controllers\User;

use App\Booking\Native\BookingError;
use App\Booking\Native\CentralCompany;
use App\Booking\Native\NativeBookingCatalogue;
use App\Booking\Native\NativeBookingEngine;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Owner JSON API for the native booking core (Scheduled #46, #47, #58).
 * The company comes from the Central session only; see CentralCompany.
 * Contract: docs/NATIVE_BOOKING_CONTRACT.md.
 */
class NativeBookingController extends Controller
{
    private const STATUS = [
        'invalid_request' => 422, 'not_found' => 404, 'slot_unavailable' => 409, 'idempotency_conflict' => 409,
        'hold_invalid' => 409, 'version_conflict' => 409, 'already_cancelled' => 409,
    ];

    /** The owner's booking screen. The page itself holds no booking data; it loads everything from the JSON routes. */
    public function page(Request $r)
    {
        return response()->view('user.native-booking-management', ['company' => CentralCompany::fromRequest($r)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function catalogue(Request $r): JsonResponse
    {
        return $this->respond($r, fn (string $c) => $this->catalogueService()->catalogue($c));
    }

    public function createLocation(Request $r): JsonResponse
    {
        return $this->respond($r, fn (string $c) => $this->catalogueService()->createLocation($c, $this->input($r)), 201, 'location.created');
    }

    public function createService(Request $r): JsonResponse
    {
        return $this->respond($r, fn (string $c) => $this->catalogueService()->createService($c, $this->input($r)), 201, 'service.created');
    }

    public function archiveService(Request $r, string $id): JsonResponse
    {
        return $this->respond($r, fn (string $c) => $this->catalogueService()->archive($c, 'service', (int) $id), 200, 'service.archived');
    }

    public function createStaff(Request $r): JsonResponse
    {
        return $this->respond($r, fn (string $c) => $this->catalogueService()->createStaff($c, $this->input($r)), 201, 'staff.created');
    }

    public function archiveStaff(Request $r, string $id): JsonResponse
    {
        return $this->respond($r, fn (string $c) => $this->catalogueService()->archive($c, 'staff', (int) $id), 200, 'staff.archived');
    }

    public function staffServices(Request $r, string $id): JsonResponse
    {
        return $this->respond($r, fn (string $c) => $this->catalogueService()->setStaffServices($c, (int) $id, $this->input($r)['service_ids'] ?? null), 200, 'staff.services_set');
    }

    public function staffHours(Request $r, string $id): JsonResponse
    {
        return $this->respond($r, fn (string $c) => $this->catalogueService()->setWeeklyHours($c, (int) $id, $this->input($r)), 200, 'staff.hours_set');
    }

    public function staffTimeOff(Request $r, string $id): JsonResponse
    {
        return $this->respond($r, fn (string $c) => $this->catalogueService()->addTimeOff($c, (int) $id, $this->input($r)), 201, 'staff.time_off_added');
    }

    public function availability(Request $r): JsonResponse
    {
        return $this->respond($r, function (string $c) use ($r) {
            $staff = $r->query('staff_id');
            return $this->engine()->availability($c, $this->queryInt($r, 'service_id'), (string) $r->query('date', ''),
                $staff === null ? null : $this->queryInt($r, 'staff_id'));
        });
    }

    public function index(Request $r): JsonResponse
    {
        return $this->respond($r, fn (string $c) => $this->engine()->listBookings($c, (string) $r->query('from', ''), (string) $r->query('to', ''),
            $r->query('status') === null ? null : (string) $r->query('status')));
    }

    public function hold(Request $r): JsonResponse
    {
        return $this->respond($r, fn (string $c) => $this->engine()->hold($c, $this->input($r)), 201, 'hold.created');
    }

    public function commit(Request $r): JsonResponse
    {
        return $this->respond($r, fn (string $c) => $this->engine()->commit($c, $this->input($r)), 201, 'booking.committed');
    }

    public function show(Request $r, string $id): JsonResponse
    {
        return $this->respond($r, fn (string $c) => $this->engine()->get($c, $id));
    }

    public function cancel(Request $r, string $id): JsonResponse
    {
        return $this->respond($r, function (string $c) use ($r, $id) {
            $version = $this->input($r)['version'] ?? null;
            if (!is_int($version) || $version < 1) {
                throw new BookingError('invalid_request', 'version is required: the version you last saw');
            }
            return $this->engine()->cancel($c, $id, $version);
        }, 200, 'booking.cancelled');
    }

    // ---- internals -------------------------------------------------------

    private function respond(Request $r, callable $work, int $status = 200, ?string $audit = null): JsonResponse
    {
        $company = CentralCompany::fromRequest($r);
        if ($company === null) {
            return response()->json(['error' => 'central_session_required',
                'message' => 'Sign in through Titan Central to manage bookings for your company.'], 403);
        }
        try {
            $result = $work($company);
        } catch (BookingError $e) {
            return response()->json(['error' => $e->reason, 'message' => $e->getMessage()], self::STATUS[$e->reason]);
        }
        if ($audit !== null) {
            $replayed = is_array($result) && ($result['replayed'] ?? false) === true;
            if (!$replayed) {
                Log::info('native_booking.'.$audit, ['company_id' => $company, 'user_id' => optional($r->user())->id,
                    'id' => is_array($result) ? ($result['id'] ?? null) : null]);
            }
            if ($replayed) {
                $status = 200;
            }
        }
        return response()->json($result, $status);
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

    private function catalogueService(): NativeBookingCatalogue
    {
        return new NativeBookingCatalogue(DB::connection()->getPdo());
    }
}
