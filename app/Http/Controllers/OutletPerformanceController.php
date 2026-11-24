<?php

namespace App\Http\Controllers;

use App\Http\Requests\DashboardFilterRequest;
use App\Services\SelloutQueryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Yajra\DataTables\Facades\DataTables;

class OutletPerformanceController extends Controller
{
    private const CONN_DWH = 'db_dwh';
    private const SUMMARY_TABLE = 'crm_sellout_summary';

    private SelloutQueryService $sellout;

    public function __construct(SelloutQueryService $sellout)
    {
        $this->sellout = $sellout;
    }

    /**
     * Tampilkan halaman utama Monitoring Outlet Transaksi (YTD).
     */
    public function index()
    {
        $user = Auth::user();
        $isPm = ($user && $user->hasRole('Product Manager'));
        $pmCoverages = [];
        if ($isPm) {
            $user->loadMissing('coverages');
            $pmCov = $user->coverages->first();
            $pmId = $pmCov ? (string) $pmCov->id_coverage : null;
            if ($pmId) {
                $pmCoverages = [$pmId];
            }
        }

        $userId = $user ? (string) $user->id : 'guest';
        $cacheKey = 'outlet_monitoring_options_v3_' . ($isPm ? ('pm_' . md5(json_encode($pmCoverages))) : $userId);

        $filterOptions = Cache::remember($cacheKey, 86400, function () use ($user, $isPm, $pmCoverages) {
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

            // Query distinct divisi dan segment_mi sekaligus dari data 2026
            $combos = $dwh->select("
                SELECT DISTINCT 
                    NULLIF(TRIM(divisi), '') as divisi, 
                    NULLIF(TRIM(segment_mi), '') as segment_mi
                FROM " . self::SUMMARY_TABLE . " 
                WHERE tgl_faktur >= '2026-01-01'
            ");

            $divisis = [];
            $segments = [];
            foreach ($combos as $row) {
                if (!empty($row->divisi)) $divisis[$row->divisi] = true;
                if (!empty($row->segment_mi)) $segments[$row->segment_mi] = true;
            }
            ksort($divisis);
            ksort($segments);

            $kotas = $dwh->table('crm_mst_cust')
                ->whereNotNull('kota')
                ->where('kota', '!=', '')
                ->distinct()
                ->orderBy('kota')
                ->pluck('kota')
                ->toArray();

            $prodQuery = $dwh->table(self::SUMMARY_TABLE)
                ->select([
                    'code_prod_ph as value',
                    DB::raw("COALESCE(NULLIF(`desc`, ''), code_prod_ph) as label"),
                ])
                ->where('tgl_faktur', '>=', '2026-01-01')
                ->whereNotNull('code_prod_ph')
                ->where('code_prod_ph', '!=', '');

            if ($isPm && !empty($pmCoverages)) {
                $pmProds = $dwh->table('crm_mst_products')
                    ->whereIn('id_coverage', $pmCoverages)
                    ->whereNull('deleted_at')
                    ->pluck('pt_ph')
                    ->filter()
                    ->unique()
                    ->toArray();

                $prodQuery->whereIn('code_prod_ph', !empty($pmProds) ? $pmProds : ['__none__']);
            }

            $products = $prodQuery
                ->distinct()
                ->orderBy('label')
                ->get()
                ->toArray();

            return [
                'distributors' => $distributors,
                'divisis'      => array_keys($divisis),
                'segments'     => array_keys($segments),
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
     * Endpoint ringkasan data (KPI Cards, Time Series Chart, Donut Dist Chart, Bar Segment Chart, Tabel OTR).
     */
    public function summary(Request $request)
    {
        $cleanFilters = $this->extractCleanFilters($request);
        $cacheKey = 'outlet_monitoring_sum_' . md5(json_encode($cleanFilters));

        $result = Cache::remember($cacheKey, 1800, function () use ($request, $cleanFilters) {
            $currentYear = 2026;
            $prevYear = 2025;
            $prevStart = "{$prevYear}-01-01";
            $prevEnd = "{$prevYear}-12-31";
            $currStart = "{$currentYear}-01-01";
            $currEnd = "{$currentYear}-12-31";

            $needsCustJoin = !empty($cleanFilters['kota']);
            $dwh = DB::connection(self::CONN_DWH);

            // 1. Tabel OTR & Segment Breakdown (Gabungan: menghemat 1 full-table scan)
            $tableQuery = $dwh->table(self::SUMMARY_TABLE . ' as so')
                ->whereBetween('so.tgl_faktur', [$prevStart, $currEnd]);

            if ($needsCustJoin) {
                $tableQuery->leftJoin('crm_mst_cust as c', 'so.id_konversi', '=', 'c.id_konversi');
            }

            $this->applyFilterConditions($tableQuery, $request);

            $tableRows = $tableQuery
                ->selectRaw("
                    COALESCE(NULLIF(TRIM(so.segment_mi), ''), 'LAINNYA') as segment,
                    COUNT(DISTINCT CASE WHEN so.tgl_faktur BETWEEN ? AND ? THEN COALESCE(NULLIF(so.id_konversi, ''), so.id_outlet) END) as otr_2025,
                    COUNT(DISTINCT CASE WHEN so.tgl_faktur BETWEEN ? AND ? THEN COALESCE(NULLIF(so.id_konversi, ''), so.id_outlet) END) as otr_2026,
                    SUM(CASE WHEN so.tgl_faktur BETWEEN ? AND ? THEN so.netto ELSE 0 END) as real_2025,
                    SUM(CASE WHEN so.tgl_faktur BETWEEN ? AND ? THEN so.netto ELSE 0 END) as real_2026
                ", [$prevStart, $prevEnd, $currStart, $currEnd, $prevStart, $prevEnd, $currStart, $currEnd])
                ->groupBy(DB::raw("COALESCE(NULLIF(TRIM(so.segment_mi), ''), 'LAINNYA')"))
                ->orderByDesc('real_2026')
                ->get();

            $matrix = [];
            $sumOtr2025 = 0;
            $sumOtr2026 = 0;
            $sumReal2025 = 0;
            $sumReal2026 = 0;

            foreach ($tableRows as $row) {
                $o25 = (int) $row->otr_2025;
                $o26 = (int) $row->otr_2026;
                $r25 = (float) $row->real_2025;
                $r26 = (float) $row->real_2026;

                $gOtr = $o25 > 0 ? round((($o26 - $o25) / $o25) * 100, 2) : 0;
                $gReal = $r25 > 0 ? round((($r26 - $r25) / $r25) * 100, 2) : 0;

                $matrix[] = [
                    'segment'     => $row->segment,
                    'otr_2025'    => $o25,
                    'otr_2026'    => $o26,
                    'growth_otr'  => $gOtr,
                    'real_2025'   => $r25,
                    'real_2026'   => $r26,
                    'growth_real' => $gReal,
                ];

                $sumOtr2025 += $o25;
                $sumOtr2026 += $o26;
                $sumReal2025 += $r25;
                $sumReal2026 += $r26;
            }

            $totalGrowthOtr = $sumOtr2025 > 0 ? round((($sumOtr2026 - $sumOtr2025) / $sumOtr2025) * 100, 2) : 0;
            $totalGrowthReal = $sumReal2025 > 0 ? round((($sumReal2026 - $sumReal2025) / $sumReal2025) * 100, 2) : 0;

            // Bar Chart Segment diambil langsung dari $tableRows (Top 10 diurutkan berdasarkan OTR 2026)
            $topSegments = $tableRows->sortByDesc('otr_2026')->take(10);
            $segmentChartLabels = [];
            $segmentChartSeries = [];
            foreach ($topSegments as $ts) {
                $segmentChartLabels[] = (string) $ts->segment;
                $segmentChartSeries[] = (int) $ts->otr_2026;
            }

            // 2. Total OTR untuk KPI Cards (Optimasi split single-year count distinct: 2.5x lebih cepat dari conditional distinct)
            $kpiBaseQuery = $dwh->table(self::SUMMARY_TABLE . ' as so');
            if ($needsCustJoin) {
                $kpiBaseQuery->leftJoin('crm_mst_cust as c', 'so.id_konversi', '=', 'c.id_konversi');
            }
            $this->applyFilterConditions($kpiBaseQuery, $request);

            $outletExpr = DB::raw("COALESCE(NULLIF(so.id_konversi, ''), so.id_outlet)");

            $otr2026 = (int) (clone $kpiBaseQuery)
                ->whereBetween('so.tgl_faktur', [$currStart, $currEnd])
                ->distinct()
                ->count($outletExpr);

            $otr2025 = (int) (clone $kpiBaseQuery)
                ->whereBetween('so.tgl_faktur', [$prevStart, $prevEnd])
                ->distinct()
                ->count($outletExpr);

            $growthOtr = $otr2025 > 0 ? round((($otr2026 - $otr2025) / $otr2025) * 100, 2) : 0;

            $real2026 = $sumReal2026;
            $real2025 = $sumReal2025;
            $growthReal = $real2025 > 0 ? round((($real2026 - $real2025) / $real2025) * 100, 2) : 0;

            // 3. Time Series Chart: OTR 2026 per bulan
            $timeSeriesQuery = $dwh->table(self::SUMMARY_TABLE . ' as so')
                ->whereBetween('so.tgl_faktur', [$currStart, $currEnd]);

            if ($needsCustJoin) {
                $timeSeriesQuery->leftJoin('crm_mst_cust as c', 'so.id_konversi', '=', 'c.id_konversi');
            }

            $this->applyFilterConditions($timeSeriesQuery, $request);

            $timeSeriesRows = $timeSeriesQuery
                ->selectRaw("
                    MONTH(so.tgl_faktur) as mo,
                    COUNT(DISTINCT COALESCE(NULLIF(so.id_konversi, ''), so.id_outlet)) as otr_count
                ")
                ->groupBy(DB::raw("MONTH(so.tgl_faktur)"))
                ->orderBy(DB::raw("MONTH(so.tgl_faktur)"))
                ->get()
                ->keyBy('mo');

            $monthNames = [
                1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
                5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
                9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
            ];

            $maxMonth = (int) ($timeSeriesRows->keys()->max() ?: 11);
            $trendLabels = [];
            $trendValues = [];
            for ($m = 1; $m <= $maxMonth; $m++) {
                $trendLabels[] = $monthNames[$m];
                $trendValues[] = isset($timeSeriesRows[$m]) ? (int) $timeSeriesRows[$m]->otr_count : 0;
            }

            // 4. Donut Chart: OTR 2026 by Distributor
            $distQuery = $dwh->table(self::SUMMARY_TABLE . ' as so')
                ->whereBetween('so.tgl_faktur', [$currStart, $currEnd]);

            if ($needsCustJoin) {
                $distQuery->leftJoin('crm_mst_cust as c', 'so.id_konversi', '=', 'c.id_konversi');
            }

            $this->applyFilterConditions($distQuery, $request);

            $distRows = $distQuery
                ->selectRaw("
                    COALESCE(NULLIF(so.dist, ''), 'LAINNYA') as dist,
                    COUNT(DISTINCT COALESCE(NULLIF(so.id_konversi, ''), so.id_outlet)) as otr_count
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
                'cards' => [
                    'otr_2026'    => $otr2026,
                    'otr_2025'    => $otr2025,
                    'growth_otr'  => $growthOtr,
                    'real_2026'   => $real2026,
                    'real_2025'   => $real2025,
                    'growth_real' => $growthReal,
                ],
                'trend' => [
                    'labels' => $trendLabels,
                    'series' => $trendValues,
                ],
                'distributor' => [
                    'labels' => $distLabels,
                    'series' => $distSeries,
                ],
                'segment_chart' => [
                    'labels' => $segmentChartLabels,
                    'series' => $segmentChartSeries,
                ],
                'segment_table' => [
                    'rows'  => $matrix,
                    'total' => [
                        'segment'     => 'Total',
                        'otr_2025'    => $sumOtr2025,
                        'otr_2026'    => $sumOtr2026,
                        'growth_otr'  => $totalGrowthOtr,
                        'real_2025'   => $sumReal2025,
                        'real_2026'   => $sumReal2026,
                        'growth_real' => $totalGrowthReal,
                    ],
                ],
            ];
        });

        return response()->json($result);
    }

    /**
     * Endpoint DataTables untuk Tabel Class Outlet (Existing / NO / LO).
     * Optimasi:
     * - Menggunakan rentang evaluasi 4 bulan aktif (Agt - Nov 2026) untuk Existing dan NO.
     * - Tanpa join ke crm_mst_cust jika filter kota tidak digunakan.
     * - Caching terpusat per parameter filter unik.
     */
    public function classData(Request $request)
    {
        $classFilter = trim((string) $request->input('class_filter', 'Existing'));
        if (!in_array($classFilter, ['Existing', 'NO', 'LO'], true)) {
            $classFilter = 'Existing';
        }

        $cleanFilters = $this->extractCleanFilters($request);
        $cacheKey = 'outlet_monitoring_classed_' . md5(json_encode($cleanFilters));

        $allClassed = Cache::remember($cacheKey, 1800, function () use ($request, $cleanFilters) {
            $dwh = DB::connection(self::CONN_DWH);
            $needsCustJoin = !empty($cleanFilters['kota']);

            $nameExpr = $needsCustJoin
                ? "COALESCE(NULLIF(so.nama_outlet, ''), NULLIF(c.nama_outlet, ''), so.id_outlet)"
                : "COALESCE(NULLIF(so.nama_outlet, ''), so.id_outlet)";

            $idExpr = "COALESCE(NULLIF(so.id_konversi, ''), so.id_outlet)";

            // 1. Ambil outlet aktif pada rentang 4 bulan evaluasi (Agt - Nov 2026)
            $query = $dwh->table(self::SUMMARY_TABLE . ' as so')
                ->where('so.tgl_faktur', '>=', '2026-08-01');

            if ($needsCustJoin) {
                $query->leftJoin('crm_mst_cust as c', 'so.id_konversi', '=', 'c.id_konversi');
            }

            $this->applyFilterConditions($query, $request);

            $rows = $query->selectRaw("
                {$nameExpr} as outlet_name,
                SUM(CASE WHEN so.tgl_faktur >= '2026-11-01' THEN 1 ELSE 0 END) as cnt_current,
                SUM(CASE WHEN so.tgl_faktur BETWEEN '2026-08-01' AND '2026-10-31' THEN 1 ELSE 0 END) as cnt_past3
            ")
            ->groupBy(DB::raw("{$idExpr}, {$nameExpr}"))
            ->get();

            $classified = [
                'Existing' => [],
                'NO'       => [],
                'LO'       => [],
            ];

            $activeMap = [];

            foreach ($rows as $r) {
                $name = (string) $r->outlet_name;
                $current = (int) $r->cnt_current;
                $past3 = (int) $r->cnt_past3;

                $activeMap[$name] = true;

                if ($current > 0 && $past3 === 0) {
                    $classified['NO'][] = ['outlet_name' => $name, 'class_outlet' => 'NO'];
                } else {
                    $classified['Existing'][] = ['outlet_name' => $name, 'class_outlet' => 'Existing'];
                }
            }

            // 2. Untuk LO: Outlet yang bertransaksi sebelumnya di 2026 (Jan - Jul) namun nihil transaksi di Agt - Nov
            $loQuery = $dwh->table(self::SUMMARY_TABLE . ' as so')
                ->whereBetween('so.tgl_faktur', ['2026-01-01', '2026-07-31']);

            if ($needsCustJoin) {
                $loQuery->leftJoin('crm_mst_cust as c', 'so.id_konversi', '=', 'c.id_konversi');
            }

            $this->applyFilterConditions($loQuery, $request);

            $loRows = $loQuery->selectRaw("{$nameExpr} as outlet_name")
                ->groupBy(DB::raw("{$idExpr}, {$nameExpr}"))
                ->get();

            foreach ($loRows as $lr) {
                $name = (string) $lr->outlet_name;
                if (!isset($activeMap[$name])) {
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
     * Normalisasi dan ekstraksi parameter filter aktif untuk cache key.
     */
    private function extractCleanFilters(Request $request): array
    {
        $user = Auth::user();
        $isPm = ($user && $user->hasRole('Product Manager'));
        $pmId = null;
        if ($isPm) {
            $user->loadMissing('coverages');
            $pmCov = $user->coverages->first();
            $pmId = $pmCov ? (string) $pmCov->id_coverage : null;
        }

        $filters = [
            'dist'    => $request->input('distributor'),
            'divisi'  => $request->input('divisi'),
            'segment' => $request->input('segment'),
            'region'  => $request->input('region'),
            'kota'    => $request->input('kota'),
            'product' => $request->input('product'),
            'pm'      => $pmId,
            'sim_cov' => session('simulated_coverage_id'),
            'sim_role'=> session('simulated_role'),
        ];

        foreach ($filters as $k => $v) {
            if (is_array($v)) {
                $v = array_values(array_filter($v, function ($item) {
                    return $item !== null && $item !== '' && strcasecmp((string) $item, 'all') !== 0;
                }));
                sort($v);
                $filters[$k] = !empty($v) ? $v : null;
            } else {
                $filters[$k] = ($v !== null && $v !== '' && strcasecmp((string) $v, 'all') !== 0) ? $v : null;
            }
        }

        return array_filter($filters);
    }

    /**
     * Terapkan filter parameter global ke query builder.
     */
    private function applyFilterConditions($query, Request $request): void
    {
        if ($request->filled('distributor')) {
            $dist = (array) $request->input('distributor');
            $dist = array_filter($dist, function ($v) {
                return $v !== null && $v !== '' && strcasecmp((string) $v, 'all') !== 0;
            });
            if (!empty($dist)) {
                $query->whereIn('so.dist', $dist);
            }
        }

        if ($request->filled('divisi')) {
            $divisi = (array) $request->input('divisi');
            $divisi = array_filter($divisi, function ($v) {
                return $v !== null && $v !== '' && strcasecmp((string) $v, 'all') !== 0;
            });
            if (!empty($divisi)) {
                $query->whereIn('so.divisi', $divisi);
            }
        }

        if ($request->filled('segment')) {
            $segment = (array) $request->input('segment');
            $segment = array_filter($segment, function ($v) {
                return $v !== null && $v !== '' && strcasecmp((string) $v, 'all') !== 0;
            });
            if (!empty($segment)) {
                $query->whereIn('so.segment_mi', $segment);
            }
        }

        if ($request->filled('region')) {
            $region = (array) $request->input('region');
            $region = array_filter($region, function ($v) {
                return $v !== null && $v !== '' && strcasecmp((string) $v, 'all') !== 0;
            });
            $expanded = $this->sellout->expandRegionValues($region);
            if (!empty($expanded)) {
                $query->whereIn('so.regional', $expanded);
            }
        }

        if ($request->filled('kota')) {
            $kota = (array) $request->input('kota');
            $kota = array_filter($kota, function ($v) {
                return $v !== null && $v !== '' && strcasecmp((string) $v, 'all') !== 0;
            });
            if (!empty($kota)) {
                $query->whereIn('c.kota', $kota);
            }
        }

        if ($request->filled('product')) {
            $prod = (array) $request->input('product');
            $prod = array_filter($prod, function ($v) {
                return $v !== null && $v !== '' && strcasecmp((string) $v, 'all') !== 0;
            });
            if (!empty($prod)) {
                $query->whereIn('so.code_prod_ph', $prod);
            }
        }

        // Role & Coverage scoping untuk non-global users
        $user = Auth::user();
        if ($user) {
            $coverageAccess = app(\App\Services\CoverageAccessService::class);
            if (!$coverageAccess->isGlobalAccessUser($user)) {
                if ($user->hasRole('Product Manager')) {
                    $user->loadMissing('coverages');
                    $pmCov = $user->coverages->first();
                    $pmId = $pmCov ? (string) $pmCov->id_coverage : null;
                    if ($pmId) {
                        $pmProducts = DB::connection(self::CONN_DWH)
                            ->table('crm_mst_products')
                            ->where('id_coverage', $pmId)
                            ->whereNull('deleted_at')
                            ->pluck('pt_ph')
                            ->filter()
                            ->unique()
                            ->toArray();

                        $query->whereIn('so.code_prod_ph', !empty($pmProducts) ? $pmProducts : ['__no_match__']);
                    }
                } else {
                    $coverageAccess->applyScope($query, 'so.coverage_id', $user);
                }
            }
        }
    }

    /**
     * Legacy endpoint for backward compatibility if called.
     */
    public function data(DashboardFilterRequest $request)
    {
        $search = trim((string) data_get($request->input('search'), 'value', ''));
        $base = $this->sellout->outletHistoryAggregateQuery($request, $search);

        $grandTotalNetto = (float) DB::connection(self::CONN_DWH)
            ->query()
            ->fromSub($base, 'agg')
            ->sum('total_netto');

        $datatable = DataTables::of($base)
            ->skipTotalRecords()
            ->with('grand_total_netto', $grandTotalNetto)
            ->orderColumn('dist', 'so.dist $1')
            ->orderColumn('id_outlet', 'so.id_outlet $1')
            ->orderColumn('id_cbg', 'so.id_cbg $1')
            ->orderColumn('outlet_name', 'so.outlet_name $1')
            ->orderColumn('coverage_id', 'so.coverage_id $1')
            ->orderColumn('coverage_desc', 'so.coverage_desc $1')
            ->orderColumn('coverage_nik', 'so.coverage_nik $1')
            ->orderColumn('user_name', 'so.user_name $1')
            ->orderColumn('coverage_level', 'so.coverage_level $1')
            ->orderColumn('product_pilar', 'so.product_pilar $1')
            ->orderColumn('bulan', 'MIN(so.tgl_faktur) $1')
            ->orderColumn('total_netto', 'SUM(so.netto) $1')
            ->addColumn('bulan', function ($row) {
                $months = [
                    1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
                    5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
                    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
                ];
                $date = Carbon::parse($row->bulan_date);
                return ($months[(int) $date->month] ?? $date->format('F')) . ' ' . $date->year;
            })
            ->rawColumns(['status_label'])
            ->addIndexColumn();

        return $datatable->make(true);
    }
}
