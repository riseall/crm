<?php

namespace App\Http\Controllers;

use App\Services\DashboardService;
use App\Services\SelloutQueryService;
use App\Services\VisitQueryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VisitController extends Controller
{
    private VisitQueryService $visitQuery;

    public function __construct(VisitQueryService $visitQuery)
    {
        $this->visitQuery = $visitQuery;
    }

    /**
     * Halaman Utama: Monitoring Kunjungan VS Realisasi
     */
    public function index(Request $request, DashboardService $dashboardService)
    {
        return view('page.visit.index', $this->visitQuery->getPageFilterData($request, $dashboardService));
    }

    /**
     * Endpoint Data Ringkas: KPI Cards + Map Markers (agregasi SQL ringan).
     */
    public function getVisitData(Request $request)
    {
        return $this->getVisitRealizationData($request);
    }

    /**
     * Endpoint Lookup Outlet (Select2 AJAX Search)
     */
    public function getOutletLookup(Request $request)
    {
        $q = trim((string) $request->input('q', ''));

        try {
            $query = DB::connection('db_dwh')
                ->table('crm_mst_cust')
                ->whereNotNull('nama_outlet')
                ->where('nama_outlet', '!=', '');

            if ($q !== '') {
                $query->where(function ($sub) use ($q) {
                    $sub->where('nama_outlet', 'like', '%' . $q . '%')
                        ->orWhere('id_konversi', 'like', '%' . $q . '%');
                });
            }

            $outlets = $query->select('id_konversi as id', 'nama_outlet as text')
                ->orderBy('nama_outlet')
                ->limit(30)
                ->get();

            $results = [];
            if ($q === '') {
                $results[] = ['id' => '', 'text' => 'All'];
            }

            foreach ($outlets as $out) {
                $results[] = [
                    'id'   => (string) $out->id,
                    'text' => (string) $out->text,
                ];
            }

            return response()->json([
                'status'  => 'success',
                'results' => $results,
            ]);
        } catch (\Exception $e) {
            Log::warning('Error in getOutletLookup: ' . $e->getMessage());

            return response()->json([
                'status'  => 'error',
                'results' => [['id' => '', 'text' => 'All']],
            ]);
        }
    }

    /**
     * Endpoint Data Rincian Dokter/User yang dikunjungi di suatu Outlet (Lazy-Loaded via AJAX & ter-scope).
     */
    public function getDoctorVisitDetails(Request $request)
    {
        $locationCode = trim((string) $request->input('location_code', ''));
        if ($locationCode === '') {
            return response()->json(['status' => 'error', 'message' => 'location_code is required', 'data' => []]);
        }

        [$startDate, $endDate] = $this->visitQuery->resolveDateRange($request);
        $employee = $request->input('employee') ?: $request->input('nik');
        $user = auth()->user();

        $cacheKey = 'doc_details_v2_' . SelloutQueryService::cacheVersion('sellout') . '_' . md5(implode('|', [
            $locationCode,
            $startDate,
            $endDate,
            is_array($employee) ? implode(',', $employee) : (string) ($employee ?? ''),
            $this->visitQuery->userScopeKey($user),
        ]));

        try {
            $doctors = Cache::remember($cacheKey, 600, function () use ($locationCode, $startDate, $endDate, $employee, $user) {
                $query = DB::connection('db_dwh')
                    ->table('sfa_call_plan_dashboards')
                    ->where('location_code', $locationCode)
                    ->whereBetween('visit_date', [$startDate, $endDate])
                    ->where('actual_approval_status', 'APPROVED')
                    ->where('visit_status', 'VISITED');

                $this->visitQuery->applyUserCoverageScope($query, $user, 'pic_nik');

                $empArr = $this->visitQuery->cleanFilterArray($employee);
                if (!empty($empArr)) {
                    $this->visitQuery->applyEmployeeFilter($query, $empArr, 'pic_nik', 'pic_nama');
                }

                $rows = $query->whereRaw($this->visitQuery->doctorConditionSql())
                    ->whereNotNull('outlet_name')
                    ->where('outlet_name', '!=', '')
                    ->selectRaw("
                        TRIM(outlet_name) as user_name,
                        COALESCE(NULLIF(MAX(TRIM(customer_channel_name)), ''), '-') as specialist,
                        COUNT(*) as visit_count,
                        MAX(visit_date) as last_visit_date
                    ")
                    ->groupBy(DB::raw('TRIM(outlet_name)'))
                    ->orderByDesc('visit_count')
                    ->get();

                return $rows->map(fn($r) => [
                    'user_name'       => (string) $r->user_name,
                    'specialist'      => (string) ($r->specialist ?: '-'),
                    'visit_count'     => (int) $r->visit_count,
                    'last_visit_date' => (string) ($r->last_visit_date ?: '-'),
                ])->values()->all();
            });

            return response()->json([
                'status' => 'success',
                'data'   => $doctors,
            ]);
        } catch (\Exception $e) {
            Log::warning('Error in getDoctorVisitDetails: ' . $e->getMessage());

            return response()->json(['status' => 'error', 'message' => $e->getMessage(), 'data' => []], 500);
        }
    }

    /**
     * Endpoint KPI Cards & Map Markers (agregasi SQL per lokasi tanpa load baris mentah).
     */
    public function getVisitRealizationData(Request $request)
    {
        [$startDate, $endDate] = $this->visitQuery->resolveDateRange($request);
        $user = auth()->user();

        $cacheKey = 'visit_realization_v2_' . $this->buildRequestHash($request, $startDate, $endDate, $user);

        $result = Cache::remember($cacheKey, 600, function () use ($request, $startDate, $endDate, $user) {
            try {
                $base = $this->visitQuery->baseCallPlanQuery($request, $startDate, $endDate, $user);
                $doctorSql = $this->visitQuery->doctorConditionSql();

                $outletExpr = "COALESCE(NULLIF(TRIM(location_name), ''), NULLIF(TRIM(outlet_name), ''), 'Outlet')";
                $locGroupExpr = "COALESCE(NULLIF(TRIM(location_code), ''), {$outletExpr})";

                $locRows = (clone $base)
                    ->selectRaw("
                        {$locGroupExpr} as loc_key,
                        MAX(NULLIF(TRIM(location_code), '')) as location_code,
                        MAX({$outletExpr}) as outlet_name,
                        MAX(visit_latitude) as latitude,
                        MAX(visit_longitude) as longitude,
                        COUNT(*) as total_kunjungan
                    ")
                    ->groupBy(DB::raw($locGroupExpr))
                    ->get();

                $jumlahUserTerkunjungi = (int) ((clone $base)
                    ->whereRaw($doctorSql)
                    ->whereNotNull('outlet_name')
                    ->where('outlet_name', '!=', '')
                    ->selectRaw('COUNT(DISTINCT TRIM(outlet_name)) as cnt')
                    ->value('cnt') ?? 0);

                $jumlahFfFiltered = (int) ((clone $base)
                    ->whereNotNull('pic_nik')
                    ->where('pic_nik', '!=', '')
                    ->selectRaw('COUNT(DISTINCT pic_nik) as cnt')
                    ->value('cnt') ?? 0);

                $locationCodes = $locRows->pluck('location_code')->filter()->unique()->values()->all();
                $selloutMap = $this->fetchSelloutSummaryMap($locationCodes, $startDate, $endDate);
                $doctorsByLoc = $this->visitQuery->fetchDoctorsByLocation($base);

                $mapMarkers = [];
                $totalRealisasi = 0.0;
                $countedLocs = [];

                foreach ($locRows as $row) {
                    $locCode = $row->location_code ? trim((string) $row->location_code) : null;
                    $sellout = ($locCode && isset($selloutMap[$locCode])) ? $selloutMap[$locCode] : null;
                    if ($locCode && $sellout && !isset($countedLocs[$locCode])) {
                        $countedLocs[$locCode] = true;
                        $totalRealisasi += (float) $sellout['total_netto'];
                    }

                    $lat = (float) ($row->latitude ?? 0);
                    $lng = (float) ($row->longitude ?? 0);
                    if ($lat == 0.0 && $lng == 0.0) {
                        continue;
                    }

                    $docKey = $locCode ?: ($lat . '_' . $lng);
                    $mapMarkers[] = [
                        'outlet_name'       => (string) ($row->outlet_name ?: 'Outlet'),
                        'latitude'          => $lat,
                        'longitude'         => $lng,
                        'total_kunjungan'   => (int) $row->total_kunjungan,
                        'selling_out_total' => $sellout ? (float) $sellout['total_netto'] : 0.0,
                        'selling_breakdown' => $sellout ? $sellout['breakdown'] : [],
                        'users'             => $doctorsByLoc[$docKey] ?? [],
                    ];
                }

                $produktivitasPerLevel = $jumlahFfFiltered > 0 ? ($totalRealisasi / $jumlahFfFiltered) : 0.0;
                $totalFfCompany = $this->getCompanyFfCount($jumlahFfFiltered);
                $totalProduktivitasFf = $totalRealisasi / max($totalFfCompany, 1);

                return [
                    'summary'     => [
                        'jumlah_user_terkunjungi' => $jumlahUserTerkunjungi,
                        'total_realisasi'         => $totalRealisasi,
                        'produktivitas_per_level' => $produktivitasPerLevel,
                        'total_produktivitas_ff'  => $totalProduktivitasFf,
                        'jumlah_ff'               => $jumlahFfFiltered,
                        'total_kunjungan'         => (int) $locRows->sum('total_kunjungan'),
                    ],
                    'map_markers' => $mapMarkers,
                ];
            } catch (\Exception $e) {
                Log::error('VisitController::getVisitRealizationData error: ' . $e->getMessage());

                return [
                    'summary'     => [
                        'jumlah_user_terkunjungi' => 0,
                        'total_realisasi'         => 0,
                        'produktivitas_per_level' => 0,
                        'total_produktivitas_ff'  => 0,
                        'jumlah_ff'               => 0,
                        'total_kunjungan'         => 0,
                    ],
                    'map_markers' => [],
                    'error'       => $e->getMessage(),
                ];
            }
        });

        return response()->json([
            'status'      => 'success',
            'summary'     => $result['summary'],
            'map_markers' => $result['map_markers'],
            'filters'     => [
                'start_date' => $startDate,
                'end_date'   => $endDate,
            ],
        ]);
    }

    /**
     * Endpoint Server-Side DataTables untuk Detail Kunjungan vs Realisasi (LIMIT 10..25 per halaman).
     */
    public function getVisitTable(Request $request)
    {
        [$startDate, $endDate] = $this->visitQuery->resolveDateRange($request);
        $user = auth()->user();

        $draw = (int) $request->input('draw', 1);
        $start = max((int) $request->input('start', 0), 0);
        $length = (int) $request->input('length', 10);
        $search = trim((string) $request->input('search.value', ''));

        $baseQuery = $this->visitQuery->baseCallPlanQuery($request, $startDate, $endDate, $user);

        $outletExpr = "COALESCE(NULLIF(TRIM(location_name), ''), NULLIF(TRIM(outlet_name), ''), 'Outlet')";
        $locGroupExpr = "COALESCE(NULLIF(TRIM(location_code), ''), {$outletExpr})";
        $empExpr = "COALESCE(NULLIF(TRIM(pic_nama), ''), NULLIF(TRIM(pic_nik), ''), 'Sales Force')";

        $recordsTotal = DB::connection('db_dwh')->query()
            ->fromSub(
                (clone $baseQuery)->selectRaw('1')->groupBy(DB::raw($empExpr), DB::raw($locGroupExpr)),
                'agg'
            )
            ->count();

        $filteredQuery = clone $baseQuery;
        if ($search !== '') {
            $filteredQuery->where(function ($q) use ($search) {
                $q->where('pic_nama', 'like', "%{$search}%")
                    ->orWhere('pic_nik', 'like', "%{$search}%")
                    ->orWhere('location_name', 'like', "%{$search}%")
                    ->orWhere('outlet_name', 'like', "%{$search}%")
                    ->orWhere('location_code', 'like', "%{$search}%");
            });
            $recordsFiltered = DB::connection('db_dwh')->query()
                ->fromSub(
                    (clone $filteredQuery)->selectRaw('1')->groupBy(DB::raw($empExpr), DB::raw($locGroupExpr)),
                    'agg'
                )
                ->count();
        } else {
            $recordsFiltered = $recordsTotal;
        }

        $orderParam = $request->input('order');
        $orderCol = is_array($orderParam) && isset($orderParam[0]['column'])
            ? (int) $orderParam[0]['column']
            : 3;
        $orderDir = is_array($orderParam) && strtolower((string) ($orderParam[0]['dir'] ?? 'desc')) === 'asc'
            ? 'asc'
            : 'desc';

        $doctorSql = $this->visitQuery->doctorConditionSql();
        $groupedQuery = (clone $filteredQuery)
            ->selectRaw("
                {$empExpr} as employee,
                MAX(NULLIF(TRIM(pic_nik), '')) as nik,
                MAX({$outletExpr}) as outlet,
                MAX(NULLIF(TRIM(location_code), '')) as location_code,
                COUNT(*) as total_kunjungan,
                SUM(CASE WHEN {$doctorSql} THEN 1 ELSE 0 END) as doctor_count
            ")
            ->groupBy(DB::raw($empExpr), DB::raw($locGroupExpr));

        switch ($orderCol) {
            case 1:
                $groupedQuery->orderBy('employee', $orderDir);
                break;
            case 2:
                $groupedQuery->orderBy('outlet', $orderDir);
                break;
            default:
                $groupedQuery->orderBy('total_kunjungan', $orderDir);
                break;
        }

        $groupedQuery->offset($start);
        if ($length > 0) {
            $groupedQuery->limit($length);
        }

        $rows = $groupedQuery->get();
        $pageLocations = $rows->pluck('location_code')->filter()->unique()->values()->all();
        $selloutMap = $this->fetchSelloutSummaryMap($pageLocations, $startDate, $endDate);

        $data = $rows->map(function ($r) use ($selloutMap) {
            $locCode = $r->location_code ? trim((string) $r->location_code) : null;
            $sellout = ($locCode && isset($selloutMap[$locCode])) ? $selloutMap[$locCode] : null;

            return [
                'employee'              => (string) $r->employee,
                'nik'                   => (string) ($r->nik ?: '-'),
                'outlet'                => (string) ($r->outlet ?: 'Outlet'),
                'location_code'         => $locCode,
                'total_kunjungan'       => (int) $r->total_kunjungan,
                'doctor_count'          => (int) $r->doctor_count,
                'realisasi_selling_out' => $sellout ? (float) $sellout['total_netto'] : 0.0,
                'users_visited'         => [],
            ];
        })->all();

        // Hitung total footer terfilter across all pages secara akurat tanpa full row transfer.
        $footerKunjungan = (int) (clone $filteredQuery)->count();
        $filteredLocations = (clone $filteredQuery)
            ->whereNotNull('location_code')
            ->where('location_code', '!=', '')
            ->distinct()
            ->pluck('location_code')
            ->all();
        $filteredSelloutMap = $this->fetchSelloutSummaryMap($filteredLocations, $startDate, $endDate);
        $footerSellout = 0.0;
        foreach ($filteredSelloutMap as $item) {
            $footerSellout += (float) ($item['total_netto'] ?? 0);
        }

        return response()->json([
            'draw'            => $draw,
            'recordsTotal'    => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data'            => $data,
            'totals'          => [
                'total_kunjungan'   => $footerKunjungan,
                'total_selling_out' => $footerSellout,
            ],
        ]);
    }

    /**
     * Query batch data Selling Out dari crm_sellout_summary sampai batas akhir 23:59:59 dengan chunk whereIn.
     */
    protected function fetchSelloutSummaryMap(array $locationCodes, string $startDate, string $endDate): array
    {
        if (empty($locationCodes)) {
            return [];
        }

        $selloutMap = [];
        $rangeStart = $startDate . ' 00:00:00';
        $rangeEnd = $endDate . ' 23:59:59';
        $selloutQueryService = $this->visitQuery->selloutQuery();

        try {
            foreach (array_chunk(array_values(array_unique($locationCodes)), 500) as $chunk) {
                $selloutRows = DB::connection('db_dwh')
                    ->table('crm_sellout_summary')
                    ->whereBetween('tgl_faktur', [$rangeStart, $rangeEnd])
                    ->whereIn('id_konversi', $chunk)
                    ->select('id_konversi', 'pilar_sub', DB::raw('SUM(netto) as total_netto'))
                    ->groupBy('id_konversi', 'pilar_sub')
                    ->get();

                foreach ($selloutRows as $sr) {
                    $loc = (string) $sr->id_konversi;
                    $canonical = $selloutQueryService->canonicalPilar((string) $sr->pilar_sub);
                    $netto = (float) $sr->total_netto;

                    if (!isset($selloutMap[$loc])) {
                        $selloutMap[$loc] = [
                            'total_netto' => 0.0,
                            'breakdown'   => [
                                'ETHICOM'  => 0.0,
                                'ETHIPROM' => 0.0,
                                'OGB'      => 0.0,
                                'OTC'      => 0.0,
                            ],
                        ];
                    }

                    $selloutMap[$loc]['total_netto'] += $netto;
                    $selloutMap[$loc]['breakdown'][$canonical] = ($selloutMap[$loc]['breakdown'][$canonical] ?? 0.0) + $netto;
                }
            }
        } catch (\Exception $e) {
            Log::warning('Error querying crm_sellout_summary: ' . $e->getMessage());
        }

        return $selloutMap;
    }

    private function buildRequestHash(Request $request, string $startDate, string $endDate, $user): string
    {
        return md5(implode('|', [
            SelloutQueryService::cacheVersion('sellout'),
            $startDate,
            $endDate,
            json_encode($request->get('divisi', '')),
            json_encode($request->get('level', '')),
            json_encode($request->get('employee', $request->get('nik', ''))),
            json_encode($request->get('outlet', '')),
            $this->visitQuery->userScopeKey($user),
        ]));
    }

    private function getCompanyFfCount(int $fallback): int
    {
        return (int) Cache::remember('crm_total_ff_company', 86400, function () use ($fallback) {
            try {
                $cnt = DB::table('users')->where('is_active', 1)->where(function ($q) {
                    $q->where('jabatan', 'like', '%SAM%')
                        ->orWhere('jabatan', 'like', '%AM%')
                        ->orWhere('jabatan', 'like', '%MR%')
                        ->orWhere('jabatan', 'like', '%SR%')
                        ->orWhere('jabatan', 'like', '%MANAGER%')
                        ->orWhere('jabatan', 'like', '%REPRESENTATIVE%');
                })->count();

                return $cnt > 0 ? $cnt : max($fallback, 1);
            } catch (\Exception $e) {
                return max($fallback, 1);
            }
        });
    }
}
