<?php
declare(strict_types=1);

namespace App\Booking\Native;

use App\Booking\Public\PublicHost;
use Illuminate\Support\Facades\DB;

/**
 * Which Central company a public website books for. The answer comes only from this chain:
 * the request's hostname is a verified, active domain of a site; that site has native booking
 * switched on for that same hostname; and the site's business tenant is active and linked to a
 * Central company. Anything else means no public booking on this host.
 */
final class NativePublicSite
{
    /** True when this request's host books natively for this very site. */
    public static function enabledForSite(int $siteId, string $host): bool
    {
        try {
            $normal = PublicHost::normalize($host);
        } catch (\Throwable $e) {
            return false;
        }
        return self::companyForHost($normal) !== null
            && DB::table('booking_native_sites')->where('hostname', $normal)->where('site_id', $siteId)->where('enabled', true)->exists();
    }

    public static function companyForHost(string $host): ?string
    {
        try {
            $host = PublicHost::normalize($host);
        } catch (\Throwable $e) {
            return null;
        }
        $rows = DB::table('booking_native_sites as n')
            ->join('titan_sites as s', 's.id', '=', 'n.site_id')
            ->join('titan_site_domains as d', static function ($j): void {
                $j->on('d.hostname', '=', 'n.hostname')->on('d.tenant_id', '=', 'n.tenant_id')
                    ->on('d.target_id', '=', 'n.site_id')->where('d.target_type', '=', 'site');
            })
            ->join('titan_business_tenants as t', 't.id', '=', 'n.tenant_id')
            ->where('n.hostname', $host)->where('n.enabled', true)
            ->whereColumn('s.tenant_id', 'n.tenant_id')
            ->whereNotNull('d.verified_at')->whereNotNull('d.activated_at')
            ->where('t.status', 'active')->whereNotNull('t.central_organisation_id')
            ->limit(2)->pluck('t.central_organisation_id');
        if (count($rows) !== 1) {
            return null;
        }
        $company = strtolower((string) $rows[0]);
        return NativeBookingEngine::isUuid($company) ? $company : null;
    }
}
