<?php
declare(strict_types=1);

namespace App\Booking\Native;

use App\Central\Session\CentralSessionStarter;
use Illuminate\Http\Request;

/**
 * The company a signed-in owner works for, taken only from the session that Titan Central opened
 * (its verified organisation claim). A session opened by local login has no company, so native
 * booking refuses it. Request input never chooses the company.
 */
final class CentralCompany
{
    public static function fromRequest(Request $request): ?string
    {
        if (!$request->hasSession()) {
            return null;
        }
        $central = $request->session()->get(CentralSessionStarter::SESSION_KEY);
        $org = is_array($central) ? ($central['organisation_id'] ?? null) : null;
        $org = is_string($org) ? strtolower($org) : null;
        if (!is_string($org) || !NativeBookingEngine::isUuid($org)) {
            return null;
        }
        return $org;
    }
}
