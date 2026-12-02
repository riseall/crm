<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DashboardService;
use App\Services\SelloutQueryService;
use App\Services\VisitQueryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VisitDetailController extends Controller
{
    private VisitQueryService $visitQuery;

    public function __construct(VisitQueryService $visitQuery)
    {
        $this->visitQuery = $visitQuery;
    }

    /**
     * Halaman Utama: Monitoring Detail Kunjungan
     */
    public function index(Request $request, DashboardService $dashboardService)
    {
        $spesialists = [
            'Anaesthetic', 'Andrology', 'Apotek', 'Apoteker', 'APT', 'Bedah Syaraf', 'Bidan', 'BKKBN',
            'Cardiologist', 'Dentist', 'Dermatologist', 'Digestive', 'Digestive Surgeon', 'Dinas', 'Dinkes',
            'ENT', 'GP', 'HOS', 'Hospital', 'IHC', 'INS', 'Internist', 'KFA', 'Klinik', 'LAB', 'MMR',
            'Neurologist', 'Obgyn', 'Oncologist', 'Ophthalmologist', 'Oral Surgeon', 'Orthodontist',
            'Orthopaedic', 'PBF', 'Pediatric', 'Periodonsia', 'Pharmacist', 'PKM', 'POL', 'Psychiatrist',
            'Pulmonologist', 'Puskesmas', 'Radiologist', 'RET', 'Retailer', 'RS', 'RS.IHC', 'RS.PEM',
            'RS.SWA', 'RS.TNI-POL', 'RS.UNIV', 'Spesialis Anak', 'Surgeon', 'Surgery', 'TDR', 'TOB',
            'Urologi', 'User', 'Zuster',
        ];
        sort($spesialists);

        $viewData = $this->visitQuery->getPageFilterData($request, $dashboardService);
        $viewData['spesialists'] = $spesialists;

        return view('page.visit-detail.index', $viewData);
    }

    /**
     * Endpoint Ringkas: KPI Cards & Heatmap/Marker Peta (tanpa menarik raw teks massal).
     */
    public function getData(Request $request)
    {
        [$startDate, $endDate] = $this->visitQuery->resolveDateRange($request);
        $user = auth()->user();

        $divisi = $request->get('divisi');
        $level = $request->get('level');
        $employee = $request->get('employee') ?: $request->get('nik');
        $outlet = $request->get('outlet');
        $spesialist = $request->get('spesialist');

        $cacheKey = 'visit_detail_summary_v4_' . md5(implode('|', [
            SelloutQueryService::cacheVersion('sellout'),
            $startDate,
            $endDate,
            json_encode($divisi ?? ''),
            json_encode($level ?? ''),
            json_encode($employee ?? ''),
            json_encode($outlet ?? ''),
            json_encode($spesialist ?? ''),
            $this->visitQuery->userScopeKey($user),
        ]));

        $result = Cache::remember($cacheKey, 600, function () use ($request, $startDate, $endDate, $divisi, $level, $employee, $outlet, $spesialist, $user) {
            try {
                $targetAgg = $this->fetchTargetAggregates($startDate, $endDate, $divisi, $level, $employee, $user);
                $base = $this->visitQuery->baseCallPlanQuery($request, $startDate, $endDate, $user);
                $doctorSql = $this->visitQuery->doctorConditionSql();

                $aggStats = (clone $base)
                    ->selectRaw("
                        COUNT(*) as total_kunjungan,
                        SUM(CASE WHEN {$doctorSql} THEN 1 ELSE 0 END) as user_visits
                    ")
                    ->first();

                $totalKunjunganActual = (int) ($aggStats->total_kunjungan ?? 0);
                $kunjunganUserActual = (int) ($aggStats->user_visits ?? 0);
                $kunjunganOutletActual = max($totalKunjunganActual - $kunjunganUserActual, 0);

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

                $doctorsByLoc = $this->visitQuery->fetchDoctorsByLocation($base);
                $mapMarkers = [];

                foreach ($locRows as $row) {
                    $lat = (float) ($row->latitude ?? 0);
                    $lng = (float) ($row->longitude ?? 0);
                    if ($lat == 0.0 && $lng == 0.0) {
                        continue;
                    }

                    $locCode = $row->location_code ? trim((string) $row->location_code) : null;
                    $docKey = $locCode ?: ($lat . '_' . $lng);

                    $mapMarkers[] = [
                        'outlet_name'     => (string) ($row->outlet_name ?: 'Outlet'),
                        'latitude'        => $lat,
                        'longitude'       => $lng,
                        'total_kunjungan' => (int) $row->total_kunjungan,
                        'users'           => $doctorsByLoc[$docKey] ?? [],
                    ];
                }

                $summary = $this->buildSummaryMetrics(
                    $targetAgg,
                    $totalKunjunganActual,
                    $kunjunganUserActual,
                    $kunjunganOutletActual,
                    $startDate,
                    $endDate,
                    $level,
                    $outlet,
                    $spesialist,
                    $user
                );

                return [
                    'summary'     => $summary,
                    'map_markers' => $mapMarkers,
                ];
            } catch (\Exception $e) {
                Log::error('VisitDetailController::getData error: ' . $e->getMessage());

                return [
                    'summary'     => $this->emptySummary(),
                    'map_markers' => [],
                    'error'       => $e->getMessage(),
                ];
            }
        });

        return response()->json([
            'status'      => 'success',
            'summary'     => $result['summary'] ?? $this->emptySummary(),
            'map_markers' => $result['map_markers'] ?? [],
            'filters'     => [
                'start_date' => $startDate,
                'end_date'   => $endDate,
            ],
        ]);
    }

    /**
     * Endpoint Server-Side DataTables untuk Detail Kunjungan (mengambil kolom teks modal hanya untuk halaman aktif).
     */
    public function getTable(Request $request)
    {
        [$startDate, $endDate] = $this->visitQuery->resolveDateRange($request);
        $user = auth()->user();

        $draw = (int) $request->input('draw', 1);
        $start = max((int) $request->input('start', 0), 0);
        $length = (int) $request->input('length', 10);
        $search = trim((string) $request->input('search.value', ''));

        $baseQuery = $this->visitQuery->baseCallPlanQuery($request, $startDate, $endDate, $user);
        $recordsTotal = (clone $baseQuery)->count();

        $filteredQuery = clone $baseQuery;
        if ($search !== '') {
            $filteredQuery->where(function ($q) use ($search) {
                $q->where('pic_nama', 'like', "%{$search}%")
                    ->orWhere('pic_nik', 'like', "%{$search}%")
                    ->orWhere('location_name', 'like', "%{$search}%")
                    ->orWhere('outlet_name', 'like', "%{$search}%")
                    ->orWhere('location_code', 'like', "%{$search}%")
                    ->orWhere('customer_channel_name', 'like', "%{$search}%");
            });
            $recordsFiltered = (clone $filteredQuery)->count();
        } else {
            $recordsFiltered = $recordsTotal;
        }

        $orderParam = $request->input('order');
        $orderCol = is_array($orderParam) && isset($orderParam[0]['column'])
            ? (int) $orderParam[0]['column']
            : 1;
        $orderDir = is_array($orderParam) && strtolower((string) ($orderParam[0]['dir'] ?? 'desc')) === 'asc'
            ? 'asc'
            : 'desc';

        switch ($orderCol) {
            case 2:
                $filteredQuery->orderBy('pic_nama', $orderDir);
                break;
            case 3:
                $filteredQuery->orderBy('location_name', $orderDir);
                break;
            case 4:
                $filteredQuery->orderBy('outlet_name', $orderDir);
                break;
            default:
                $filteredQuery->orderBy('visit_date', $orderDir);
                break;
        }

        $filteredQuery->offset($start);
        if ($length > 0) {
            $filteredQuery->limit($length);
        }

        $rows = $filteredQuery->select([
            'call_plan_id',
            'visit_date',
            'pic_nik',
            'pic_nama',
            'branch_name',
            'location_code',
            'location_name',
            'outlet_code',
            'outlet_name',
            'is_doctor',
            'customer_channel_name',
            'pilar_name',
            'visit_latitude',
            'visit_longitude',
            'start_visit_time',
            'end_visit_time',
            'in_outlet_time',
            'visit_resume',
            'customer_discussion',
            'product_detailing',
            'actual_approval_status',
        ])->get();

        $data = $rows->map(function ($row) {
            $outletName = trim((string) ($row->outlet_name ?? ''));
            $isDoctor = (bool) ($row->is_doctor ?? false)
                || strpos(strtolower($outletName), 'dr.') !== false
                || strpos(strtolower($outletName), 'sp.') !== false;

            return [
                'call_plan_id'        => $row->call_plan_id ?: null,
                'periode'             => !empty($row->visit_date) ? Carbon::parse($row->visit_date)->format('Y-m-d') : '-',
                'visit_date'          => $row->visit_date ?: '',
                'employee'            => !empty($row->pic_nama) ? trim((string) $row->pic_nama) : ($row->pic_nik ?: '-'),
                'nik'                 => $row->pic_nik ?: '',
                'branch_name'         => $row->branch_name ?: '',
                'outlet'              => !empty($row->location_name) ? trim((string) $row->location_name) : '-',
                'location_code'       => $row->location_code ?: '',
                'outlet_code'         => $row->outlet_code ?: '',
                'user'                => $outletName !== '' ? $outletName : '-',
                'is_doctor'           => $isDoctor,
                'specialist'          => !empty($row->customer_channel_name) ? trim((string) $row->customer_channel_name) : '-',
                'pilar'               => $row->pilar_name ?: '-',
                'status'              => $row->actual_approval_status ?: 'APPROVED',
                'latitude'            => (float) ($row->visit_latitude ?? 0),
                'longitude'           => (float) ($row->visit_longitude ?? 0),
                'start_visit_time'    => $row->start_visit_time ?: '',
                'end_visit_time'      => $row->end_visit_time ?: '',
                'in_outlet_time'      => $row->in_outlet_time ?: '',
                'visit_resume'        => $row->visit_resume ?: '',
                'customer_discussion' => $row->customer_discussion ?: '',
                'product_detailing'   => $row->product_detailing ?: '[]',
            ];
        })->all();

        return response()->json([
            'draw'            => $draw,
            'recordsTotal'    => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data'            => $data,
        ]);
    }

    protected function fetchTargetAggregates(string $startDate, string $endDate, $divisi, $level, $employee, ?User $user = null)
    {
        try {
            $fullMonthStart = Carbon::parse($startDate)->startOfMonth()->toDateString();
            $fullMonthEnd = Carbon::parse($endDate)->endOfMonth()->toDateString();

            $targetQuery = DB::connection('db_dwh')
                ->table('sfa_visit_target_achievements')
                ->whereBetween('visit_date', [$fullMonthStart, $fullMonthEnd]);

            $this->visitQuery->applyUserCoverageScope($targetQuery, $user, 'nik');

            $empArr = $this->visitQuery->cleanFilterArray($employee);
            if (!empty($empArr)) {
                $this->visitQuery->applyEmployeeFilter($targetQuery, $empArr, 'nik', 'employee');
            }

            $levelArr = $this->visitQuery->cleanFilterArray($level);
            if (!empty($levelArr)) {
                $targetQuery->where(function ($q) use ($levelArr) {
                    foreach ($levelArr as $lvl) {
                        if ($lvl === 'SAM') {
                            $q->orWhere('position', 'like', '%SAM%');
                        } elseif ($lvl === 'AM') {
                            $q->orWhere(function ($sub) {
                                $sub->where('position', 'like', '%AM%')->where('position', 'not like', '%SAM%');
                            });
                        } elseif ($lvl === 'SR OTC') {
                            $q->orWhere('position', 'like', '%SR%')->orWhere('position', 'like', '%OTC%');
                        } elseif (strpos($lvl, 'MR') !== false) {
                            $q->orWhere('position', 'like', '%MR%');
                        }
                    }
                });
            }

            $divArr = $this->visitQuery->cleanFilterArray($divisi);
            if (!empty($divArr)) {
                $targetQuery->where(function ($q) use ($divArr) {
                    foreach ($divArr as $d) {
                        $this->visitQuery->applyDivisiFilter($q, $d, 'position');
                    }
                });
            }

            return $targetQuery->selectRaw("
                SUM(target) as total_target,
                SUM(CASE WHEN visit_date BETWEEN ? AND ? THEN konversi_leave ELSE 0 END) as total_leave,
                SUM(CASE WHEN visit_date BETWEEN ? AND ? THEN total_kunjungan ELSE 0 END) as total_kunjungan,
                SUM(CASE WHEN visit_date BETWEEN ? AND ? THEN user_visit ELSE 0 END) as total_user_visit,
                SUM(CASE WHEN visit_date BETWEEN ? AND ? THEN outlet_visit ELSE 0 END) as total_outlet_visit,
                COUNT(DISTINCT CASE WHEN position LIKE '%SAM%' AND visit_date BETWEEN ? AND ? THEN nik END) as sam_count,
                COUNT(DISTINCT CASE WHEN position LIKE '%AM%' AND position NOT LIKE '%SAM%' AND visit_date BETWEEN ? AND ? THEN nik END) as am_count,
                COUNT(DISTINCT CASE WHEN (position LIKE '%MR%' OR position LIKE '%SR%') AND visit_date BETWEEN ? AND ? THEN nik END) as mr_sr_count
            ", [
                $startDate, $endDate,
                $startDate, $endDate,
                $startDate, $endDate,
                $startDate, $endDate,
                $startDate, $endDate,
                $startDate, $endDate,
                $startDate, $endDate,
            ])->first();
        } catch (\Exception $e) {
            Log::warning('Gagal query target aggregates: ' . $e->getMessage());

            return null;
        }
    }

    private function buildSummaryMetrics(
        $targetAgg,
        int $totalKunjunganActual,
        int $kunjunganUserActual,
        int $kunjunganOutletActual,
        string $startDate,
        string $endDate,
        $level,
        $outlet,
        $spesialist,
        ?User $user
    ): array {
        $totalSam = $targetAgg ? (int) $targetAgg->sam_count : 0;
        $totalAm = $targetAgg ? (int) $targetAgg->am_count : 0;
        $totalMrSr = $targetAgg ? (int) $targetAgg->mr_sr_count : 0;

        if ($totalSam === 0 && $totalAm === 0 && $totalMrSr === 0) {
            [$totalSam, $totalAm, $totalMrSr] = $this->scopedFallbackRoster($user);
        }

        $targetKunjungan = $targetAgg ? (float) $targetAgg->total_target : 0.0;
        $leaveConversion = $targetAgg ? (float) $targetAgg->total_leave : 0.0;

        $hasOutletOrSpecialist = (!empty($outlet) && $outlet !== 'All') || (!empty($spesialist) && $spesialist !== 'All');
        if (!$hasOutletOrSpecialist && $targetAgg && ($targetAgg->total_kunjungan > 0 || $targetAgg->total_target > 0)) {
            $totalKunjungan = (float) $targetAgg->total_kunjungan;
            $kunjunganUser = (float) $targetAgg->total_user_visit;
            $kunjunganOutlet = (float) $targetAgg->total_outlet_visit;
        } else {
            $totalKunjungan = (float) $totalKunjunganActual;
            $kunjunganUser = (float) $kunjunganUserActual;
            $kunjunganOutlet = (float) $kunjunganOutletActual;
        }

        $standardCallRate = 14.0;
        $totalFf = max($totalMrSr, 1);

        $levelStr = is_array($level) ? implode(',', $level) : (string) $level;
        if (strpos($levelStr, 'SAM') !== false) {
            $standardCallRate = 3.0;
            $totalFf = max($totalSam, 1);
        } elseif (strpos($levelStr, 'AM') !== false) {
            $standardCallRate = 7.0;
            $totalFf = max($totalAm, 1);
        }

        $periodDays = max(
            Carbon::parse($startDate)->startOfDay()->diffInDays(Carbon::parse($endDate)->startOfDay()) + 1,
            1
        );
        $callRate = round(($totalKunjungan / $periodDays) / $totalFf, 1);
        $diffVsStandar = $standardCallRate > 0 ? round((($callRate - $standardCallRate) / $standardCallRate) * 100, 1) : 0.0;

        $effectiveTarget = $targetKunjungan - $leaveConversion;
        if ($effectiveTarget > 0) {
            $achievement = round(($totalKunjungan / $effectiveTarget) * 100, 2);
        } else {
            $achievement = $totalKunjungan > 0 ? 100.0 : 0.0;
        }

        return [
            'total_sam'          => $totalSam,
            'total_am'           => $totalAm,
            'total_mr_sr'        => $totalMrSr,
            'target_kunjungan'   => $targetKunjungan,
            'leave_conversion'   => $leaveConversion,
            'total_kunjungan'    => $totalKunjungan,
            'kunjungan_user'     => $kunjunganUser,
            'kunjungan_outlet'   => $kunjunganOutlet,
            'call_rate'          => $callRate,
            'standard_call_rate' => $standardCallRate,
            'diff_vs_standar'    => $diffVsStandar,
            'achievement'        => $achievement,
        ];
    }

    private function scopedFallbackRoster(?User $user): array
    {
        $scopeNiks = $this->visitQuery->allowedScopeNiks($user);
        if (is_array($scopeNiks) && empty($scopeNiks)) {
            return [0, 0, 0];
        }

        $baseUsers = DB::table('users')->where('is_active', 1);
        if (is_array($scopeNiks)) {
            $baseUsers->whereIn('nik', $scopeNiks);
        }

        $sam = (clone $baseUsers)->where(function ($q) {
            $q->where('jabatan', 'like', '%SAM%')->orWhere('jabatan', 'like', '%SENIOR AREA MANAGER%');
        })->count();

        $am = (clone $baseUsers)->where(function ($q) {
            $q->where('jabatan', 'like', '%AM%')->orWhere('jabatan', 'like', '%AREA MANAGER%');
        })->where('jabatan', 'not like', '%SAM%')->where('jabatan', 'not like', '%SENIOR AREA MANAGER%')->count();

        $mrSr = (clone $baseUsers)->where(function ($q) {
            $q->where('jabatan', 'like', '%MR%')->orWhere('jabatan', 'like', '%SR%')->orWhere('jabatan', 'like', '%REPRESENTATIVE%');
        })->count();

        return [$sam, $am, $mrSr];
    }

    protected function emptySummary(): array
    {
        return [
            'total_sam'          => 0,
            'total_am'           => 0,
            'total_mr_sr'        => 0,
            'target_kunjungan'   => 0,
            'leave_conversion'   => 0,
            'total_kunjungan'    => 0,
            'kunjungan_user'     => 0,
            'kunjungan_outlet'   => 0,
            'call_rate'          => 0,
            'standard_call_rate' => 14.0,
            'diff_vs_standar'    => 0,
            'achievement'        => 0,
        ];
    }
}
