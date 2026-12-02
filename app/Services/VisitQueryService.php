<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VisitQueryService
{
    private const CONN_DWH = 'db_dwh';

    private CoverageAccessService $coverageAccess;
    private SelloutQueryService $selloutQuery;

    public function __construct(CoverageAccessService $coverageAccess, SelloutQueryService $selloutQuery)
    {
        $this->coverageAccess = $coverageAccess;
        $this->selloutQuery = $selloutQuery;
    }

    public function coverageAccess(): CoverageAccessService
    {
        return $this->coverageAccess;
    }

    public function selloutQuery(): SelloutQueryService
    {
        return $this->selloutQuery;
    }

    /**
     * Resolusi rentang tanggal dari request, fallback ke bulan data kunjungan terakhir.
     */
    public function resolveDateRange(Request $request): array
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

        $startDate = Carbon::now()->startOfMonth()->toDateString();
        $endDate = Carbon::today()->toDateString();

        try {
            $latestVisitDate = Cache::remember('dwh_latest_visit_date', 3600, function () use ($startDate, $endDate) {
                $hasData = DB::connection(self::CONN_DWH)
                    ->table('sfa_call_plan_dashboards')
                    ->whereBetween('visit_date', [$startDate, $endDate])
                    ->exists();

                if (!$hasData) {
                    return DB::connection(self::CONN_DWH)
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
            Log::warning('Gagal cek max visit_date: ' . $e->getMessage());
        }

        return [$startDate, $endDate];
    }

    /**
     * Siapkan data filter & header anggota ter-scope untuk halaman /visits dan /visit-details.
     */
    public function getPageFilterData(Request $request, DashboardService $dashboardService): array
    {
        $user = auth()->user();
        $anggota = $this->resolveRequestedSales($request, $dashboardService, $user);
        [$defaultStartDate, $defaultEndDate] = $this->resolveDateRange($request);

        $options = $this->selloutQuery->getDashboardFilterOptions($user);

        return [
            'divisis'          => ['Ethical', 'OTC', 'OGB', 'Reguler'],
            'levels'           => ['SAM', 'AM', 'MR Ethical', 'MR OGB', 'MR Combo', 'SR OTC'],
            'employees'        => $options['employees'] ?? [],
            'outlets'          => [],
            'defaultStartDate' => $defaultStartDate,
            'defaultEndDate'   => $defaultEndDate,
            'anggota'          => $anggota,
            'initialNik'       => $request->get('nik'),
        ];
    }

    public function resolveRequestedSales(Request $request, DashboardService $dashboardService, ?User $user = null): ?object
    {
        if (!$request->filled('nik')) {
            return null;
        }

        $targetNik = trim((string) $request->input('nik'));
        $user = $user ?: auth()->user();

        if ($user && !$this->coverageAccess->isGlobalAccessUser($user) && trim((string) $user->nik) !== $targetNik) {
            $targetCoverages = DB::connection(self::CONN_DWH)
                ->table('crm_mst_mappings')
                ->where('cov_nik', $targetNik)
                ->whereNull('deleted_at')
                ->pluck('id_coverage')
                ->filter()
                ->values();

            $canAccess = $targetCoverages->contains(function ($covId) use ($user) {
                return $this->coverageAccess->canAccessCoverage($user, (string) $covId);
            });

            if (!$canAccess) {
                abort(403, 'Anda tidak memiliki akses ke anggota ini.');
            }
        }

        try {
            $data = $dashboardService->getAnggotaDetail($targetNik, $request);

            return isset($data['anggota']) ? $data['anggota'] : null;
        } catch (\Exception $e) {
            Log::warning('Gagal meload detail anggota di VisitQueryService: ' . $e->getMessage());

            return null;
        }
    }

    public function userScopeKey(?User $user = null): string
    {
        $user = $user ?: auth()->user();
        if (!$user || $this->coverageAccess->isGlobalAccessUser($user)) {
            return '_global';
        }

        return '_u' . ($user->nik ?: $user->id) . '_' . session('simulated_role', '') . '_' . session('simulated_coverage_id', '');
    }

    /**
     * Kembalikan daftar NIK dalam scope user non-global (null berarti akses global tanpa filter).
     */
    public function allowedScopeNiks(?User $user = null): ?array
    {
        $user = $user ?: auth()->user();
        if (!$user || $this->coverageAccess->isGlobalAccessUser($user)) {
            return null;
        }

        $isSimulating = method_exists($user, 'isSimulatingRole') && $user->isSimulatingRole();
        $roots = $this->coverageAccess->rootCoverages($user);

        if (!empty($roots)) {
            $allowedNiks = DB::connection(self::CONN_DWH)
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

            if (!$isSimulating && !empty($user->nik)) {
                $allowedNiks[] = $user->nik;
            }

            return $this->expandNikFormats($allowedNiks);
        }

        if ($isSimulating || empty($user->nik)) {
            return [];
        }

        return $this->expandNikFormats([$user->nik]);
    }

    public function applyUserCoverageScope($query, ?User $user = null, string $nikColumn = 'pic_nik'): void
    {
        $cleanNiks = $this->allowedScopeNiks($user);
        if ($cleanNiks === null) {
            return;
        }

        if (empty($cleanNiks)) {
            $query->whereRaw('1=0');

            return;
        }

        $query->whereIn($nikColumn, $cleanNiks);
    }

    /**
     * Query dasar sfa_call_plan_dashboards terfilter periode, scope user, exclusion kantor, dan filter UI.
     */
    public function baseCallPlanQuery(Request $request, string $startDate, string $endDate, ?User $user = null): Builder
    {
        $query = DB::connection(self::CONN_DWH)
            ->table('sfa_call_plan_dashboards')
            ->whereBetween('visit_date', [$startDate, $endDate])
            ->where('actual_approval_status', 'APPROVED')
            ->where('visit_status', 'VISITED');

        $this->applyUserCoverageScope($query, $user, 'pic_nik');

        $query->where(function ($q) {
            $q->whereNull('location_name')->orWhere('location_name', 'not like', '%KANTOR%');
        })->where(function ($q) {
            $q->whereNull('outlet_name')->orWhere('outlet_name', 'not like', '%KANTOR%');
        })->where(function ($q) {
            $q->whereNull('location_name')->orWhere('location_name', 'not like', 'PHAPROS%');
        })->where(function ($q) {
            $q->whereNull('outlet_name')->orWhere('outlet_name', 'not like', 'PHAPROS%');
        });

        $level = $request->get('level');
        if (!empty($level) && $level !== 'All') {
            $levelArr = $this->cleanFilterArray($level);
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

        $divisi = $request->get('divisi');
        if (!empty($divisi) && $divisi !== 'All') {
            $divArr = $this->cleanFilterArray($divisi);
            if (!empty($divArr)) {
                $query->where(function ($q) use ($divArr) {
                    foreach ($divArr as $d) {
                        $this->applyDivisiFilter($q, $d, 'pilar_name');
                    }
                });
            }
        }

        $employee = $request->get('employee') ?: $request->get('nik');
        if (!empty($employee) && $employee !== 'All') {
            $empArr = $this->cleanFilterArray($employee);
            if (!empty($empArr)) {
                $this->applyEmployeeFilter($query, $empArr, 'pic_nik', 'pic_nama');
            }
        }

        $outlet = $request->get('outlet');
        if (!empty($outlet) && $outlet !== 'All') {
            $outArr = $this->cleanFilterArray($outlet);
            if (!empty($outArr)) {
                $query->whereIn('location_code', $outArr);
            }
        }

        $spesialist = $request->get('spesialist');
        if (!empty($spesialist) && $spesialist !== 'All') {
            $specArr = $this->cleanFilterArray($spesialist);
            if (!empty($specArr)) {
                $query->where(function ($q) use ($specArr) {
                    foreach ($specArr as $sp) {
                        $q->orWhere('customer_channel_name', 'like', '%' . $sp . '%');
                    }
                });
            }
        }

        return $query;
    }

    public function applyLevelFilter($query, string $level): void
    {
        switch ($level) {
            case 'SAM':
                $query->where(function ($q) {
                    $q->where('pic_jabatan', 'SAM')->orWhere('pic_jabatan', 'like', '%SENIOR AREA MANAGER%');
                });
                break;
            case 'AM':
                $query->where(function ($q) {
                    $q->where('pic_jabatan', 'AM')
                        ->orWhere(function ($sub) {
                            $sub->where('pic_jabatan', 'like', '%AREA MANAGER%')
                                ->where('pic_jabatan', 'not like', '%SENIOR AREA MANAGER%')
                                ->where('pic_jabatan', 'not like', '%SAM%');
                        });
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

    public function applyDivisiFilter($query, string $divisi, string $column = 'pilar_name'): void
    {
        $upper = strtoupper(trim($divisi));
        if ($upper === 'REGULER') {
            $query->orWhere($column, 'like', '%ETHIC%')
                ->orWhere($column, 'like', '%OGB%')
                ->orWhere($column, 'like', '%COMBO%')
                ->orWhere($column, 'like', '%REGULER%');

            return;
        }

        if ($upper === 'ETHICAL') {
            $query->orWhere($column, 'like', '%ETHIC%');

            return;
        }

        $query->orWhere($column, 'like', '%' . $divisi . '%');
    }

    public function applyEmployeeFilter($query, array $empArr, string $nikCol, string $nameCol): void
    {
        $niks = [];
        $names = [];

        foreach ($empArr as $emp) {
            $cleanNik = ltrim($emp, '0');
            if (is_numeric($cleanNik) || preg_match('/^[0-9A-Za-z._-]+$/', $emp)) {
                $niks[] = $emp;
                if ($cleanNik !== '') {
                    $niks[] = $cleanNik;
                }
            } else {
                $names[] = $emp;
            }
        }

        $query->where(function ($q) use ($niks, $names, $nikCol, $nameCol) {
            if (!empty($niks)) {
                $q->whereIn($nikCol, array_unique($niks));
            }
            if (!empty($names)) {
                foreach ($names as $nm) {
                    $q->orWhere($nameCol, 'like', '%' . $nm . '%');
                }
            }
        });
    }

    public function cleanFilterArray($raw): array
    {
        return array_values(array_filter((array) $raw, function ($val) {
            return $val !== null && $val !== '' && $val !== 'All';
        }));
    }

    /**
     * Ekspresi SQL standar untuk mendeteksi kunjungan user/dokter (is_doctor=1 atau gelar dr./sp.).
     */
    public function doctorConditionSql(): string
    {
        return "(COALESCE(is_doctor, 0) = 1 OR LOWER(COALESCE(outlet_name, '')) LIKE '%dr.%' OR LOWER(COALESCE(outlet_name, '')) LIKE '%sp.%')";
    }

    /**
     * Ambil daftar nama dokter unik per location_code dalam 1 query ringan untuk popup map marker.
     */
    public function fetchDoctorsByLocation(Builder $baseQuery): array
    {
        $rows = (clone $baseQuery)
            ->whereRaw($this->doctorConditionSql())
            ->whereNotNull('outlet_name')
            ->where('outlet_name', '!=', '')
            ->selectRaw('location_code, visit_latitude, visit_longitude, TRIM(outlet_name) as doc_name')
            ->distinct()
            ->get();

        $byLoc = [];
        foreach ($rows as $row) {
            $doc = trim((string) ($row->doc_name ?? ''));
            if ($doc === '') {
                continue;
            }

            $locCode = trim((string) ($row->location_code ?? ''));
            $key = $locCode !== ''
                ? $locCode
                : ((float) ($row->visit_latitude ?? 0) . '_' . (float) ($row->visit_longitude ?? 0));

            $byLoc[$key][$doc] = true;
        }

        return array_map('array_keys', $byLoc);
    }

    private function expandNikFormats(array $niks): array
    {
        $cleanNiks = [];
        foreach ($niks as $nik) {
            $trimmed = trim((string) $nik);
            if ($trimmed === '') {
                continue;
            }

            $cleanNiks[] = $trimmed;
            $stripped = ltrim($trimmed, '0');
            if ($stripped !== '') {
                $cleanNiks[] = $stripped;
            }
        }

        return array_values(array_unique($cleanNiks));
    }
}
