<?php

namespace App\Services;

use App\Http\Requests\SellingInFilterRequest;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * SellingInService
 *
 * Business logic dashboard Monitoring Selling In.
 */
class SellingInService
{
    private const NETTO_SQL = '(tr_price * (tr_qty * -1))';

    private SellingInQueryService $query;

    public function __construct(SellingInQueryService $query)
    {
        $this->query = $query;
    }

    // -------------------------------------------------------
    // SUMMARY CARDS
    // -------------------------------------------------------

    public function getSummaryCards(SellingInFilterRequest $request): array
    {
        return Cache::remember(
            $this->query->cacheKey('summary_v3', $request),
            $this->query->cacheTtl(),
            function () use ($request) {
                $currStartDate = $request->startDate();
                $currEndDate = $request->effectiveEndDate();
                $endDate = Carbon::parse($currEndDate);

                $ytdStart = $endDate->copy()->startOfYear()->toDateString();
                $ytdEnd = $endDate->toDateString();
                $lastYearYtdStart = $endDate->copy()->subYear()->startOfYear()->toDateString();
                $lastYearYtdEnd = $endDate->copy()->subYear()->toDateString();

                $combinedStart = $currStartDate < $ytdStart ? $currStartDate : $ytdStart;
                $combinedEnd = $currEndDate > $ytdEnd ? $currEndDate : $ytdEnd;

                $currRange = [
                    Carbon::parse($currStartDate)->startOfDay()->toDateTimeString(),
                    Carbon::parse($currEndDate)->endOfDay()->toDateTimeString(),
                ];
                $ytdRange = [
                    Carbon::parse($ytdStart)->startOfDay()->toDateTimeString(),
                    Carbon::parse($ytdEnd)->endOfDay()->toDateTimeString(),
                ];

                $summaryRow = $this->query->directRequestQuery($request, [$combinedStart, $combinedEnd])
                    ->selectRaw(
                        'COALESCE(SUM(CASE WHEN tr_eff_date BETWEEN ? AND ? THEN ' . self::NETTO_SQL . ' ELSE 0 END), 0) as curr_netto, ' .
                        'COALESCE(SUM(CASE WHEN tr_eff_date BETWEEN ? AND ? THEN ' . self::NETTO_SQL . ' ELSE 0 END), 0) as ytd_netto',
                        [$currRange[0], $currRange[1], $ytdRange[0], $ytdRange[1]]
                    )
                    ->first();

                $currNetto = (float) ($summaryRow->curr_netto ?? 0);
                $ytdNetto = (float) ($summaryRow->ytd_netto ?? 0);

                $prevNetto = (float) ($this->query->directRequestQuery(
                    $request,
                    $request->effectivePrevDateRange()
                )->sum(DB::raw(self::NETTO_SQL)) ?: 0);

                $lastYearYtdNetto = (float) ($this->query->directRequestQuery(
                    $request,
                    [$lastYearYtdStart, $lastYearYtdEnd]
                )->sum(DB::raw(self::NETTO_SQL)) ?: 0);

                return [
                    'total_netto'          => $currNetto,
                    'prev_netto'           => $prevNetto,
                    'diff_netto'           => $this->calcGrowth($currNetto, $prevNetto),
                    'ytd_netto'            => $ytdNetto,
                    'last_year_ytd_netto'  => $lastYearYtdNetto,
                    'ytd_growth'           => $this->calcGrowth($ytdNetto, $lastYearYtdNetto),
                    'ytd_period'           => Carbon::parse($ytdStart)->locale('id')->translatedFormat('d M Y')
                        . ' - ' . $endDate->locale('id')->translatedFormat('d M Y'),
                    'last_year_ytd_period' => Carbon::parse($lastYearYtdStart)->locale('id')->translatedFormat('d M Y')
                        . ' - ' . Carbon::parse($lastYearYtdEnd)->locale('id')->translatedFormat('d M Y'),
                ];
            }
        );
    }

    // -------------------------------------------------------
    // CHART: Tren harian
    // -------------------------------------------------------

