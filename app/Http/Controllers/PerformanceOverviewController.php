<?php

namespace App\Http\Controllers;

use App\Http\Requests\DashboardFilterRequest;
use App\Services\CoverageAccessService;
use App\Services\PerformanceOverviewService;
use App\Services\SelloutQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class PerformanceOverviewController extends Controller
{
    private PerformanceOverviewService $overview;
    private SelloutQueryService $selloutQuery;

    public function __construct(
        PerformanceOverviewService $overview,
        SelloutQueryService $selloutQuery
    ) {
        $this->middleware(['auth', 'role:' . implode('|', CoverageAccessService::MANAGEMENT_KP_ROLE_NAMES)]);
        $this->overview = $overview;
        $this->selloutQuery = $selloutQuery;
    }

    /**
     * Tampilkan halaman Performance Overview khusus role Management KP.
     */
    public function index(): View
    {
        return view('page.dashboard.performance_overview', [
            'pilars' => ['ETHIPROM', 'ETHICOM', 'OGB', 'OTC'],
            'months' => collect(range(1, 12))
                ->mapWithKeys(fn($m) => [$m => date('F', mktime(0, 0, 0, $m, 1))])
                ->toArray(),
            'years'         => range(now()->year, now()->year - 3),
            'selectedMonth' => now()->month,
            'selectedYear'  => now()->year,
        ]);
    }

    /**
     * Endpoint JSON terpadu untuk Selling Out, Selling In, dan Stock GPJ-Cabang.
     */
    public function data(DashboardFilterRequest $request): JsonResponse
    {
        $cacheKey = $this->selloutQuery->cacheKey(
            'performance_overview',
            $request,
            $request->tahun() . '-' . $request->bulan()
        );

        $payload = Cache::remember($cacheKey, $this->selloutQuery->cacheTtl(), function () use ($request) {
            return $this->overview->getOverviewData($request);
        });

        return response()->json($payload);
    }
}

