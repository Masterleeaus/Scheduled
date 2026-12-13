<?php

namespace App\Http\Controllers\Admin;

use App\Booking\Native\NativeBookingEngine;
use App\Booking\Public\PublicHost;
use App\Http\Controllers\Controller;
use App\Services\Tenants\TenantAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Connect a business tenant and its websites to native booking (Scheduled #46).
 *  - Linking a tenant to a Central company decides whose bookings its websites show, so only the
 *    built-in administrator may do it.
 *  - A tenant owner switches native booking on or off for one of the tenant's sites, on a verified,
 *    active hostname of that site.
 */
class NativeBookingSiteController extends Controller
{
    public function linkCompany(Request $request, int $tenantId): JsonResponse
    {
        $admin = Auth::guard('admin')->user();
        if ($admin === null || $admin->role_id !== null) {
            Log::warning('native_booking.tenant_link.denied', ['admin_id' => optional($admin)->id, 'tenant_id' => $tenantId]);
            abort(403);
        }
        $tenant = DB::table('titan_business_tenants')->where('id', $tenantId)->first();
        abort_if($tenant === null, 404);
        $org = $request->input('central_organisation_id');
        if ($org !== null) {
            $org = is_string($org) ? strtolower(trim($org)) : '';
            if (!NativeBookingEngine::isUuid($org)) {
                return response()->json(['error' => 'invalid_request', 'message' => 'central_organisation_id must be a Central company UUID, or null to unlink'], 422);
            }
            $taken = DB::table('titan_business_tenants')->where('central_organisation_id', $org)->where('id', '!=', $tenantId)->exists();
            if ($taken) {
                return response()->json(['error' => 'conflict', 'message' => 'That Central company is already linked to another business'], 409);
            }
        }
        DB::table('titan_business_tenants')->where('id', $tenantId)->update(['central_organisation_id' => $org, 'updated_at' => now()]);
        if ($org === null) {
            DB::table('booking_native_sites')->where('tenant_id', $tenantId)->update(['enabled' => false, 'updated_at' => now()]);
        }
        Log::info('native_booking.tenant_link.'.($org === null ? 'removed' : 'set'), ['admin_id' => $admin->id, 'tenant_id' => $tenantId, 'company_id' => $org]);
        return response()->json(['tenant_id' => $tenantId, 'central_organisation_id' => $org]);
    }

    public function setSite(Request $request, int $tenantId, int $siteId): JsonResponse
    {
        TenantAccess::require($tenantId, 'owner');
        $site = DB::table('titan_sites')->where('id', $siteId)->where('tenant_id', $tenantId)->first();
        abort_if($site === null, 404);
        $enabled = $request->input('enabled');
        if (!is_bool($enabled)) {
            return response()->json(['error' => 'invalid_request', 'message' => 'enabled must be true or false'], 422);
        }
        try {
            $host = PublicHost::normalize((string) $request->input('hostname', ''));
        } catch (\Throwable $e) {
            return response()->json(['error' => 'invalid_request', 'message' => 'hostname is not a valid domain'], 422);
        }
        if ($enabled) {
            $domainOk = DB::table('titan_site_domains')->where('hostname', $host)->where('tenant_id', $tenantId)
                ->where('target_type', 'site')->where('target_id', $siteId)
                ->whereNotNull('verified_at')->whereNotNull('activated_at')->exists();
            if (!$domainOk) {
                return response()->json(['error' => 'domain_not_ready', 'message' => 'Verify and activate this hostname for the site first'], 422);
            }
            $linked = DB::table('titan_business_tenants')->where('id', $tenantId)->whereNotNull('central_organisation_id')->exists();
            if (!$linked) {
                return response()->json(['error' => 'company_not_linked', 'message' => 'This business is not linked to a Central company yet'], 422);
            }
        }
        $other = DB::table('booking_native_sites')->where('hostname', $host)->where('site_id', '!=', $siteId)->exists();
        if ($other) {
            return response()->json(['error' => 'conflict', 'message' => 'That hostname already takes bookings for another site'], 409);
        }
        DB::table('booking_native_sites')->updateOrInsert(['site_id' => $siteId],
            ['tenant_id' => $tenantId, 'hostname' => $host, 'enabled' => $enabled, 'updated_at' => now(), 'created_at' => now()]);
        Log::info('native_booking.site.'.($enabled ? 'enabled' : 'disabled'), ['admin_id' => TenantAccess::adminId(), 'tenant_id' => $tenantId, 'site_id' => $siteId, 'hostname' => $host]);
        return response()->json(['site_id' => $siteId, 'hostname' => $host, 'enabled' => $enabled]);
    }
}