    public function getChartPerHari(SellingInFilterRequest $request): array
    {
        return Cache::remember(
            $this->query->cacheKey('chart_hari_v2', $request),
            $this->query->cacheTtl(),
            function () use ($request) {
                $endDate = $request->effectiveEndDate();

                $results = $this->query->directRequestQuery($request, [$request->startDate(), $endDate])
                    ->selectRaw('DATE(tr_eff_date) as tanggal, SUM(' . self::NETTO_SQL . ') as total_netto')
                    ->groupByRaw('DATE(tr_eff_date)')
                    ->orderByRaw('DATE(tr_eff_date)')
                    ->get()
                    ->keyBy('tanggal');

                $labels = [];
                $data = [];

                foreach (CarbonPeriod::create($request->startDate(), $endDate) as $date) {
                    $key = $date->toDateString();
                    $labels[] = $date->locale('id')->translatedFormat('d M');
                    $data[] = round((float) ($results[$key]->total_netto ?? 0));
                }

                return [
                    'labels' => $labels,
                    'data'   => $data,
                    'period' => $this->periodLabel($request),
                ];
            }
        );
    }

    // -------------------------------------------------------
    // CHART: YTD per Bulan
    // -------------------------------------------------------

    public function getChartPerBulan(SellingInFilterRequest $request): array
    {
        return Cache::remember(
            $this->query->annualCacheKey('chart_bulan_v2', $request),
            $this->query->cacheTtl(),
            function () use ($request) {
                $year = (int) $request->tahun();
                $startOfYear = Carbon::create($year, 1, 1)->startOfDay()->toDateString();
                $endOfYear = Carbon::create($year, 12, 31)->endOfDay()->toDateString();

                $results = $this->query->directRequestQuery($request, [$startOfYear, $endOfYear])
                    ->selectRaw("DATE_FORMAT(tr_eff_date, '%Y-%m') as periode, SUM(" . self::NETTO_SQL . ') as total_netto')
                    ->groupByRaw("DATE_FORMAT(tr_eff_date, '%Y-%m')")
                    ->get()
                    ->keyBy('periode');

                $labels = [];
                $data = [];

                $period = CarbonPeriod::create(
                    Carbon::create($year, 1, 1)->startOfMonth(),
                    '1 month',
                    Carbon::create($year, 12, 1)->startOfMonth()
                );

                foreach ($period as $month) {
                    $key = $month->format('Y-m');
                    $labels[] = $month->locale('id')->translatedFormat('M Y');
                    $data[] = round((float) ($results[$key]->total_netto ?? 0));
                }

                return [
                    'labels' => $labels,
                    'data'   => $data,
                    'period' => (string) $year,
                ];
            }
        );
    }

    // -------------------------------------------------------
    // CHART: Distribusi per Pilar
    // -------------------------------------------------------

    public function getChartPerPilar(SellingInFilterRequest $request): array
    {
        return Cache::remember(
            $this->query->cacheKey('chart_pilar_v2', $request),
            $this->query->cacheTtl(),
            function () use ($request) {
                $pilarExpr = $this->query->promoPilarSql('tr_promo');

                $results = $this->query->directRequestQuery($request)
                    ->selectRaw("{$pilarExpr} as pilar, SUM(" . self::NETTO_SQL . ') as total_netto')
                    ->groupByRaw($pilarExpr)
                    ->get();

                $grouped = [];
                foreach ($results as $row) {
                    $raw = strtoupper(trim((string) $row->pilar));
                    $label = strpos($raw, 'LAINNYA') === 0 || $raw === '' ? 'LAINNYA' : $raw;
                    $grouped[$label] = ($grouped[$label] ?? 0.0) + (float) $row->total_netto;
                }

                arsort($grouped);
                $total = array_sum($grouped) ?: 1;

                $labels = array_keys($grouped);
                $data = array_values(array_map(fn($v) => round($v), $grouped));
                $pct = array_values(array_map(fn($v) => round(($v / $total) * 100, 1), $grouped));

                return [
                    'labels' => $labels,
                    'data'   => $data,
                    'pct'    => $pct,
                ];
            }
        );
    }

    // -------------------------------------------------------
    // TOP PM
    // -------------------------------------------------------

