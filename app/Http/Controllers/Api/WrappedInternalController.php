<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Wrapped\ClientWrappedTotalsService;
use App\Services\Wrapped\CompanyWrappedTotalsService;
use App\Services\Wrapped\TeamWrappedTotalsService;
use App\Services\Wrapped\WrappedCountFailed;
use App\Support\FeatureFlags;
use App\Support\RequestCompany;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Yearly totals for the end-of-year Wrapped stories, read by the backend.
 * Counts, country names and record ids only: no name, contact detail, price or
 * note leaves here.
 */
class WrappedInternalController extends Controller
{
    private const FIRST_YEAR = 2024;

    public function __construct(
        private CompanyWrappedTotalsService $totals,
        private TeamWrappedTotalsService $teamTotals,
        private ClientWrappedTotalsService $clientTotals,
    ) {}

    public function company(Request $request, string $year): JsonResponse
    {
        return $this->respond($request, $year, $this->totals->forYear(...));
    }

    /** Each CRM user's own counts, by user id. */
    public function people(Request $request, string $year): JsonResponse
    {
        return $this->respond($request, $year, $this->teamTotals->people(...));
    }

    /** The year's new leads with what is known of where they came from. */
    public function leadOrigins(Request $request, string $year): JsonResponse
    {
        return $this->respond($request, $year, $this->teamTotals->leadOrigins(...));
    }

    /** Each client's own counts and dates, by lead id. */
    public function clients(Request $request, string $year): JsonResponse
    {
        return $this->respond($request, $year, $this->clientTotals->forClients(...));
    }

    /** @param  Closure(int, int, string): array<string, mixed>  $totals */
    private function respond(Request $request, string $year, Closure $totals): JsonResponse
    {
        // The route group also lets a signed-in browser through. This endpoint
        // is for the backend's token only, so the token's company is required.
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

        try {
            return response()->json([
                'status' => 'success',
                'data' => $totals($companyId, (int) $year, $through),
            ]);
        } catch (WrappedCountFailed $e) {
            report($e);

            // The part and the code tell the backend's reader where to look; the query itself stays in our log.
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'failedParts' => [['part' => $e->part, 'code' => WrappedCountFailed::codeOf($e->getPrevious())]],
            ], 500);
        }
    }

    private function isDayIn(string $year, mixed $day): bool
    {
        return is_string($day)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $part) === 1
            && $part[1] === $year
            && checkdate((int) $part[2], (int) $part[3], (int) $year);
    }
}
