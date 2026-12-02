<?php

namespace App\Http\Controllers;

use App\Http\Requests\DashboardFilterRequest;
use App\Services\PerformanceOverviewService;
use App\Services\SelloutQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class PerformanceOverviewController extends Controller
{
    private const ALLOWED_SECTIONS = ['selling_out', 'selling_in', 'stock'];

    private PerformanceOverviewService $overview;
    private SelloutQueryService $selloutQuery;

    public function __construct(
        PerformanceOverviewService $overview,
        SelloutQueryService $selloutQuery
    ) {
        $this->middleware(['auth', 'permission:view-performance-overview']);
        $this->overview = $overview;
        $this->selloutQuery = $selloutQuery;
    }

    /**
     * Tampilkan halaman Performance Overview khusus role Management KP.
     */
    public function index(): View
    {
        return view('page.dashboard.performance_overview', [
            'selectedMonth' => now()->month,
            'selectedYear'  => now()->year,
        ]);
    }

    /**
     * Endpoint JSON Performance Overview (mendukung parameter section agar section bisa dimuat paralel).
     */
    public function data(DashboardFilterRequest $request): JsonResponse
    {
        $requestedSection = trim((string) $request->input('section', ''));
        $section = in_array($requestedSection, self::ALLOWED_SECTIONS, true) ? $requestedSection : '';
        $prefix = $section !== '' ? 'po_' . $section : 'performance_overview';

        $cacheKey = $this->selloutQuery->cacheKey(
            $prefix,
            $request,
            $request->tahun() . '-' . $request->bulan()
        );

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return response()->json($cached);
        }

        $payload = $section !== ''
            ? $this->overview->getSectionData($request, $section)
            : $this->overview->getOverviewData($request);

        // Jangan simpan response fallback saat DB EIS bermasalah agar retry berikutnya langsung mencoba ulang.
        if (empty($payload['selling_in']['error'])) {
            Cache::put($cacheKey, $payload, $this->selloutQuery->cacheTtl());
        }

        return response()->json($payload);
    }
}

