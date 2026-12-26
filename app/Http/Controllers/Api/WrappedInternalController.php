<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Wrapped\CompanyWrappedTotalsService;
use App\Support\FeatureFlags;
use App\Support\RequestCompany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Yearly totals for the end-of-year Wrapped story, read by the back office.
 * Counts and country names only: no person, client, price or note leaves here.
 */
class WrappedInternalController extends Controller
{
    private const FIRST_YEAR = 2024;

    public function __construct(private CompanyWrappedTotalsService $totals) {}

    public function company(Request $request, string $year): JsonResponse
    {
        // The route group also lets a signed-in browser through. This endpoint
        // is for the back office's token only, so the token's company is required.
        $companyId = (int) $request->attributes->get(RequestCompany::TOKEN_COMPANY_ATTRIBUTE);

        if ($companyId === 0 || ! FeatureFlags::enabled('crm.wrapped')) {
            abort(404);
        }

        if (! ctype_digit($year) || (int) $year < self::FIRST_YEAR || (int) $year > (int) now()->format('Y')) {
            return response()->json(['status' => 'error', 'message' => 'The year is not available.'], 422);
        }

        // The last day to count, that day included. Left out: the whole year.
        $through = $request->query('through', "{$year}-12-31");

        if (! $this->isDayIn($year, $through)) {
            return response()->json(['status' => 'error', 'message' => 'The last day must be a date in that year.'], 422);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->totals->forYear($companyId, (int) $year, $through),
        ]);
    }

    private function isDayIn(string $year, mixed $day): bool
    {
        return is_string($day)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $part) === 1
            && $part[1] === $year
            && checkdate((int) $part[2], (int) $part[3], (int) $year);
    }
}