    public function getTopPm(SellingInFilterRequest $request, int $limit = 10): array
    {
        return Cache::remember(
            $this->query->cacheKey('top_pm_v2', $request, (string) $limit),
            $this->query->cacheTtl(),
            function () use ($request, $limit) {
                $pilarExpr = $this->query->promoPilarSql('tr_promo');

                $partRows = $this->query->directRequestQuery($request)
                    ->selectRaw("tr_part, SUM(" . self::NETTO_SQL . ") as total_netto, MAX({$pilarExpr}) as promo_pilar")
                    ->groupBy('tr_part')
                    ->get();

                if ($partRows->isEmpty()) {
                    return [];
                }

                $parts = $partRows->pluck('tr_part')->filter()->unique()->values()->all();
                $pmByPart = $this->query->activePmByParts($parts);

                $grouped = [];
                foreach ($partRows as $row) {
                    $pm = $pmByPart->get($row->tr_part);
                    if (!$pm) {
                        continue;
                    }

                    $key = $pm->pm_key;
                    if (!isset($grouped[$key])) {
                        $promoRaw = strtoupper(trim((string) $row->promo_pilar));
                        $fallbackPilar = strpos($promoRaw, 'LAINNYA') === 0 ? 'LAINNYA' : $promoRaw;
                        $covPilar = strtoupper(trim((string) $pm->cov_pilar));
                        $pilar = ($covPilar !== '' && $covPilar !== 'ETHICAL')
                            ? $this->query->canonicalPilar($covPilar)
                            : ($fallbackPilar !== '' ? $fallbackPilar : 'EXPORT');

                        $grouped[$key] = [
                            'nik'         => $pm->nik,
                            'name'        => $pm->name,
                            'pilar'       => $pilar,
                            'total_netto' => 0.0,
                            'skus'        => [],
                        ];
                    }

                    $grouped[$key]['total_netto'] += (float) $row->total_netto;
                    $grouped[$key]['skus'][$row->tr_part] = true;
                }

                if (empty($grouped)) {
                    return [];
                }

                usort($grouped, fn($a, $b) => $b['total_netto'] <=> $a['total_netto']);
                $top = array_slice($grouped, 0, $limit);
                $max = max(array_column($top, 'total_netto')) ?: 1;

                return array_values(array_map(function ($item) use ($max) {
                    return [
                        'nik'         => $item['nik'],
                        'name'        => $item['name'],
                        'pilar'       => $item['pilar'],
                        'total_netto' => round((float) $item['total_netto']),
                        'total_sku'   => count($item['skus']),
                        'pct_of_max'  => round(($item['total_netto'] / $max) * 100, 1),
                    ];
                }, $top));
            }
        );
    }

    // -------------------------------------------------------
    // TOP PRODUK
    // -------------------------------------------------------

