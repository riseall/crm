<?php

namespace App\Services;

use App\Http\Requests\DashboardFilterRequest;
use App\Http\Requests\SellingInFilterRequest;
use App\Http\Requests\StockFilterRequest;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PerformanceOverviewService
{
    private const PILAR_ORDER = [
        'Ethi-KOM',
        'Ethi-PROM',
        'OGB',
        'OTC',
        'ALKES',
        'TOLL IN',
        'EXPORT',
        'LAINNYA',
    ];

    private const CORE_PILARS = [
        'Ethi-KOM',
        'Ethi-PROM',
        'OGB',
    ];

    private DashboardService $dashboard;
    private SelloutQueryService $selloutQuery;
    private SellingInQueryService $sellingInQuery;
    private StockService $stock;

    public function __construct(
        DashboardService $dashboard,
        SelloutQueryService $selloutQuery,
        SellingInQueryService $sellingInQuery,
        StockService $stock
    ) {
        $this->dashboard = $dashboard;
        $this->selloutQuery = $selloutQuery;
        $this->sellingInQuery = $sellingInQuery;
        $this->stock = $stock;
    }

    /**
     * Kumpulkan payload lengkap Performance Overview (Selling Out, Selling In, Stock GPJ-Cabang).
     */
    public function getOverviewData(DashboardFilterRequest $request): array
    {
        $year = (int) $request->tahun();
        $month = (int) $request->bulan();
        $filterPilars = $this->normalizedFilterCanonicalPilars($request);

        $mtdStart = Carbon::parse($request->startDate())->startOfDay();
        $mtdEnd = Carbon::parse($request->endDate())->endOfDay();
        $ytdStart = Carbon::create($year, 1, 1)->startOfDay();
        $ytdEnd = $mtdEnd->copy();
        $yearStart = Carbon::create($year, 1, 1)->startOfDay();
        $yearEnd = Carbon::create($year, 12, 31)->endOfDay();

        $mtdReq = $this->makeDashboardSubRequest($request, $mtdStart->toDateString(), $mtdEnd->toDateString());
        $ytdReq = $this->makeDashboardSubRequest($request, $ytdStart->toDateString(), $ytdEnd->toDateString());
        $annualReq = $this->makeDashboardSubRequest($request, $yearStart->toDateString(), $yearEnd->toDateString());

        // Target TOP bersumber dari crm_top_marketing untuk Selling Out maupun Selling In.
        $topMonthly = $this->buildTopByMonth($annualReq);
        $topYtdByPilar = $this->buildTopByPilar($ytdReq);
        $topMtdByPilar = $this->buildTopByPilar($mtdReq);

        return [
            'meta' => [
                'tahun'        => $year,
                'bulan'        => $month,
                'ytd_label'    => $ytdStart->locale('id')->translatedFormat('d M Y') . ' - ' . $ytdEnd->locale('id')->translatedFormat('d M Y'),
                'mtd_label'    => $mtdStart->locale('id')->translatedFormat('d M Y') . ' - ' . $mtdEnd->locale('id')->translatedFormat('d M Y'),
            ],
            'selling_out' => $this->getSellingOutSection(
                $ytdReq,
                $mtdReq,
                $annualReq,
                $year,
                $ytdStart,
                $ytdEnd,
                $mtdStart,
                $mtdEnd,
                $topMonthly,
                $topYtdByPilar,
                $topMtdByPilar,
                $filterPilars
            ),
            'selling_in' => $this->getSellingInSection(
                $request,
                $year,
                $ytdStart,
                $ytdEnd,
                $mtdStart,
                $mtdEnd,
                $yearStart,
                $yearEnd,
                $topMonthly,
                $topYtdByPilar,
                $topMtdByPilar,
                $filterPilars
            ),
            'stock' => $this->getStockSection($request, $year, $month),
        ];
    }

    /**
     * Hitung persentase pencapaian dengan guard pembagian nol untuk PHP 7.4.
     */
    public function safeAch(float $realisasi, float $top): float
    {
        return $top > 0.0 ? round(($realisasi / $top) * 100, 2) : 0.0;
    }

    private function getSellingOutSection(
        DashboardFilterRequest $ytdReq,
        DashboardFilterRequest $mtdReq,
        DashboardFilterRequest $annualReq,
        int $year,
        Carbon $ytdStart,
        Carbon $ytdEnd,
        Carbon $mtdStart,
        Carbon $mtdEnd,
        array $topMonthly,
        array $topYtdByPilar,
        array $topMtdByPilar,
        array $filterPilars
    ): array {
        $ytdRealRows = $this->selloutQuery->baseChartQuery($ytdReq, [
            $ytdStart->toDateTimeString(),
            $ytdEnd->toDateTimeString(),
        ])
            ->selectRaw("COALESCE(NULLIF(TRIM(so.pilar_sub), ''), 'LAINNYA') as pilar, SUM(so.netto) as total_netto")
            ->groupByRaw("COALESCE(NULLIF(TRIM(so.pilar_sub), ''), 'LAINNYA')")
            ->get();

        $mtdRealRows = $this->selloutQuery->baseChartQuery($mtdReq, [
            $mtdStart->toDateTimeString(),
            $mtdEnd->toDateTimeString(),
        ])
            ->selectRaw("COALESCE(NULLIF(TRIM(so.pilar_sub), ''), 'LAINNYA') as pilar, SUM(so.netto) as total_netto")
            ->groupByRaw("COALESCE(NULLIF(TRIM(so.pilar_sub), ''), 'LAINNYA')")
            ->get();

        $ytdRealByPilar = $this->aggregatePilarTotals($ytdRealRows);
        $mtdRealByPilar = $this->aggregatePilarTotals($mtdRealRows);

        $annualChart = $this->dashboard->getChartPerBulan($annualReq);
        $mtdDailyChart = $this->dashboard->getChartPerHari($mtdReq);

        return $this->assembleSalesSection(
            $ytdRealByPilar,
            $mtdRealByPilar,
            $topYtdByPilar,
            $topMtdByPilar,
            [
                'labels'    => $annualChart['labels'] ?? [],
                'realisasi' => $annualChart['data'] ?? [],
                'top'       => array_values(array_map(fn($val) => round((float) $val), $topMonthly)),
                'period'    => (string) $year,
            ],
            [
                'labels'    => $mtdDailyChart['labels'] ?? [],
                'realisasi' => $mtdDailyChart['data'] ?? [],
                'top'       => $mtdDailyChart['top_data'] ?? [],
                'period'    => $mtdDailyChart['period'] ?? '',
            ],
            $filterPilars
        );
    }

    private function getSellingInSection(
        DashboardFilterRequest $baseRequest,
        int $year,
        Carbon $ytdStart,
        Carbon $ytdEnd,
        Carbon $mtdStart,
        Carbon $mtdEnd,
        Carbon $yearStart,
        Carbon $yearEnd,
        array $topMonthly,
        array $topYtdByPilar,
        array $topMtdByPilar,
        array $filterPilars
    ): array {
        $siReq = $this->makeSellingInRequest($baseRequest, $mtdStart->toDateString(), $mtdEnd->toDateString());
        $pilarExpr = $this->sellingInQuery->promoPilarSql('si.tr_promo');

        $ytdRealRows = $this->sellingInQuery->baseTransactionQuery($siReq, [
            $ytdStart->toDateString(),
            $ytdEnd->toDateString(),
        ])
            ->selectRaw("{$pilarExpr} as pilar, SUM(si.netto) as total_netto")
            ->groupByRaw($pilarExpr)
            ->get();

        $mtdRealRows = $this->sellingInQuery->baseTransactionQuery($siReq, [
            $mtdStart->toDateString(),
            $mtdEnd->toDateString(),
        ])
            ->selectRaw("{$pilarExpr} as pilar, SUM(si.netto) as total_netto")
            ->groupByRaw($pilarExpr)
            ->get();

        $ytdRealByPilar = $this->aggregatePilarTotals($ytdRealRows);
        $mtdRealByPilar = $this->aggregatePilarTotals($mtdRealRows);

        $monthlyRows = $this->sellingInQuery->baseTransactionQuery($siReq, [
            $yearStart->toDateString(),
            $yearEnd->toDateString(),
        ])
            ->selectRaw("MONTH(si.tr_eff_date) as bulan_num, SUM(si.netto) as total_netto")
            ->groupByRaw('MONTH(si.tr_eff_date)')
            ->get()
            ->keyBy('bulan_num');

        $realByMonth = [];
        for ($m = 1; $m <= 12; $m++) {
            $realByMonth[$m] = $monthlyRows->has($m) ? (float) $monthlyRows[$m]->total_netto : 0.0;
        }

        $dailyRows = $this->sellingInQuery->baseTransactionQuery($siReq, [
            $mtdStart->toDateString(),
            $mtdEnd->toDateString(),
        ])
            ->selectRaw('DATE(si.tr_eff_date) as tanggal, SUM(si.netto) as total_netto')
            ->groupByRaw('DATE(si.tr_eff_date)')
            ->get()
            ->keyBy('tanggal');

        $mtdTopTotal = array_sum($topMtdByPilar);

        return $this->assembleSalesSection(
            $ytdRealByPilar,
            $mtdRealByPilar,
            $topYtdByPilar,
            $topMtdByPilar,
            $this->buildMonthlyComparisonChart($realByMonth, $topMonthly, $year),
            $this->buildDailyCumulativeChart($dailyRows, $mtdTopTotal, $mtdStart, $mtdEnd),
            $filterPilars
        );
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
        $avgSoByDist = $this->getAverageSellout3Months($year, $month, $distNames);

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

        $lastUpdated = $this->latestStockUpdatedAt();
        $gpjRow = $sources->firstWhere('source', 'GPJ');
        $liveGpj = (float) ($gpjRow ? ($gpjRow['total_value'] ?? 0) : 0);
        $liveCabang = $totalValue;

        $chartMonthly = $this->buildStockMonthlyChart($year, $month, $lastUpdated, $liveGpj, $liveCabang, $request->filled('pilar'));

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
    private function getAverageSellout3Months(int $year, int $month, array $distributors): Collection
    {
        if (empty($distributors)) {
            return collect();
        }

        $targetDate = Carbon::create($year, $month, 1);
        $startDate = $targetDate->copy()->subMonths(2)->startOfMonth()->toDateString();
        $endDate = $targetDate->copy()->endOfMonth()->toDateString();

        return DB::connection('db_dwh')
            ->table('crm_sellout_summary')
            ->select(
                DB::raw('UPPER(dist) as distributor'),
                DB::raw('COALESCE(SUM(netto), 0) / 3 as avg_so_3m')
            )
            ->whereIn('dist', $distributors)
            ->whereBetween('tgl_faktur', [$startDate, $endDate])
            ->groupBy(DB::raw('UPPER(dist)'))
            ->get()
            ->keyBy('distributor');
    }

    private function buildStockMonthlyChart(
        int $year,
        int $activeMonth,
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

        // Fallback/overlay data terkini agar grafik langsung tampil jika snapshot bulan berjalan belum terisi atau filter pilar aktif.
        $liveMonth = $lastUpdated && (int) $lastUpdated->year === $year
            ? (int) $lastUpdated->month
            : $activeMonth;

        if ($hasPilarFilter || ($liveMonth >= 1 && $liveMonth <= 12 && $gpjSeries[$liveMonth] == 0.0 && $cabangSeries[$liveMonth] == 0.0)) {
            $targetMonth = $hasPilarFilter ? $activeMonth : $liveMonth;
            $gpjSeries[$targetMonth] = round($liveGpj);
            $cabangSeries[$targetMonth] = round($liveCabang);
        }

        return [
            'labels' => $this->monthLabels($year),
            'gpj'    => array_values($gpjSeries),
            'cabang' => array_values($cabangSeries),
            'period' => (string) $year,
        ];
    }

    private function buildTopByMonth(DashboardFilterRequest $annualRequest): array
    {
        $rows = $this->selloutQuery->topMarketingBaseQuery($annualRequest, false)
            ->select('top.bulan', DB::raw('COALESCE(SUM(top.val_net), 0) as total_top'))
            ->groupBy('top.bulan')
            ->get()
            ->keyBy('bulan');

        $result = [];
        for ($m = 1; $m <= 12; $m++) {
            $result[$m] = $rows->has($m) ? (float) $rows[$m]->total_top : 0.0;
        }

        return $result;
    }

    private function buildTopByPilar(DashboardFilterRequest $request): array
    {
        $rows = $this->selloutQuery->topMarketingBaseQuery($request, false)
            ->select(
                DB::raw("COALESCE(NULLIF(TRIM(top.pilar), ''), 'LAINNYA') as pilar"),
                DB::raw('COALESCE(SUM(top.val_net), 0) as total_top')
            )
            ->groupByRaw("COALESCE(NULLIF(TRIM(top.pilar), ''), 'LAINNYA')")
            ->get();

        $totals = [];
        foreach ($rows as $row) {
            $key = $this->selloutQuery->canonicalPilar($row->pilar);
            $totals[$key] = ($totals[$key] ?? 0.0) + (float) $row->total_top;
        }

        return $totals;
    }

    private function aggregatePilarTotals(Collection $rows): array
    {
        $totals = [];
        foreach ($rows as $row) {
            $key = $this->selloutQuery->canonicalPilar($row->pilar);
            $totals[$key] = ($totals[$key] ?? 0.0) + (float) $row->total_netto;
        }

        return $totals;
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

    private function buildDailyCumulativeChart(Collection $dailyRows, float $topTarget, Carbon $start, Carbon $end): array
    {
        $labels = [];
        $realData = [];
        $topData = [];
        $today = Carbon::today();
        $roundedTop = round($topTarget);
        $runningTotal = 0.0;

        $period = CarbonPeriod::create($start->copy()->startOfDay(), $end->copy()->startOfDay());
        foreach ($period as $date) {
            $key = $date->toDateString();
            $daily = $dailyRows->has($key) ? (float) $dailyRows[$key]->total_netto : 0.0;
            $runningTotal += $daily;

            $labels[] = $date->locale('id')->translatedFormat('d M');
            $topData[] = $roundedTop;
            $realData[] = $date->gt($today) ? null : round($runningTotal);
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

    private function latestStockUpdatedAt(): ?Carbon
    {
        $raw = DB::connection('db_dwh')
            ->table('crm_stock_summary')
            ->max('updated_at');

        return $raw ? Carbon::parse($raw) : null;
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

    private function makeDashboardSubRequest(DashboardFilterRequest $base, string $startDate, string $endDate): DashboardFilterRequest
    {
        $params = [
            'tahun'      => $base->tahun(),
            'bulan'      => $base->bulan(),
            'start_date' => $startDate,
            'end_date'   => $endDate,
        ];

        if ($base->filled('pilar')) {
            $params['pilar'] = $base->input('pilar');
        }

        return new DashboardFilterRequest($params);
    }

    private function makeSellingInRequest(DashboardFilterRequest $base, string $startDate, string $endDate): SellingInFilterRequest
    {
        $params = [
            'tahun'      => (int) $base->tahun(),
            'bulan'      => (int) $base->bulan(),
            'start_date' => $startDate,
            'end_date'   => $endDate,
        ];

        if ($base->filled('pilar')) {
            $params['pilar'] = collect((array) $base->input('pilar'))
                ->map(fn($p) => strtoupper(trim((string) $p)))
                ->values()
                ->all();
        }

        return new SellingInFilterRequest($params);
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
