<?php

namespace App\Http\Controllers;

use App\Models\CrmMstCust;
use App\Models\User;
use App\Services\DashboardService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VisitDetailController extends Controller
{
    /**
     * Halaman Utama: Monitoring Detail Kunjungan
     */
    public function index(Request $request, DashboardService $dashboardService)
    {
        $anggota = null;
        if ($request->has('nik')) {
            try {
                $data = $dashboardService->getAnggotaDetail($request->nik, $request);
                $anggota = isset($data['anggota']) ? $data['anggota'] : null;
            } catch (\Exception $e) {
                Log::warning('Gagal meload detail anggota di VisitDetailController: ' . $e->getMessage());
            }
        }

        // Tentukan default periode MTD (Month to Date)
        $defaultStartDate = Carbon::now()->startOfMonth()->toDateString();
        $defaultEndDate = Carbon::today()->toDateString();

        // Cek jika bulan ini belum ada data sama sekali, fallback ke bulan data terakhir yang tersedia
        try {
            $latestVisitDate = Cache::remember('dwh_latest_visit_date', 3600, function () use ($defaultStartDate, $defaultEndDate) {
                $hasData = DB::connection('db_dwh')
                    ->table('sfa_call_plan_dashboards')
                    ->whereBetween('visit_date', [$defaultStartDate, $defaultEndDate])
                    ->exists();

                if (!$hasData) {
                    return DB::connection('db_dwh')
                        ->table('sfa_call_plan_dashboards')
                        ->max('visit_date');
                }
                return $defaultEndDate;
            });

            if ($latestVisitDate && $latestVisitDate !== $defaultEndDate) {
                $latest = Carbon::parse($latestVisitDate);
                $defaultStartDate = $latest->copy()->startOfMonth()->toDateString();
                $defaultEndDate = $latest->toDateString();
            }
        } catch (\Exception $e) {
            Log::warning('Gagal cek max visit_date: ' . $e->getMessage());
        }

        // Daftar Divisi & Level sesuai spesifikasi
        $divisis = ['Ethical', 'OTC', 'OGB', 'Reguler'];
        $levels = ['SAM', 'AM', 'MR Ethical', 'MR OGB', 'MR Combo', 'SR OTC'];

        // Daftar Spesialist (Dokter & Segment Outlet)
        $spesialists = [
            'Anaesthetic',
            'Andrology',
            'Apotek',
            'Apoteker',
            'APT',
            'Bedah Syaraf',
            'Bidan',
            'BKKBN',
            'Cardiologist',
            'Dentist',
            'Dermatologist',
            'Digestive',
            'Digestive Surgeon',
            'Dinas',
            'Dinkes',
            'ENT',
            'GP',
            'HOS',
            'Hospital',
            'IHC',
            'INS',
            'Internist',
            'KFA',
            'Klinik',
            'LAB',
            'MMR',
            'Neurologist',
            'Obgyn',
            'Oncologist',
            'Ophthalmologist',
            'Oral Surgeon',
            'Orthodontist',
            'Orthopaedic',
            'PBF',
            'Pediatric',
            'Periodonsia',
            'Pharmacist',
            'PKM',
            'POL',
            'Psychiatrist',
            'Pulmonologist',
            'Puskesmas',
            'Radiologist',
            'RET',
            'Retailer',
            'RS',
            'RS.IHC',
            'RS.PEM',
            'RS.SWA',
            'RS.TNI-POL',
            'RS.UNIV',
            'Spesialis Anak',
            'Surgeon',
            'Surgery',
            'TDR',
            'TOB',
            'Urologi',
            'User',
            'Zuster'
        ];
        sort($spesialists);

        // Daftar Employee (Sales Force) dari users (Cached 1 jam)
        $employees = Cache::remember('crm_visit_filter_employees', 3600, function () {
            try {
                return DB::table('users')
                    ->where('is_active', 1)
                    ->select('nik', 'name')
                    ->orderBy('name')
                    ->get();
            } catch (\Exception $e) {
                return collect();
            }
        });

        // Daftar Outlet populer / terdata (Cached 1 jam)
        $outlets = Cache::remember('crm_visit_filter_outlets', 3600, function () {
            try {
                return DB::connection('db_dwh')
                    ->table('crm_mst_cust')
                    ->whereNotNull('nama_outlet')
                    ->where('nama_outlet', '!=', '')
                    ->select('id_konversi', 'nama_outlet')
                    ->orderBy('nama_outlet')
                    ->limit(500)
                    ->get();
            } catch (\Exception $e) {
                return collect();
            }
        });

        return view('page.visit-detail.index', [
            'pilars'           => ['ETHIPROM', 'ETHICOM', 'OGB', 'OTC'],
            'divisis'          => $divisis,
            'levels'           => $levels,
            'employees'        => $employees,
            'outlets'          => $outlets,
            'spesialists'      => $spesialists,
            'defaultStartDate' => $defaultStartDate,
            'defaultEndDate'   => $defaultEndDate,
            'anggota'          => $anggota,
            'initialNik'       => $request->nik
        ]);
    }

    /**
     * Endpoint Data: Monitoring Detail Kunjungan (Cards, Heatmap/Map, Tabel Detail)
     */
    public function getData(Request $request)
    {
        @ini_set('memory_limit', '512M');

        // 1. Resolusi rentang tanggal
        $resolvedDates = $this->resolveDateRange($request);
        $startDate = $resolvedDates[0];
        $endDate = $resolvedDates[1];

        $divisi = $request->get('divisi');
        $level = $request->get('level');
        $employee = $request->get('employee') ? $request->get('employee') : $request->get('nik');
        $outlet = $request->get('outlet');
        $spesialist = $request->get('spesialist');

        $user = auth()->user();
        $isGlobal = !$user || app(\App\Services\CoverageAccessService::class)->isGlobalAccessUser($user);
        $userScopeKey = $isGlobal ? '_global' : ('_u' . $user->nik . '_' . session('simulated_role', '') . '_' . session('simulated_coverage_id', ''));

        // Cache key unik per kombinasi filter & scope
        $cacheParams = md5(implode('|', [
            $startDate,
            $endDate,
            is_array($divisi) ? implode(',', $divisi) : ($divisi ? $divisi : ''),
            is_array($level) ? implode(',', $level) : ($level ? $level : ''),
            is_array($employee) ? implode(',', $employee) : ($employee ? $employee : ''),
            is_array($outlet) ? implode(',', $outlet) : ($outlet ? $outlet : ''),
            is_array($spesialist) ? implode(',', $spesialist) : ($spesialist ? $spesialist : ''),
            $userScopeKey,
        ]));
        $cacheKey = 'visit_detail_monitoring_v3_' . $cacheParams;
        $ttl = 600; // 10 menit

        $result = Cache::remember($cacheKey, $ttl, function () use ($startDate, $endDate, $divisi, $level, $employee, $outlet, $spesialist, $user) {
            try {
                // 2. Query target & roster sales force dari sfa_visit_target_achievements
                $targetAgg = $this->fetchTargetAggregates($startDate, $endDate, $divisi, $level, $employee, $user);

                // 3. Query kunjungan aktual dari sfa_call_plan_dashboards
                $query = DB::connection('db_dwh')
                    ->table('sfa_call_plan_dashboards')
                    ->whereBetween('visit_date', [$startDate, $endDate])
                    ->where('actual_approval_status', 'APPROVED')
                    ->where('visit_status', 'VISITED');

                // Terapkan pembatasan coverage level jabatan
                $this->applyUserCoverageScope($query, $user, 'pic_nik');

                // Pengecualian lokasi absensi kantor internal
                $query->where(function ($q) {
                    $q->whereNull('location_name')->orWhere('location_name', 'not like', '%KANTOR%');
                })->where(function ($q) {
                    $q->whereNull('outlet_name')->orWhere('outlet_name', 'not like', '%KANTOR%');
                })->where(function ($q) {
                    $q->whereNull('location_name')->orWhere('location_name', 'not like', 'PHAPROS%');
                })->where(function ($q) {
                    $q->whereNull('outlet_name')->orWhere('outlet_name', 'not like', 'PHAPROS%');
                });

                // Filter Level
                if (!empty($level) && $level !== 'All') {
                    $levelArr = array_filter((array) $level, function ($l) {
                        return !empty($l) && $l !== 'All';
                    });
                    if (!empty($levelArr)) {
                        $query->where(function ($q) use ($levelArr) {
                            foreach ($levelArr as $lvl) {
                                $q->orWhere(function ($sub) use ($lvl) {
                                    $this->applyLevelFilter($sub, $lvl);
                                });
                            }
                        });
                    }
                }

                // Filter Divisi
                if (!empty($divisi) && $divisi !== 'All') {
                    $divArr = array_filter((array) $divisi, function ($d) {
                        return !empty($d) && $d !== 'All';
                    });
                    if (!empty($divArr)) {
                        $query->where(function ($q) use ($divArr) {
                            foreach ($divArr as $d) {
                                $q->orWhere('pilar_name', 'like', '%' . $d . '%')
                                    ->orWhere('pic_nama', 'like', '%' . $d . '%');
                            }
                        });
                    }
                }

                // Filter Employee
                if (!empty($employee) && $employee !== 'All') {
                    $empArr = array_filter((array) $employee, function ($e) {
                        return !empty($e) && $e !== 'All';
                    });
                    if (!empty($empArr)) {
                        $niks = [];
                        $names = [];
                        foreach ($empArr as $emp) {
                            $cleanNik = ltrim($emp, '0');
                            if (is_numeric($cleanNik) || preg_match('/^[0-9A-Za-z]+$/', $emp)) {
                                $niks[] = $emp;
                                $niks[] = $cleanNik;
                            } else {
                                $names[] = $emp;
                            }
                        }
                        $query->where(function ($q) use ($niks, $names) {
                            if (!empty($niks)) {
                                $q->whereIn('pic_nik', array_unique($niks));
                            }
                            if (!empty($names)) {
                                foreach ($names as $nm) {
                                    $q->orWhere('pic_nama', 'like', '%' . $nm . '%');
                                }
                            }
                        });
                    }
                }

                // Filter Outlet
                if (!empty($outlet) && $outlet !== 'All') {
                    $outArr = array_filter((array) $outlet, function ($o) {
                        return !empty($o) && $o !== 'All';
                    });
                    if (!empty($outArr)) {
                        $query->whereIn('location_code', $outArr);
                    }
                }

                // Filter Spesialist (Dokter & Segment Outlet)
                if (!empty($spesialist) && $spesialist !== 'All') {
                    $specArr = array_filter((array) $spesialist, function ($s) {
                        return !empty($s) && $s !== 'All';
                    });
                    if (!empty($specArr)) {
                        $query->where(function ($q) use ($specArr) {
                            foreach ($specArr as $sp) {
                                $q->orWhere('customer_channel_name', 'like', '%' . $sp . '%');
                            }
                        });
                    }
                }

                $columns = [
                    'call_plan_id',
                    'visit_date',
                    'pic_nik',
                    'pic_nama',
                    'pic_jabatan',
                    'branch_name',
                    'branch_code',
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
                ];

                $rawVisits = $query->select($columns)->orderByDesc('visit_date')->get();

                // 4. Hitung Metrik & Strukturkan Respon
                return $this->formatMonitoringResponse($rawVisits, $targetAgg, $level, $outlet, $spesialist);
            } catch (\Exception $e) {
                Log::error('VisitDetailController::getData error: ' . $e->getMessage());
                return [
                    'summary'     => $this->emptySummary(),
                    'map_markers' => [],
                    'table_data'  => [],
                    'error'       => $e->getMessage()
                ];
            }
        });

        // 5. Client Search Filter untuk DataTables
        $search = $request->input('search.value');
        $tableData = isset($result['table_data']) ? $result['table_data'] : [];
        if (!empty($search)) {
            $needle = mb_strtolower(trim($search));
            $tableData = array_values(array_filter($tableData, function ($r) use ($needle) {
                return strpos(mb_strtolower(isset($r['employee']) ? $r['employee'] : ''), $needle) !== false
                    || strpos(mb_strtolower(isset($r['outlet']) ? $r['outlet'] : ''), $needle) !== false
                    || strpos(mb_strtolower(isset($r['user']) ? $r['user'] : ''), $needle) !== false
                    || strpos(mb_strtolower(isset($r['nik']) ? $r['nik'] : ''), $needle) !== false;
            }));
        }

        return response()->json([
            'status'          => 'success',
            'draw'            => (int) $request->input('draw', 1),
            'recordsTotal'    => count(isset($result['table_data']) ? $result['table_data'] : []),
            'recordsFiltered' => count($tableData),
            'summary'         => isset($result['summary']) ? $result['summary'] : $this->emptySummary(),
            'map_markers'     => isset($result['map_markers']) ? $result['map_markers'] : [],
            'table_data'      => $tableData,
            'filters'         => [
                'start_date' => $startDate,
                'end_date'   => $endDate,
            ]
        ]);
    }

    /**
     * Query agregasi target & roster employee dari sfa_visit_target_achievements
     */
    protected function fetchTargetAggregates(string $startDate, string $endDate, $divisi, $level, $employee, ?User $user = null)
    {
        try {
            // Target dihitung dari awal bulan s/d akhir bulan (tanggal 1 - 28/29/30/31, bukan MTD)
            $fullMonthStart = Carbon::parse($startDate)->startOfMonth()->toDateString();
            $fullMonthEnd = Carbon::parse($endDate)->endOfMonth()->toDateString();

            $targetQuery = DB::connection('db_dwh')
                ->table('sfa_visit_target_achievements')
                ->whereBetween('visit_date', [$fullMonthStart, $fullMonthEnd]);

            // Terapkan pembatasan coverage level jabatan
            $this->applyUserCoverageScope($targetQuery, $user, 'nik');

            if (!empty($employee) && $employee !== 'All') {
                $empArr = array_filter((array) $employee, function ($e) {
                    return !empty($e) && $e !== 'All';
                });
                if (!empty($empArr)) {
                    $niks = [];
                    $names = [];
                    foreach ($empArr as $emp) {
                        $cleanNik = ltrim($emp, '0');
                        if (is_numeric($cleanNik) || preg_match('/^[0-9A-Za-z]+$/', $emp)) {
                            $niks[] = $emp;
                            $niks[] = $cleanNik;
                        } else {
                            $names[] = $emp;
                        }
                    }
                    $targetQuery->where(function ($q) use ($niks, $names) {
                        if (!empty($niks)) {
                            $q->whereIn('nik', array_unique($niks));
                        }
                        if (!empty($names)) {
                            foreach ($names as $nm) {
                                $q->orWhere('employee', 'like', '%' . $nm . '%');
                            }
                        }
                    });
                }
            }

            if (!empty($level) && $level !== 'All') {
                $levelArr = array_filter((array) $level, function ($l) {
                    return !empty($l) && $l !== 'All';
                });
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
            }

            if (!empty($divisi) && $divisi !== 'All') {
                $divArr = array_filter((array) $divisi, function ($d) {
                    return !empty($d) && $d !== 'All';
                });
                if (!empty($divArr)) {
                    $targetQuery->where(function ($q) use ($divArr) {
                        foreach ($divArr as $d) {
                            $q->orWhere('employee', 'like', '%' . $d . '%')
                                ->orWhere('position', 'like', '%' . $d . '%');
                        }
                    });
                }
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
                $startDate,
                $endDate,
                $startDate,
                $endDate,
                $startDate,
                $endDate,
                $startDate,
                $endDate,
                $startDate,
                $endDate,
                $startDate,
                $endDate,
                $startDate,
                $endDate,
            ])->first();
        } catch (\Exception $e) {
            Log::warning('Gagal query target aggregates: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Hitung & format seluruh kartu KPI, titik heatmap/marker, dan tabel detail
     */
    protected function formatMonitoringResponse($rawVisits, $targetAgg, $level, $outlet = null, $spesialist = null): array
    {
        // 1. Roster Sales Force dari sfa_visit_target_achievements
        $totalSam = $targetAgg ? (int) $targetAgg->sam_count : 0;
        $totalAm = $targetAgg ? (int) $targetAgg->am_count : 0;
        $totalMrSr = $targetAgg ? (int) $targetAgg->mr_sr_count : 0;

        // Fallback jika target table kosong untuk roster (misal filter tidak ada di target table)
        if ($totalSam === 0 && $totalAm === 0 && $totalMrSr === 0) {
            $totalSam = DB::table('users')->where('is_active', 1)->where(function ($q) {
                $q->where('jabatan', 'like', '%SAM%')->orWhere('jabatan', 'like', '%SENIOR AREA MANAGER%');
            })->count();
            $totalAm = DB::table('users')->where('is_active', 1)->where(function ($q) {
                $q->where('jabatan', 'like', '%AM%')->orWhere('jabatan', 'like', '%AREA MANAGER%');
            })->count();
            $totalMrSr = DB::table('users')->where('is_active', 1)->where(function ($q) {
                $q->where('jabatan', 'like', '%MR%')->orWhere('jabatan', 'like', '%SR%')->orWhere('jabatan', 'like', '%REPRESENTATIVE%');
            })->count();
        }

        // 2. Metrik Operasional Kunjungan dari sfa_visit_target_achievements
        $targetKunjungan = $targetAgg ? (float) $targetAgg->total_target : 0.0;
        $leaveConversion = $targetAgg ? (float) $targetAgg->total_leave : 0.0;

        $totalKunjunganActual = count($rawVisits);
        $kunjunganUserActual = 0;
        $kunjunganOutletActual = 0;

        $mapMarkers = [];
        $tableData = [];

        foreach ($rawVisits as $row) {
            $isDoctor = (bool) ($row->is_doctor ? $row->is_doctor : false);
            if ($isDoctor) {
                $kunjunganUserActual++;
            } else {
                $kunjunganOutletActual++;
            }

            // Agregasi Map Markers (Inverted Heatmap & Popup Nama RS, Total Kunjungan, User Dokter)
            $lat = (float) ($row->visit_latitude ? $row->visit_latitude : 0);
            $lng = (float) ($row->visit_longitude ? $row->visit_longitude : 0);
            if (!empty($lat) && !empty($lng) && ($lat != 0.0 || $lng != 0.0)) {
                $locKey = !empty($row->location_code) ? $row->location_code : ($lat . '_' . $lng);
                $outletName = !empty($row->location_name) ? trim($row->location_name) : (!empty($row->outlet_name) ? trim($row->outlet_name) : 'Outlet');

                if (!isset($mapMarkers[$locKey])) {
                    $mapMarkers[$locKey] = [
                        'outlet_name'     => $outletName,
                        'latitude'        => $lat,
                        'longitude'       => $lng,
                        'total_kunjungan' => 0,
                        'users'           => [],
                    ];
                }

                $mapMarkers[$locKey]['total_kunjungan'] += 1;

                if ($isDoctor) {
                    $docName = trim((string) ($row->outlet_name ? $row->outlet_name : ''));
                    if ($docName !== '') {
                        $mapMarkers[$locKey]['users'][$docName] = true;
                    }
                }
            }

            // Format Baris Tabel Detail Kunjungan (format YY-MM-DD / Y-m-d)
            $formattedDate = !empty($row->visit_date) ? Carbon::parse($row->visit_date)->format('Y-m-d') : '-';
            $userName = !empty($row->outlet_name) ? trim($row->outlet_name) : '-';
            $locName = !empty($row->location_name) ? trim($row->location_name) : '-';
            $empName = !empty($row->pic_nama) ? trim($row->pic_nama) : ($row->pic_nik ? $row->pic_nik : '-');

            $tableData[] = [
                'call_plan_id'        => $row->call_plan_id ? $row->call_plan_id : null,
                'periode'             => $formattedDate,
                'visit_date'          => $row->visit_date ? $row->visit_date : '',
                'employee'            => $empName,
                'nik'                 => $row->pic_nik ? $row->pic_nik : '',
                'branch_name'         => $row->branch_name ? $row->branch_name : '',
                'outlet'              => $locName,
                'location_code'       => $row->location_code ? $row->location_code : '',
                'outlet_code'         => $row->outlet_code ? $row->outlet_code : '',
                'user'                => $userName,
                'is_doctor'           => $isDoctor,
                'specialist'          => !empty($row->customer_channel_name) ? trim($row->customer_channel_name) : '-',
                'pilar'               => $row->pilar_name ? $row->pilar_name : '-',
                'status'              => $row->actual_approval_status ? $row->actual_approval_status : 'APPROVED',
                'latitude'            => $lat,
                'longitude'           => $lng,
                'start_visit_time'    => $row->start_visit_time ? $row->start_visit_time : '',
                'end_visit_time'      => $row->end_visit_time ? $row->end_visit_time : '',
                'in_outlet_time'      => $row->in_outlet_time ? $row->in_outlet_time : '',
                'visit_resume'        => $row->visit_resume ? $row->visit_resume : '',
                'customer_discussion' => $row->customer_discussion ? $row->customer_discussion : '',
                'product_detailing'   => $row->product_detailing ? $row->product_detailing : '[]',
            ];
        }

        foreach ($mapMarkers as &$mm) {
            $mm['users'] = array_keys($mm['users']);
        }
        unset($mm);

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

        // 3. Kalkulasi Call Rate: ((Total Kunjungan MTD / 20) / Total FF MTD)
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

        $callRate = round(($totalKunjungan / 20) / $totalFf, 1);
        $diffVsStandar = $standardCallRate > 0 ? round((($callRate - $standardCallRate) / $standardCallRate) * 100, 1) : 0.0;

        // 4. Kalkulasi Achievement Sesuai Formula: Total Kunjungan / (Target - Leave Conversion) * 100%
        $effectiveTarget = $targetKunjungan - $leaveConversion;
        if ($effectiveTarget > 0) {
            $achievement = round(($totalKunjungan / $effectiveTarget) * 100, 2);
        } else {
            $achievement = $totalKunjungan > 0 ? 100.0 : 0.0;
        }

        return [
            'summary'     => [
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
            ],
            'map_markers' => array_values($mapMarkers),
            'table_data'  => $tableData,
        ];
    }

    /**
     * Helper template summary kosong
     */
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

    /**
     * Resolusi rentang tanggal dari request
     */
    protected function resolveDateRange(Request $request): array
    {
        if ($request->filled('start_date') && $request->filled('end_date')) {
            return [
                Carbon::parse($request->input('start_date'))->toDateString(),
                Carbon::parse($request->input('end_date'))->toDateString(),
            ];
        }

        if ($request->filled('visit_date')) {
            $date = Carbon::parse($request->input('visit_date'))->toDateString();
            return [$date, $date];
        }

        // Default MTD
        $startDate = Carbon::now()->startOfMonth()->toDateString();
        $endDate = Carbon::today()->toDateString();

        try {
            $latestVisitDate = Cache::remember('dwh_latest_visit_date', 3600, function () use ($startDate, $endDate) {
                $hasData = DB::connection('db_dwh')
                    ->table('sfa_call_plan_dashboards')
                    ->whereBetween('visit_date', [$startDate, $endDate])
                    ->exists();

                if (!$hasData) {
                    return DB::connection('db_dwh')
                        ->table('sfa_call_plan_dashboards')
                        ->max('visit_date');
                }
                return $endDate;
            });

            if ($latestVisitDate && $latestVisitDate !== $endDate) {
                $latest = Carbon::parse($latestVisitDate);
                $startDate = $latest->copy()->startOfMonth()->toDateString();
                $endDate = $latest->toDateString();
            }
        } catch (\Exception $e) {
            // Silence exception
        }

        return [$startDate, $endDate];
    }

    /**
     * Terapkan filter Level ke query builder
     */
    protected function applyLevelFilter($query, string $level): void
    {
        switch ($level) {
            case 'SAM':
                $query->where(function ($q) {
                    $q->where('pic_jabatan', 'SAM')->orWhere('pic_jabatan', 'like', '%SENIOR AREA MANAGER%');
                });
                break;
            case 'AM':
                $query->where(function ($q) {
                    $q->where('pic_jabatan', 'AM')->orWhere('pic_jabatan', 'like', '%AREA MANAGER%');
                });
                break;
            case 'MR Ethical':
                $query->where(function ($q) {
                    $q->where(function ($sq) {
                        $sq->where('pic_jabatan', 'MR')->orWhere('pic_jabatan', 'like', '%MEDICAL%');
                    })->where('pilar_name', 'like', '%ETHIC%');
                });
                break;
            case 'MR OGB':
                $query->where(function ($q) {
                    $q->where(function ($sq) {
                        $sq->where('pic_jabatan', 'MR')->orWhere('pic_jabatan', 'like', '%MEDICAL%');
                    })->where('pilar_name', 'like', '%OGB%');
                });
                break;
            case 'MR Combo':
                $query->where(function ($q) {
                    $q->where(function ($sq) {
                        $sq->where('pic_jabatan', 'MR')->orWhere('pic_jabatan', 'like', '%MEDICAL%');
                    })->where(function ($sq) {
                        $sq->where('pilar_name', 'like', '%COMBO%')
                            ->orWhere('pilar_name', 'like', '%ETHIC%')
                            ->orWhere('pilar_name', 'like', '%OGB%');
                    });
                });
                break;
            case 'SR OTC':
                $query->where(function ($q) {
                    $q->where('pic_jabatan', 'SR')
                        ->orWhere('pic_jabatan', 'like', '%SALES REP%')
                        ->orWhere('pilar_name', 'like', '%OTC%');
                });
                break;
        }
    }

    /**
     * Terapkan pembatasan wilayah (coverage/level jabatan) untuk pengguna non-global.
     *
     * @param \Illuminate\Database\Query\Builder $query
     * @param \App\Models\User|null $user
     * @param string $nikColumn
     * @return void
     */
    protected function applyUserCoverageScope($query, ?User $user = null, string $nikColumn = 'pic_nik'): void
    {
        $user = $user ?? auth()->user();
        if (!$user) {
            return;
        }

        $coverageAccess = app(\App\Services\CoverageAccessService::class);
        if ($coverageAccess->isGlobalAccessUser($user)) {
            return;
        }

        $roots = $coverageAccess->rootCoverages($user);
        if (!empty($roots)) {
            $allowedNiks = DB::connection('db_dwh')
                ->table('crm_mst_mappings')
                ->where(function ($q) use ($roots) {
                    foreach ($roots as $root) {
                        $q->orWhere('id_coverage', 'like', $root . '%');
                    }
                })
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->pluck('cov_nik')
                ->filter()
                ->unique()
                ->values()
                ->all();

            if (!($user && method_exists($user, 'isSimulatingRole') && $user->isSimulatingRole())) {
                $allowedNiks[] = $user->nik;
            }
            $cleanNiks = [];
            foreach ($allowedNiks as $nik) {
                if (!empty($nik)) {
                    $cleanNiks[] = $nik;
                    $cleanNiks[] = ltrim($nik, '0');
                }
            }
            if (empty($cleanNiks)) {
                $query->whereRaw('1=0');
            } else {
                $query->whereIn($nikColumn, array_unique($cleanNiks));
            }
        } else {
            if ($user && method_exists($user, 'isSimulatingRole') && $user->isSimulatingRole()) {
                $query->whereRaw('1=0');
            } else {
                $query->whereIn($nikColumn, [$user->nik, ltrim($user->nik, '0')]);
            }
        }
    }
}
