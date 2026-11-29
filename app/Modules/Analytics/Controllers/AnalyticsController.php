<?php

namespace App\Modules\Analytics\Controllers;

use App\Core\Http\Controllers\BaseController;
use App\Models\Vehicle;
use App\Modules\Analytics\Services\FinanceAnalyticsService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnalyticsController extends BaseController
{
    public function __construct(protected FinanceAnalyticsService $service) {}

    /**
     * @OA\Get(path="/analytics/overview", summary="Tableau de bord financier : trésorerie, activité, dépenses, rentabilité", tags={"Analytics"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="from", in="query", @OA\Schema(type="string", format="date")),
     *   @OA\Parameter(name="to", in="query", @OA\Schema(type="string", format="date")),
     *   @OA\Parameter(name="agency_id", in="query", @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function overview(Request $request): JsonResponse
    {
        [$from, $to, $agencyId] = $this->filters($request);
        return $this->success($this->service->overview($from, $to, $agencyId));
    }

    /**
     * @OA\Get(path="/analytics/fleet", summary="Rentabilité de chaque véhicule", tags={"Analytics"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="from", in="query", @OA\Schema(type="string", format="date")),
     *   @OA\Parameter(name="to", in="query", @OA\Schema(type="string", format="date")),
     *   @OA\Parameter(name="agency_id", in="query", @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function fleet(Request $request): JsonResponse
    {
        [$from, $to, $agencyId] = $this->filters($request);
        return $this->success($this->service->fleet($from, $to, $agencyId));
    }

    /**
     * @OA\Get(path="/analytics/vehicles/{id}", summary="Bilan financier d'un véhicule", tags={"Analytics"}, security={{"bearerAuth":{}}},
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string")),
     *   @OA\Response(response=200, description="Success")
     * )
     */
    public function vehicle(string $id): JsonResponse
    {
        return $this->success($this->service->vehicle(Vehicle::findOrFail($id)));
    }

    /** Period (default: since January 1st) and optional agency. */
    private function filters(Request $request): array
    {
        $request->validate([
            'from'      => 'nullable|date',
            'to'        => 'nullable|date|after_or_equal:from',
            'agency_id' => 'nullable|uuid|exists:agencies,id',
        ]);

        $to = $request->filled('to') ? CarbonImmutable::parse($request->input('to'))->endOfDay() : CarbonImmutable::today()->endOfDay();
        $from = $request->filled('from') ? CarbonImmutable::parse($request->input('from'))->startOfDay() : $to->startOfYear();

        return [$from, $to, $request->input('agency_id')];
    }
}