    public function getTopProduk(SellingInFilterRequest $request, int $limit = 10): array
    {
        return Cache::remember(
            $this->query->cacheKey('top_produk_v2', $request, (string) $limit),
            $this->query->cacheTtl(),
            function () use ($request, $limit) {
                $pilarExpr = $this->query->promoPilarSql('tr_promo');

                $allProducts = $this->query->directRequestQuery($request)
                    ->selectRaw("
                        tr_part as kode,
                        COALESCE(NULLIF(MAX(TRIM(CONCAT_WS(' ', tr_desc1, tr_desc2))), ''), tr_part) as nama,
                        MAX({$pilarExpr}) as pilar,
                        SUM(" . self::NETTO_SQL . ") as total_netto,
                        SUM(tr_qty) as total_qty
                    ")
                    ->groupBy('tr_part')
                    ->orderByDesc('total_netto')
                    ->get();

                $totalAll = (float) ($allProducts->sum('total_netto') ?: 1);

                return $allProducts
                    ->take($limit)
                    ->map(function ($r) use ($totalAll) {
                        $rawPilar = strtoupper(trim((string) $r->pilar));
                        $pilar = strpos($rawPilar, 'LAINNYA') === 0 ? 'LAINNYA' : $rawPilar;

                        return [
                            'kode'        => $r->kode,
                            'nama'        => $r->nama,
                            'pilar'       => $pilar,
                            'total_netto' => round((float) $r->total_netto),
                            'total_qty'   => round((float) $r->total_qty),
                            'pct'         => round(((float) $r->total_netto / $totalAll) * 100, 1),
                        ];
                    })
                    ->values()
                    ->toArray();
            }
        );
    }

    // -------------------------------------------------------
    // TABEL DETAIL — DataTables server-side
    // -------------------------------------------------------

    public function getTableDetail(SellingInFilterRequest $request): array
    {
        $draw = (int) $request->get('draw', 1);
        $start = max((int) $request->get('start', 0), 0);
        $length = (int) $request->get('length', 25);

        $searchParam = $request->input('search');
        $search = is_array($searchParam)
            ? trim((string) ($searchParam['value'] ?? ''))
            : trim((string) $searchParam);

        $baseQuery = $this->query->directRequestQuery($request);
        $total = (clone $baseQuery)->count();

        $filteredQuery = clone $baseQuery;
        if ($search !== '') {
            $pmParts = $this->query->partsMatchingPmSearch($search);
            $pilarExpr = $this->query->promoPilarSql('tr_promo');

            $filteredQuery->where(function ($q) use ($search, $pmParts, $pilarExpr) {
                $q->where('tr_part', 'like', "%{$search}%")
                    ->orWhereRaw("TRIM(CONCAT_WS(' ', tr_desc1, tr_desc2)) like ?", ["%{$search}%"])
                    ->orWhereRaw("{$pilarExpr} like ?", ["%{$search}%"]);

                if (!empty($pmParts)) {
                    $q->orWhereIn('tr_part', $pmParts);
                }
            });
        }

        $filtered = $search !== '' ? (clone $filteredQuery)->count() : $total;

        $orderParam = $request->input('order');
        $orderCol = is_array($orderParam) && isset($orderParam[0]['column'])
            ? (int) $orderParam[0]['column']
            : 8;
        $orderDir = is_array($orderParam) && strtolower((string) ($orderParam[0]['dir'] ?? 'desc')) === 'asc'
            ? 'asc'
            : 'desc';

        $rowsQuery = $filteredQuery->selectRaw("
            tr_eff_date as tanggal,
            tr_part as kode_produk,
            COALESCE(NULLIF(TRIM(CONCAT_WS(' ', tr_desc1, tr_desc2)), ''), tr_part) as nama_produk,
            " . $this->query->promoPilarSql('tr_promo') . " as pilar,
            '-' as promotion_group,
            tr_price as harga,
            tr_qty as qty,
            " . self::NETTO_SQL . ' as netto
        ');

        switch ($orderCol) {
            case 1:
                $rowsQuery->orderBy('tr_eff_date', $orderDir);
                break;
            case 2:
            case 5:
                $rowsQuery->orderBy('tr_part', $orderDir);
                break;
            case 3:
                $rowsQuery->orderBy('tr_desc1', $orderDir);
                break;
            case 4:
                $rowsQuery->orderBy('tr_promo', $orderDir);
                break;
            case 6:
                $rowsQuery->orderBy('tr_qty', $orderDir);
                break;
            case 7:
                $rowsQuery->orderBy('tr_price', $orderDir);
                break;
            default:
                $rowsQuery->orderByRaw(self::NETTO_SQL . ' ' . $orderDir);
                break;
        }

        $rowsQuery->offset($start);
        if ($length > 0) {
            $rowsQuery->limit($length);
        }

        $rows = $rowsQuery->get();
        $pmByPart = $this->query->activePmByParts(
            $rows->pluck('kode_produk')->filter()->unique()->values()->all()
        );

        $records = $rows->map(function ($row) use ($pmByPart) {
            $pm = $pmByPart->get($row->kode_produk);
            $rawPilar = strtoupper(trim((string) $row->pilar));
            $row->pilar = strpos($rawPilar, 'LAINNYA') === 0 ? 'LAINNYA' : $rawPilar;
            $row->pm_name = $pm ? $pm->name : '-';
            $row->pm_nik = $pm ? $pm->nik : '-';

            return $row;
        })->all();

        return [
            'draw'            => $draw,
            'recordsTotal'    => $total,
            'recordsFiltered' => $filtered,
            'data'            => $records,
        ];
    }

    // -------------------------------------------------------
    // HELPER PRIVATE
    // -------------------------------------------------------

    private function calcGrowth(float $curr, float $prev): float
    {
        if ($prev > 0) {
            return round((($curr - $prev) / $prev) * 100, 2);
        }

        return $curr > 0 ? 100.0 : 0.0;
    }

    private function periodLabel(SellingInFilterRequest $request): string
    {
        $start = Carbon::parse($request->startDate())->locale('id')->translatedFormat('d M Y');
        $end = Carbon::parse($request->effectiveEndDate())->locale('id')->translatedFormat('d M Y');

        return $start . ' - ' . $end;
    }
}
