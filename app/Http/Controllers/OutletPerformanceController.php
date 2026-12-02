<?php

namespace App\Http\Controllers;

use App\Services\CoverageAccessService;
use App\Services\SelloutQueryService;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class OutletPerformanceController extends Controller
{
    private const CONN_DWH = 'db_dwh';
    private const SUMMARY_TABLE = 'crm_sellout_summary';
    private const OUTLET_KEY_EXPR = "COALESCE(NULLIF(so.id_konversi, ''), so.id_outlet)";
    private const SEGMENT_EXPR = "COALESCE(NULLIF(TRIM(so.segment_mi), ''), 'LAINNYA')";

    private SelloutQueryService $sellout;
    private CoverageAccessService $coverageAccess;

    public function __construct(SelloutQueryService $sellout, ?CoverageAccessService $coverageAccess = null)
    {
        $this->sellout = $sellout;
        $this->coverageAccess = $coverageAccess ?: app(CoverageAccessService::class);
    }

    /**
     * Tampilkan halaman utama Monitoring Outlet Transaksi (YTD).
     */
    public function index()
    {
        $user = Auth::user();
        $isPm = ($user && $user->hasRole('Product Manager'));
        $cacheKey = 'outlet_monitoring_options_v4_' . SelloutQueryService::cacheVersion('options') . '_' . $this->resolveUserScopeKey();

        $filterOptions = Cache::remember($cacheKey, 86400, function () use ($user) {
            $dwh = DB::connection(self::CONN_DWH);

            $distributors = ['KFTD', 'AAM', 'METD'];
            $dashboardOpts = $this->sellout->getDashboardFilterOptions($user);
            $defaultRegions = [
                ['value' => '1', 'label' => 'R1'],
                ['value' => '2', 'label' => 'R2'],
                ['value' => '3', 'label' => 'R3'],
                ['value' => '4', 'label' => 'R4'],
                ['value' => 'CMA BARAT', 'label' => 'CMA BARAT'],
                ['value' => 'CMA TIMUR', 'label' => 'CMA TIMUR'],
                ['value' => 'OTC BARAT', 'label' => 'OTC BARAT'],
                ['value' => 'OTC TIMUR', 'label' => 'OTC TIMUR'],
                ['value' => 'MODERN CHANNEL', 'label' => 'MODERN CHANNEL'],
            ];
            $regions = !empty($dashboardOpts['regions']) ? $dashboardOpts['regions'] : $defaultRegions;
            $divisis = !empty($dashboardOpts['divisis']) ? $dashboardOpts['divisis'] : ['REGULER', 'CMA'];
            $products = $dashboardOpts['products'] ?? [];

            // Ambil kota dan segment dari tabel master (hindari scan crm_sellout_summary saat load halaman)
            $custRows = $dwh->table('crm_mst_cust')
                ->select(['kota', 'segment'])
                ->distinct()
                ->get();

            $kotaSet = [];
            $segmentSet = [];
            foreach ($custRows as $row) {
                $kota = trim((string) ($row->kota ?? ''));
                $seg = trim((string) ($row->segment ?? ''));
                if ($kota !== '') {
                    $kotaSet[$kota] = true;
                }
                if ($seg !== '') {
                    $segmentSet[$seg] = true;
                }
            }

            if (Schema::connection(self::CONN_DWH)->hasTable('mst_segment')) {
                $mstSegs = $dwh->table('mst_segment')
                    ->whereNotNull('segment_mi')
                    ->where('segment_mi', '!=', '')
                    ->distinct()
                    ->pluck('segment_mi');

                foreach ($mstSegs as $seg) {
                    $trimmed = trim((string) $seg);
                    if ($trimmed !== '') {
                        $segmentSet[$trimmed] = true;
                    }
                }
            }

            $kotas = array_keys($kotaSet);
            $segments = array_keys($segmentSet);
            sort($kotas);
            sort($segments);

            return [
                'distributors' => $distributors,
                'divisis'      => $divisis,
                'segments'     => $segments,
                'regions'      => $regions,
                'kotas'        => $kotas,
                'products'     => $products,
            ];
        });

        return view('page.outlet.history', [
            'filterOptions' => $filterOptions,
            'isPm'          => $isPm,
        ]);
    }

    /**
     * Endpoint ringkasan data (mendukung ?part=trend|distributor|curr|prev agar tiap widget tampil paralel).
     */
    public function summary(Request $request)
    {
        $part = trim((string) $request->query('part', ''));
        $cleanFilters = $this->extractCleanFilters($request);
        $filterHash = SelloutQueryService::cacheVersion('sellout') . '_' . md5(json_encode($cleanFilters));
        $needsCustJoin = !empty($cleanFilters['kota']);

        $now = Carbon::now();
        $currentYear = (int) $now->year;
        $prevYear = $currentYear - 1;
        $prevStart = "{$prevYear}-01-01 00:00:00";
        $prevEnd = "{$prevYear}-12-31 23:59:59";
        $currStart = "{$currentYear}-01-01 00:00:00";
        $currEnd = "{$currentYear}-12-31 23:59:59";

        if ($part === 'trend') {
            return response()->json([
                'trend' => $this->cachedTrendData($cleanFilters, $filterHash, $now, $currStart, $currEnd, $needsCustJoin),
            ]);
        }

        if ($part === 'distributor') {
            return response()->json([
                'distributor' => $this->cachedDistributorData($cleanFilters, $filterHash, $currStart, $currEnd, $needsCustJoin),
            ]);
        }

        if ($part === 'curr') {
            $currStats = $this->cachedYearSegmentStats('curr', $cleanFilters, $filterHash, $currStart, $currEnd, $needsCustJoin);

            return response()->json([
                'cards_curr' => [
                    'otr_2026'  => $currStats['total_otr'],
                    'real_2026' => $currStats['total_real'],
                ],
                'segment_chart' => $this->buildTopSegmentChart($currStats['by_segment']),
                'by_segment'    => $currStats['by_segment'],
            ]);
        }

        if ($part === 'prev') {
            $prevStats = $this->cachedYearSegmentStats('prev', $cleanFilters, $filterHash, $prevStart, $prevEnd, $needsCustJoin);

            return response()->json([
                'otr_2025'   => $prevStats['total_otr'],
                'real_2025'  => $prevStats['total_real'],
                'by_segment' => $prevStats['by_segment'],
            ]);
        }

        $prevStats = $this->cachedYearSegmentStats('prev', $cleanFilters, $filterHash, $prevStart, $prevEnd, $needsCustJoin);
        $currStats = $this->cachedYearSegmentStats('curr', $cleanFilters, $filterHash, $currStart, $currEnd, $needsCustJoin);
        $tableData = $this->buildSegmentTableAndGrowth($currStats, $prevStats);

        return response()->json([
            'cards'         => $tableData['cards'],
            'trend'         => $this->cachedTrendData($cleanFilters, $filterHash, $now, $currStart, $currEnd, $needsCustJoin),
            'distributor'   => $this->cachedDistributorData($cleanFilters, $filterHash, $currStart, $currEnd, $needsCustJoin),
            'segment_chart' => $this->buildTopSegmentChart($currStats['by_segment']),
            'segment_table' => $tableData['segment_table'],
        ]);
    }

    private function cachedTrendData(array $cleanFilters, string $filterHash, Carbon $now, string $currStart, string $currEnd, bool $needsCustJoin): array
    {
        return Cache::remember('outlet_monitoring_trend_v2_' . $filterHash, 1800, function () use ($cleanFilters, $now, $currStart, $currEnd, $needsCustJoin) {
            $timeSeriesRows = $this->newSummaryBaseQuery($cleanFilters, $needsCustJoin)
                ->whereBetween('so.tgl_faktur', [$currStart, $currEnd])
                ->selectRaw("
                    MONTH(so.tgl_faktur) as mo,
                    COUNT(DISTINCT " . self::OUTLET_KEY_EXPR . ") as otr_count
                ")
                ->groupByRaw("MONTH(so.tgl_faktur)")
                ->orderByRaw("MONTH(so.tgl_faktur)")
                ->get()
                ->keyBy('mo');

            $monthNames = [
                1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
                5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
                9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
            ];

            $maxMonth = (int) ($timeSeriesRows->keys()->max() ?: $now->month);
            $trendLabels = [];
            $trendValues = [];
            for ($m = 1; $m <= $maxMonth; $m++) {
                $trendLabels[] = $monthNames[$m];
                $trendValues[] = isset($timeSeriesRows[$m]) ? (int) $timeSeriesRows[$m]->otr_count : 0;
            }

            return [
                'labels' => $trendLabels,
                'series' => $trendValues,
            ];
        });
    }

    private function cachedDistributorData(array $cleanFilters, string $filterHash, string $currStart, string $currEnd, bool $needsCustJoin): array
    {
        return Cache::remember('outlet_monitoring_dist_v2_' . $filterHash, 1800, function () use ($cleanFilters, $currStart, $currEnd, $needsCustJoin) {
            $distRows = $this->newSummaryBaseQuery($cleanFilters, $needsCustJoin)
                ->whereBetween('so.tgl_faktur', [$currStart, $currEnd])
                ->selectRaw("
                    COALESCE(NULLIF(so.dist, ''), 'LAINNYA') as dist,
                    COUNT(DISTINCT " . self::OUTLET_KEY_EXPR . ") as otr_count
                ")
                ->groupBy('so.dist')
                ->orderByDesc('otr_count')
                ->get();

            $distLabels = [];
            $distSeries = [];
            foreach ($distRows as $dr) {
                $distLabels[] = (string) $dr->dist;
                $distSeries[] = (int) $dr->otr_count;
            }

            return [
                'labels' => $distLabels,
                'series' => $distSeries,
            ];
        });
    }

    private function cachedYearSegmentStats(string $tag, array $cleanFilters, string $filterHash, string $start, string $end, bool $needsCustJoin): array
    {
        return Cache::remember("outlet_monitoring_{$tag}_v2_{$filterHash}", 1800, function () use ($cleanFilters, $start, $end, $needsCustJoin) {
            return $this->fetchYearSegmentStats($cleanFilters, $start, $end, $needsCustJoin);
        });
    }

    private function buildTopSegmentChart(array $bySegment): array
    {
        $items = [];
        foreach ($bySegment as $seg => $vals) {
            $items[] = ['segment' => (string) $seg, 'otr' => (int) ($vals['otr'] ?? 0)];
        }
        usort($items, fn($a, $b) => $b['otr'] <=> $a['otr']);
        $items = array_slice($items, 0, 10);

        return [
            'labels' => array_column($items, 'segment'),
            'series' => array_column($items, 'otr'),
        ];
    }

    private function buildSegmentTableAndGrowth(array $currStats, array $prevStats): array
    {
        $allSegments = array_unique(array_merge(
            array_keys($prevStats['by_segment']),
            array_keys($currStats['by_segment'])
        ));

        $matrix = [];
        $sumOtr2025 = 0;
        $sumOtr2026 = 0;

        foreach ($allSegments as $seg) {
            $o25 = $prevStats['by_segment'][$seg]['otr'] ?? 0;
            $o26 = $currStats['by_segment'][$seg]['otr'] ?? 0;
            $r25 = $prevStats['by_segment'][$seg]['real'] ?? 0.0;
            $r26 = $currStats['by_segment'][$seg]['real'] ?? 0.0;

            $matrix[] = [
                'segment'     => $seg,
                'otr_2025'    => $o25,
                'otr_2026'    => $o26,
                'growth_otr'  => $o25 > 0 ? round((($o26 - $o25) / $o25) * 100, 2) : 0,
                'real_2025'   => $r25,
                'real_2026'   => $r26,
                'growth_real' => $r25 > 0 ? round((($r26 - $r25) / $r25) * 100, 2) : 0,
            ];

            $sumOtr2025 += $o25;
            $sumOtr2026 += $o26;
        }

        usort($matrix, fn($a, $b) => $b['real_2026'] <=> $a['real_2026']);

        $otr2025 = $prevStats['total_otr'];
        $otr2026 = $currStats['total_otr'];
        $real2025 = $prevStats['total_real'];
        $real2026 = $currStats['total_real'];

        $growthOtr = $otr2025 > 0 ? round((($otr2026 - $otr2025) / $otr2025) * 100, 2) : 0;
        $growthReal = $real2025 > 0 ? round((($real2026 - $real2025) / $real2025) * 100, 2) : 0;
        $totalGrowthOtr = $sumOtr2025 > 0 ? round((($sumOtr2026 - $sumOtr2025) / $sumOtr2025) * 100, 2) : 0;

        return [
            'cards' => [
                'otr_2026'    => $otr2026,
                'otr_2025'    => $otr2025,
                'growth_otr'  => $growthOtr,
                'real_2026'   => $real2026,
                'real_2025'   => $real2025,
                'growth_real' => $growthReal,
            ],
            'segment_table' => [
                'rows'  => $matrix,
                'total' => [
                    'segment'     => 'Total',
                    'otr_2025'    => $sumOtr2025,
                    'otr_2026'    => $sumOtr2026,
                    'growth_otr'  => $totalGrowthOtr,
                    'real_2025'   => $real2025,
                    'real_2026'   => $real2026,
                    'growth_real' => $growthReal,
                ],
            ],
        ];
    }

    /**
     * Endpoint DataTables untuk Tabel Class Outlet (Existing / NO / LO).
     * Satu scan rolling YTD dikelompokkan per ID outlet unik agar bebas tabrakan nama.
     */
    public function classData(Request $request)
    {
        $classFilter = trim((string) $request->input('class_filter', 'Existing'));
        if (!in_array($classFilter, ['Existing', 'NO', 'LO'], true)) {
            $classFilter = 'Existing';
        }

        $cleanFilters = $this->extractCleanFilters($request);
        $cacheKey = 'outlet_monitoring_classed_v2_' . SelloutQueryService::cacheVersion('sellout') . '_' . md5(json_encode($cleanFilters));

        $allClassed = Cache::remember($cacheKey, 1800, function () use ($cleanFilters) {
            $needsCustJoin = !empty($cleanFilters['kota']);
            $nameExpr = $needsCustJoin
                ? "COALESCE(NULLIF(so.nama_outlet, ''), NULLIF(c.nama_outlet, ''), so.id_outlet)"
                : "COALESCE(NULLIF(so.nama_outlet, ''), so.id_outlet)";

            $now = Carbon::now();
            $currMonthStart = $now->copy()->startOfMonth()->toDateTimeString();
            $windowStart = $now->copy()->subMonthsNoOverflow(3)->startOfMonth();
            $past3End = $now->copy()->startOfMonth()->subSecond()->toDateTimeString();
            $yearStart = $now->copy()->startOfYear();
            // Pastikan jendela 3 bulan tetap utuh pada Jan-Mar agar pembeli ulang tidak ditandai NO
            $scanStart = ($windowStart->lt($yearStart) ? $windowStart : $yearStart)->toDateTimeString();
            $scanEnd = $now->copy()->endOfMonth()->toDateTimeString();

            $rows = $this->newSummaryBaseQuery($cleanFilters, $needsCustJoin)
                ->whereBetween('so.tgl_faktur', [$scanStart, $scanEnd])
                ->selectRaw("
                    " . self::OUTLET_KEY_EXPR . " as outlet_key,
                    MAX({$nameExpr}) as outlet_name,
                    MAX(CASE WHEN so.tgl_faktur >= ? THEN 1 ELSE 0 END) as has_current,
                    MAX(CASE WHEN so.tgl_faktur BETWEEN ? AND ? THEN 1 ELSE 0 END) as has_past3
                ", [$currMonthStart, $windowStart->toDateTimeString(), $past3End])
                ->groupByRaw(self::OUTLET_KEY_EXPR)
                ->get();

            $classified = [
                'Existing' => [],
                'NO'       => [],
                'LO'       => [],
            ];

            foreach ($rows as $r) {
                $name = (string) $r->outlet_name;
                $hasCurrent = (int) $r->has_current > 0;
                $hasPast3 = (int) $r->has_past3 > 0;

                if ($hasCurrent && !$hasPast3) {
                    $classified['NO'][] = ['outlet_name' => $name, 'class_outlet' => 'NO'];
                } elseif ($hasCurrent || $hasPast3) {
                    $classified['Existing'][] = ['outlet_name' => $name, 'class_outlet' => 'Existing'];
                } else {
                    $classified['LO'][] = ['outlet_name' => $name, 'class_outlet' => 'LO'];
                }
            }

            return $classified;
        });

        $dataset = collect($allClassed[$classFilter] ?? []);

        // Filter pencarian teks DataTables
        $search = trim((string) data_get($request->input('search'), 'value', ''));
        if ($search !== '') {
            $lowerSearch = strtolower($search);
            $dataset = $dataset->filter(function ($item) use ($lowerSearch) {
                return strpos(strtolower($item['outlet_name']), $lowerSearch) !== false;
            });
        }

        $recordsTotal = count($allClassed[$classFilter] ?? []);
        $recordsFiltered = $dataset->count();

        $start = (int) $request->input('start', 0);
        $length = (int) $request->input('length', 10);
        if ($length < 0) {
            $length = 10;
        }

        $paged = $dataset->slice($start, $length)->values();

        return response()->json([
            'draw'            => (int) $request->input('draw', 1),
            'recordsTotal'    => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data'            => $paged,
        ]);
    }

    /**
     * Hitung OTR & realisasi per segment + total OTR unik setahun dalam satu scan (WITH ROLLUP).
     */
    private function fetchYearSegmentStats(array $cleanFilters, string $start, string $end, bool $joinCust): array
    {
        $rows = $this->newSummaryBaseQuery($cleanFilters, $joinCust)
            ->whereBetween('so.tgl_faktur', [$start, $end])
            ->selectRaw("
                " . self::SEGMENT_EXPR . " as segment,
                COUNT(DISTINCT " . self::OUTLET_KEY_EXPR . ") as otr_count,
                SUM(so.netto) as real_total
            ")
            ->groupByRaw(self::SEGMENT_EXPR . " WITH ROLLUP")
            ->get();

        $bySegment = [];
        $totalOtr = 0;
        $totalReal = 0.0;

        foreach ($rows as $row) {
            if ($row->segment === null) {
                $totalOtr = (int) $row->otr_count;
                $totalReal = (float) $row->real_total;
                continue;
            }

            $seg = (string) $row->segment;
            $bySegment[$seg] = [
                'otr'  => (int) $row->otr_count,
                'real' => (float) $row->real_total,
            ];
        }

        return [
            'by_segment' => $bySegment,
            'total_otr'  => $totalOtr,
            'total_real' => $totalReal,
        ];
    }

    /**
     * Normalisasi parameter filter aktif + scope akses user untuk kunci cache yang terisolasi.
     */
    private function extractCleanFilters(Request $request): array
    {
        $raw = [
            'dist'     => $request->input('distributor'),
            'divisi'   => $request->input('divisi'),
            'segment'  => $request->input('segment'),
            'region'   => $request->input('region'),
            'kota'     => $request->input('kota'),
            'product'  => $request->input('product'),
        ];

        $filters = [];
        foreach ($raw as $key => $val) {
            $items = array_values(array_unique(array_filter((array) $val, function ($item) {
                return $item !== null && $item !== '' && strcasecmp((string) $item, 'all') !== 0;
            })));
            if (!empty($items)) {
                sort($items);
                $filters[$key] = $items;
            }
        }

        $filters['scope'] = $this->resolveUserScopeKey();

        $simCov = session('simulated_coverage_id');
        if ($simCov !== null && $simCov !== '') {
            $filters['sim_cov'] = (string) $simCov;
        }

        $simRole = session('simulated_role');
        if ($simRole !== null && $simRole !== '') {
            $filters['sim_role'] = (string) $simRole;
        }

        return $filters;
    }

    /**
     * Hasilkan identitas scope unik per role/coverage agar cache tidak bocor antar user.
     */
    private function resolveUserScopeKey(): string
    {
        $user = Auth::user();
        if (!$user) {
            return 'guest';
        }

        if ($this->coverageAccess->isGlobalAccessUser($user)) {
            return 'global';
        }

        $roots = $this->coverageAccess->rootCoverages($user);
        sort($roots);
        $prefix = $user->hasRole('Product Manager') ? 'pm:' : 'cov:';

        return $prefix . md5(implode(',', $roots));
    }

    /**
     * Bangun base query crm_sellout_summary beserta join opsional, filter ter-normalisasi, dan role scoping.
     */
    private function newSummaryBaseQuery(array $cleanFilters, bool $joinCust = false): Builder
    {
        $query = DB::connection(self::CONN_DWH)->table(self::SUMMARY_TABLE . ' as so');

        if ($joinCust) {
            $query->join('crm_mst_cust as c', 'so.id_konversi', '=', 'c.id_konversi');
        }

        $columnMap = [
            'dist'    => 'so.dist',
            'divisi'  => 'so.divisi',
            'segment' => 'so.segment_mi',
            'product' => 'so.code_prod_ph',
        ];
        foreach ($columnMap as $filterKey => $column) {
            if (!empty($cleanFilters[$filterKey])) {
                $query->whereIn($column, $cleanFilters[$filterKey]);
            }
        }

        if (!empty($cleanFilters['region'])) {
            $expanded = $this->sellout->expandRegionValues($cleanFilters['region']);
            if (!empty($expanded)) {
                $query->whereIn('so.regional', $expanded);
            }
        }

        if (!empty($cleanFilters['kota'])) {
            $query->whereIn('c.kota', $cleanFilters['kota']);
        }

        $user = Auth::user();
        if ($user && !$this->coverageAccess->isGlobalAccessUser($user)) {
            if ($user->hasRole('Product Manager')) {
                $pmIds = $this->coverageAccess->rootCoverages($user);
                if (!empty($pmIds)) {
                    $pmProducts = $this->sellout->productCodesForCoverages($pmIds);
                    $query->whereIn('so.code_prod_ph', !empty($pmProducts) ? $pmProducts : ['__no_match__']);
                }
            } else {
                // Scope melalui crm_mst_cust_cov karena crm_sellout_summary tidak punya kolom coverage_id
                $query->whereExists(function ($exists) use ($user) {
                    $exists->select(DB::raw(1))
                        ->from('crm_mst_cust_cov as mo')
                        ->whereColumn('mo.id_konversi', 'so.id_konversi')
                        ->where('mo.id_konversi', '!=', '')
                        ->whereNull('mo.deleted_at')
                        ->whereRaw("(so.pilar_sub = mo.pilar OR (mo.pilar = 'ETHICAL' AND so.pilar_sub IN ('ETHICOM', 'ETHIPROM')))");

                    $this->coverageAccess->applyScope($exists, 'mo.id_coverage', $user);
                });
            }
        }

        return $query;
    }
}
