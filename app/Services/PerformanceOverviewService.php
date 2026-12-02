<?php

namespace App\Services;

use App\Http\Requests\DashboardFilterRequest;
use App\Http\Requests\StockFilterRequest;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class PerformanceOverviewService
{
    private const PILAR_ORDER = [
        'ETHICOM',
        'ETHIPROM',
        'OGB',
        'OTC',
        'ALKES',
        'TOLL IN',
        'EXPORT',
        'LAINNYA',
    ];

    private const CORE_PILARS = [
        'ETHICOM',
        'ETHIPROM',
        'OGB',
    ];

    private SelloutQueryService $selloutQuery;
    private SellingInQueryService $sellingInQuery;
    private StockService $stock;

    public function __construct(
        SelloutQueryService $selloutQuery,
        SellingInQueryService $sellingInQuery,
        StockService $stock
    ) {
        $this->selloutQuery = $selloutQuery;
        $this->sellingInQuery = $sellingInQuery;
        $this->stock = $stock;
    }

    /**
     * Kumpulkan payload lengkap Performance Overview (Selling Out, Selling In, Stock GPJ-Cabang).
     */
    public function getOverviewData(DashboardFilterRequest $request): array
    {
        $period = $this->resolvePeriod($request);
        $topStats = $this->buildTopStats(
            $period['year'],
            (int) $period['mtdStart']->month,
            (int) $period['mtdEnd']->month,
            $request
        );

        return [
            'meta'        => $this->buildMeta($period),
            'selling_out' => $this->getSellingOutSection($request, $period, $topStats),
            'selling_in'  => $this->getSellingInSection($request, $period, $topStats),
            'stock'       => $this->getStockSection($request, $period['year'], $period['month']),
        ];
    }

    /**
     * Kumpulkan payload per section agar endpoint dapat dimuat paralel dari frontend.
     */
    public function getSectionData(DashboardFilterRequest $request, string $section): array
    {
        $period = $this->resolvePeriod($request);
        $meta = $this->buildMeta($period);

        switch ($section) {
            case 'selling_out':
                $topStats = $this->buildTopStats(
                    $period['year'],
                    (int) $period['mtdStart']->month,
                    (int) $period['mtdEnd']->month,
                    $request
                );

                return [
                    'meta'        => $meta,
                    'selling_out' => $this->getSellingOutSection($request, $period, $topStats),
                ];

            case 'selling_in':
                $topStats = $this->buildTopStats(
                    $period['year'],
                    (int) $period['mtdStart']->month,
                    (int) $period['mtdEnd']->month,
                    $request
                );

                return [
                    'meta'       => $meta,
                    'selling_in' => $this->getSellingInSection($request, $period, $topStats),
                ];

            case 'stock':
                return [
                    'meta'  => $meta,
                    'stock' => $this->getStockSection($request, $period['year'], $period['month']),
                ];

            default:
                return $this->getOverviewData($request);
        }
    }

    /**
     * Hitung persentase pencapaian dengan guard pembagian nol untuk PHP 7.4.
     */
    public function safeAch(float $realisasi, float $top): float
    {
        return $top > 0.0 ? round(($realisasi / $top) * 100, 2) : 0.0;
    }

    private function resolvePeriod(DashboardFilterRequest $request): array
    {
        $year = (int) $request->tahun();
        $month = (int) $request->bulan();

        $mtdStart = Carbon::parse($request->startDate())->startOfDay();
        $mtdEnd = Carbon::parse($request->endDate())->endOfDay();

        return [
            'year'         => $year,
            'month'        => $month,
            'mtdStart'     => $mtdStart,
            'mtdEnd'       => $mtdEnd,
            'ytdStart'     => Carbon::create($year, 1, 1)->startOfDay(),
            'ytdEnd'       => $mtdEnd->copy(),
            'yearStart'    => Carbon::create($year, 1, 1)->startOfDay(),
            'yearEnd'      => Carbon::create($year, 12, 31)->endOfDay(),
            'filterPilars' => $this->normalizedFilterCanonicalPilars($request),
        ];
    }

    private function buildMeta(array $period): array
    {
        return [
            'tahun'     => $period['year'],
            'bulan'     => $period['month'],
            'ytd_label' => $period['ytdStart']->locale('id')->translatedFormat('d M Y') . ' - ' . $period['ytdEnd']->locale('id')->translatedFormat('d M Y'),
            'mtd_label' => $period['mtdStart']->locale('id')->translatedFormat('d M Y') . ' - ' . $period['mtdEnd']->locale('id')->translatedFormat('d M Y'),
        ];
    }

    private function getSellingOutSection(DashboardFilterRequest $request, array $period, array $topStats): array
    {
        $ytdEndStr = $period['ytdEnd']->toDateTimeString();

        $annualRows = $this->selloutQuery->baseChartQuery($request, [
            $period['yearStart']->toDateTimeString(),
            $period['yearEnd']->toDateTimeString(),
        ])
            ->selectRaw(
                "MONTH(so.tgl_faktur) as bulan_num, " .
                "COALESCE(NULLIF(TRIM(so.pilar_sub), ''), 'LAINNYA') as pilar, " .
                "SUM(so.netto) as total_netto, " .
                "SUM(CASE WHEN so.tgl_faktur <= ? THEN so.netto ELSE 0 END) as ytd_netto",
                [$ytdEndStr]
            )
            ->groupByRaw("MONTH(so.tgl_faktur), COALESCE(NULLIF(TRIM(so.pilar_sub), ''), 'LAINNYA')")
            ->get();

        [$realByMonth, $ytdRealByPilar] = $this->accumulateAnnualRows($annualRows);

        $mtdDailyRows = $this->selloutQuery->baseChartQuery($request, [
            $period['mtdStart']->toDateTimeString(),
            $period['mtdEnd']->toDateTimeString(),
        ])
            ->selectRaw(
                "DATE(so.tgl_faktur) as tanggal, " .
                "COALESCE(NULLIF(TRIM(so.pilar_sub), ''), 'LAINNYA') as pilar, " .
                "SUM(so.netto) as total_netto"
            )
            ->groupByRaw("DATE(so.tgl_faktur), COALESCE(NULLIF(TRIM(so.pilar_sub), ''), 'LAINNYA')")
            ->get();

        [$dailyByDate, $mtdRealByPilar] = $this->accumulateDailyRows($mtdDailyRows);

        $mtdTopTotal = (float) array_sum($topStats['mtd_by_pilar']);

        return $this->assembleSalesSection(
            $ytdRealByPilar,
            $mtdRealByPilar,
            $topStats['ytd_by_pilar'],
            $topStats['mtd_by_pilar'],
            $this->buildMonthlyComparisonChart($realByMonth, $topStats['monthly'], $period['year']),
            $this->buildDailyChart($dailyByDate, $period['mtdStart'], $period['mtdEnd'], true, $mtdTopTotal),
            $period['filterPilars']
        );
    }

    private function getSellingInSection(DashboardFilterRequest $request, array $period, array $topStats): array
    {
        $rawPilars = $request->filled('pilar')
            ? collect((array) $request->input('pilar'))
                ->map(fn($p) => strtoupper(trim((string) $p)))
                ->values()
                ->all()
            : [];

        $mtdTopTotal = (float) array_sum($topStats['mtd_by_pilar']);

        try {
            $pilarExpr = $this->sellingInQuery->promoPilarSql('tr_promo');
            $nettoExpr = '(tr_price * (tr_qty * -1))';
            $ytdEndStr = $period['ytdEnd']->toDateTimeString();

            $annualRows = $this->sellingInQuery->directTransactionQuery([
                $period['yearStart']->toDateString(),
                $period['yearEnd']->toDateString(),
            ], $rawPilars)
                ->selectRaw(
                    "MONTH(tr_eff_date) as bulan_num, " .
                    "{$pilarExpr} as pilar, " .
                    "SUM({$nettoExpr}) as total_netto, " .
                    "SUM(CASE WHEN tr_eff_date <= ? THEN {$nettoExpr} ELSE 0 END) as ytd_netto",
                    [$ytdEndStr]
                )
                ->groupByRaw("MONTH(tr_eff_date), {$pilarExpr}")
                ->get();

            [$realByMonth, $ytdRealByPilar] = $this->accumulateAnnualRows($annualRows);

            $mtdDailyRows = $this->sellingInQuery->directTransactionQuery([
                $period['mtdStart']->toDateString(),
                $period['mtdEnd']->toDateString(),
            ], $rawPilars)
                ->selectRaw(
                    "DATE(tr_eff_date) as tanggal, " .
                    "{$pilarExpr} as pilar, " .
                    "SUM({$nettoExpr}) as total_netto"
                )
                ->groupByRaw("DATE(tr_eff_date), {$pilarExpr}")
                ->get();

            [$dailyByDate, $mtdRealByPilar] = $this->accumulateDailyRows($mtdDailyRows);

            return $this->assembleSalesSection(
                $ytdRealByPilar,
                $mtdRealByPilar,
                $topStats['ytd_by_pilar'],
                $topStats['mtd_by_pilar'],
                $this->buildMonthlyComparisonChart($realByMonth, $topStats['monthly'], $period['year']),
                $this->buildDailyChart($dailyByDate, $period['mtdStart'], $period['mtdEnd'], false, $mtdTopTotal),
                $period['filterPilars']
            );
        } catch (\Throwable $e) {
            Log::warning('PerformanceOverview Selling In error: ' . $e->getMessage(), [
                'tahun' => $period['year'],
                'bulan' => $period['month'],
            ]);

            $fallback = $this->assembleSalesSection(
                [],
                [],
                $topStats['ytd_by_pilar'],
                $topStats['mtd_by_pilar'],
                $this->buildMonthlyComparisonChart([], $topStats['monthly'], $period['year']),
                $this->buildDailyChart([], $period['mtdStart'], $period['mtdEnd'], false, $mtdTopTotal),
                $period['filterPilars']
            );
            $fallback['error'] = 'Data Selling In gagal dimuat karena gangguan koneksi database EIS.';

            return $fallback;
        }
    }

    private function accumulateAnnualRows(Collection $rows): array
    {
        $realByMonth = array_fill(1, 12, 0.0);
        $ytdRealByPilar = [];

        foreach ($rows as $row) {
            $m = (int) $row->bulan_num;
            if ($m >= 1 && $m <= 12) {
                $realByMonth[$m] += (float) $row->total_netto;
            }

            $pilar = $this->selloutQuery->canonicalPilar($row->pilar);
            $ytdRealByPilar[$pilar] = ($ytdRealByPilar[$pilar] ?? 0.0) + (float) $row->ytd_netto;
        }

        return [$realByMonth, $ytdRealByPilar];
    }

    private function accumulateDailyRows(Collection $rows): array
    {
        $dailyByDate = [];
        $mtdRealByPilar = [];

        foreach ($rows as $row) {
            $tanggal = (string) $row->tanggal;
            $val = (float) $row->total_netto;
            $dailyByDate[$tanggal] = ($dailyByDate[$tanggal] ?? 0.0) + $val;

            $pilar = $this->selloutQuery->canonicalPilar($row->pilar);
            $mtdRealByPilar[$pilar] = ($mtdRealByPilar[$pilar] ?? 0.0) + $val;
        }

        return [$dailyByDate, $mtdRealByPilar];
    }

    private function assembleSalesSection(
        array $ytdRealByPilar,
        array $mtdRealByPilar,
        array $topYtdByPilar,
        array $topMtdByPilar,
        array $chartYtd,
        array $chartMtd,
        array $filterPilars
    ): array {
        $ytdRealTotal = array_sum($ytdRealByPilar);
        $ytdTopTotal = array_sum($topYtdByPilar);
        $mtdRealTotal = array_sum($mtdRealByPilar);
        $mtdTopTotal = array_sum($topMtdByPilar);

        return [
            'cards' => [
                'netto_ytd' => round($ytdRealTotal, 2),
                'top_ytd'   => round($ytdTopTotal, 2),
                'ach_ytd'   => $this->safeAch($ytdRealTotal, $ytdTopTotal),
                'netto_mtd' => round($mtdRealTotal, 2),
                'top_mtd'   => round($mtdTopTotal, 2),
                'ach_mtd'   => $this->safeAch($mtdRealTotal, $mtdTopTotal),
            ],
            'chart_ytd' => $chartYtd,
            'chart_mtd' => $chartMtd,
            'table_ytd' => $this->buildPilarComparisonTable($ytdRealByPilar, $topYtdByPilar, $filterPilars),
            'table_mtd' => $this->buildPilarComparisonTable($mtdRealByPilar, $topMtdByPilar, $filterPilars),
        ];
    }

    private function getStockSection(DashboardFilterRequest $request, int $year, int $month): array
    {
        $stockReq = $this->makeStockRequest($request);
        $summary = $this->stock->getSummaryCards($stockReq);
        $sources = collect($this->stock->getPerSource($stockReq));

        // Pisahkan GPJ (gudang pabrik) dan distributor cabang (AAM, KFTD, METD).
        $cabangSources = $sources
            ->filter(fn($row) => strtoupper((string) ($row['source'] ?? '')) !== 'GPJ')
            ->values();

        $totalUnit = (float) $cabangSources->sum('total_stock');
        $totalValue = (float) $cabangSources->sum('total_value');

        $distNames = $cabangSources->pluck('source')->filter()->unique()->all();
        $avgSoByDist = $this->getAverageSellout3Months($request, $year, $month, $distNames);

        $totalAvgSo = 0.0;
        $tableRows = $cabangSources->map(function ($row) use ($avgSoByDist, &$totalAvgSo) {
            $dist = strtoupper((string) ($row['source'] ?? ''));
            $value = (float) ($row['total_value'] ?? 0);
            $avgSo = (float) (isset($avgSoByDist[$dist]) ? $avgSoByDist[$dist]->avg_so_3m : 0);
            $totalAvgSo += $avgSo;
            $idx = $value > 0 ? round($avgSo / $value, 2) : 0.0;

            return [
                'distributor' => (string) ($row['source'] ?? '-'),
                'unit'        => round((float) ($row['total_stock'] ?? 0), 2),
                'value_hjp'   => round($value, 2),
                'idx'         => $idx,
            ];
        })->all();

        $totalIdx = $totalValue > 0 ? round($totalAvgSo / $totalValue, 2) : 0.0;

        $lastUpdatedRaw = $sources->pluck('last_updated')->filter()->max();
        $lastUpdated = $lastUpdatedRaw ? Carbon::parse($lastUpdatedRaw) : null;
        $gpjRow = $sources->firstWhere('source', 'GPJ');
        $liveGpj = (float) ($gpjRow ? ($gpjRow['total_value'] ?? 0) : 0);
        $liveCabang = $totalValue;

        $chartMonthly = $this->buildStockMonthlyChart($year, $lastUpdated, $liveGpj, $liveCabang, $request->filled('pilar'));

        return [
            'chart_monthly' => $chartMonthly,
            'table_mtd'     => [
                'rows'  => $tableRows,
                'total' => [
                    'unit'      => round($totalUnit, 2),
                    'value_hjp' => round($totalValue, 2),
                    'idx'       => $totalIdx,
                ],
                'last_updated' => $lastUpdated ? $lastUpdated->format('d M Y H:i') : null,
            ],
            'warnings' => $summary['warnings'] ?? [],
        ];
    }

    /**
     * Hitung rata-rata penjualan Netto Selling Out selama 3 bulan terakhir per distributor.
     * Rumus Indeks Stock resmi: (Average penjualan SO selama 3 bulan (Netto) / Stock terakhir (hjp)).
     */
    private function getAverageSellout3Months(DashboardFilterRequest $request, int $year, int $month, array $distributors): Collection
    {
        if (empty($distributors)) {
            return collect();
        }

        $targetDate = Carbon::create($year, $month, 1);
        $startDate = $targetDate->copy()->subMonths(2)->startOfMonth()->toDateTimeString();
        $endDate = $targetDate->copy()->endOfMonth()->toDateTimeString();

        $query = DB::connection('db_dwh')
            ->table('crm_sellout_summary')
            ->select(
                DB::raw('UPPER(dist) as distributor'),
                DB::raw('COALESCE(SUM(netto), 0) / 3 as avg_so_3m')
            )
            ->whereIn('dist', $distributors)
            ->whereBetween('tgl_faktur', [$startDate, $endDate]);

        if ($request->filled('pilar')) {
            $pilars = array_map(
                'strtoupper',
                $this->selloutQuery->expandPilarFilterValues((array) $request->input('pilar'))
            );
            if (!empty($pilars)) {
                $query->whereIn(DB::raw('UPPER(TRIM(pilar_sub))'), $pilars);
            }
        }

        return $query->groupBy(DB::raw('UPPER(dist)'))
            ->get()
            ->keyBy('distributor');
    }

    private function buildStockMonthlyChart(
        int $year,
        ?Carbon $lastUpdated,
        float $liveGpj,
        float $liveCabang,
        bool $hasPilarFilter
    ): array {
        $gpjSeries = array_fill(1, 12, 0.0);
        $cabangSeries = array_fill(1, 12, 0.0);

        if (!$hasPilarFilter && Schema::connection('db_dwh')->hasTable('crm_stock_monthly_snapshots')) {
            $snapshotRows = DB::connection('db_dwh')
                ->table('crm_stock_monthly_snapshots')
                ->select(
                    'bulan',
                    DB::raw("SUM(CASE WHEN UPPER(source) = 'GPJ' THEN total_value ELSE 0 END) as gpj_val"),
                    DB::raw("SUM(CASE WHEN UPPER(source) <> 'GPJ' THEN total_value ELSE 0 END) as cabang_val")
                )
                ->where('tahun', $year)
                ->groupBy('bulan')
                ->get();

            foreach ($snapshotRows as $row) {
                $m = (int) $row->bulan;
                if ($m >= 1 && $m <= 12) {
                    $gpjSeries[$m] = round((float) $row->gpj_val);
                    $cabangSeries[$m] = round((float) $row->cabang_val);
                }
            }
        }

        // Overlay data live hanya pada tahun berjalan sesuai stempel waktu stock agar tahun historis tidak tertimpa data saat ini.
        if ($lastUpdated && (int) $lastUpdated->year === $year) {
            $liveMonth = (int) $lastUpdated->month;
            if ($liveMonth >= 1 && $liveMonth <= 12) {
                $gpjSeries[$liveMonth] = round($liveGpj);
                $cabangSeries[$liveMonth] = round($liveCabang);
            }
        }

        return [
            'labels' => $this->monthLabels($year),
            'gpj'    => array_values($gpjSeries),
            'cabang' => array_values($cabangSeries),
            'period' => (string) $year,
        ];
    }

    /**
     * Ambil dan cache target TOP setahun penuh dalam 1 query sehingga dapat dipakai paralel oleh Selling Out & Selling In.
     */
    private function buildTopStats(int $year, int $mtdStartMonth, int $mtdEndMonth, DashboardFilterRequest $request): array
    {
        $cacheKey = $this->selloutQuery->cacheKey(
            'po_top_v1',
            $request,
            "{$year}-{$mtdStartMonth}-{$mtdEndMonth}"
        );

        return Cache::remember($cacheKey, $this->selloutQuery->cacheTtl(), function () use ($year, $mtdStartMonth, $mtdEndMonth, $request) {
            $rows = $this->selloutQuery->topMarketingYearQuery($year, $request, true)
                ->select(
                    'top.bulan',
                    DB::raw("COALESCE(NULLIF(TRIM(top.pilar), ''), 'LAINNYA') as pilar"),
                    DB::raw('COALESCE(SUM(top.val_net), 0) as total_top')
                )
                ->groupBy('top.bulan', DB::raw("COALESCE(NULLIF(TRIM(top.pilar), ''), 'LAINNYA')"))
                ->get();

            $monthly = array_fill(1, 12, 0.0);
            $ytdByPilar = [];
            $mtdByPilar = [];

            foreach ($rows as $row) {
                $bulan = (int) $row->bulan;
                $val = (float) $row->total_top;
                $pilar = $this->selloutQuery->canonicalPilar($row->pilar);

                if ($bulan >= 1 && $bulan <= 12) {
                    $monthly[$bulan] += $val;
                }
                if ($bulan >= 1 && $bulan <= $mtdEndMonth) {
                    $ytdByPilar[$pilar] = ($ytdByPilar[$pilar] ?? 0.0) + $val;
                }
                if ($bulan >= $mtdStartMonth && $bulan <= $mtdEndMonth) {
                    $mtdByPilar[$pilar] = ($mtdByPilar[$pilar] ?? 0.0) + $val;
                }
            }

            return [
                'monthly'      => $monthly,
                'ytd_by_pilar' => $ytdByPilar,
                'mtd_by_pilar' => $mtdByPilar,
            ];
        });
    }

    private function buildPilarComparisonTable(array $realByPilar, array $topByPilar, array $filterPilars): array
    {
        $presentKeys = array_unique(array_merge(array_keys($realByPilar), array_keys($topByPilar)));
        $candidateKeys = !empty($filterPilars)
            ? array_values(array_unique(array_merge($filterPilars, $presentKeys)))
            : array_values(array_unique(array_merge(self::CORE_PILARS, $presentKeys)));

        // Urutkan sesuai PILAR_ORDER kanonik; pilar baru lain diurutkan alfabetis setelahnya.
        usort($candidateKeys, function (string $a, string $b) {
            $posA = array_search($a, self::PILAR_ORDER, true);
            $posB = array_search($b, self::PILAR_ORDER, true);
            if ($posA !== false && $posB !== false) {
                return $posA <=> $posB;
            }
            if ($posA !== false) {
                return -1;
            }
            if ($posB !== false) {
                return 1;
            }

            return strcmp($a, $b);
        });

        $rows = [];
        $totalReal = 0.0;
        $totalTop = 0.0;

        foreach ($candidateKeys as $pilar) {
            $real = (float) ($realByPilar[$pilar] ?? 0.0);
            $top = (float) ($topByPilar[$pilar] ?? 0.0);
            $isCore = in_array($pilar, self::CORE_PILARS, true);
            $isFiltered = in_array($pilar, $filterPilars, true);

            if (!$isCore && !$isFiltered && $real == 0.0 && $top == 0.0) {
                continue;
            }

            $totalReal += $real;
            $totalTop += $top;
            $rows[] = [
                'pilar'     => $pilar,
                'realisasi' => round($real, 2),
                'top'       => round($top, 2),
                'ach'       => $this->safeAch($real, $top),
            ];
        }

        return [
            'rows'  => $rows,
            'total' => [
                'realisasi' => round($totalReal, 2),
                'top'       => round($totalTop, 2),
                'ach'       => $this->safeAch($totalReal, $totalTop),
            ],
        ];
    }

    private function buildMonthlyComparisonChart(array $realByMonth, array $topByMonth, int $year): array
    {
        $realData = [];
        $topData = [];

        for ($m = 1; $m <= 12; $m++) {
            $realData[] = round((float) ($realByMonth[$m] ?? 0.0));
            $topData[] = round((float) ($topByMonth[$m] ?? 0.0));
        }

        return [
            'labels'    => $this->monthLabels($year),
            'realisasi' => $realData,
            'top'       => $topData,
            'period'    => (string) $year,
        ];
    }

    private function buildDailyChart(
        array $dailyByDate,
        Carbon $start,
        Carbon $end,
        bool $cumulative = false,
        ?float $topTarget = null
    ): array {
        $labels = [];
        $realData = [];
        $topData = [];

        $today = Carbon::today();
        $chartStart = $start->copy()->startOfDay();
        $chartEnd = $end->copy()->startOfDay();
        if ($chartStart->lte($today) && $chartEnd->gt($today)) {
            $chartEnd = $today->copy();
        }

        $roundedTop = $topTarget !== null ? round($topTarget) : null;
        $runningTotal = 0.0;
        $period = CarbonPeriod::create($chartStart, $chartEnd);

        foreach ($period as $date) {
            $key = $date->toDateString();
            $daily = (float) ($dailyByDate[$key] ?? 0.0);
            $value = $cumulative ? ($runningTotal += $daily) : $daily;

            $labels[] = $date->locale('id')->translatedFormat('d M');
            $realData[] = round($value);
            if ($roundedTop !== null) {
                $topData[] = $roundedTop;
            }
        }

        return [
            'labels'    => $labels,
            'realisasi' => $realData,
            'top'       => $topData,
            'period'    => $start->locale('id')->translatedFormat('d M Y') . ' - ' . $end->locale('id')->translatedFormat('d M Y'),
        ];
    }

    private function monthLabels(int $year): array
    {
        $labels = [];
        for ($m = 1; $m <= 12; $m++) {
            $labels[] = Carbon::create($year, $m, 1)->locale('id')->translatedFormat('M Y');
        }

        return $labels;
    }

    private function normalizedFilterCanonicalPilars(DashboardFilterRequest $request): array
    {
        if (!$request->filled('pilar')) {
            return [];
        }

        return collect((array) $request->input('pilar'))
            ->map(fn($p) => $this->selloutQuery->canonicalPilar((string) $p))
            ->unique()
            ->values()
            ->all();
    }

    private function makeStockRequest(DashboardFilterRequest $base): StockFilterRequest
    {
        $params = [];

        if ($base->filled('pilar')) {
            $params['pilar'] = $this->selloutQuery->expandPilarFilterValues((array) $base->input('pilar'));
        }

        return new StockFilterRequest($params);
    }
}
