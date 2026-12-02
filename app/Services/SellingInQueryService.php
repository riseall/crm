<?php

namespace App\Services;

use App\Http\Requests\SellingInFilterRequest;
use App\Models\MPart;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class SellingInQueryService
{
    private const CONN_EIS  = 'db_eis';
    private const CONN_DWH  = 'db_dwh';
    private const CACHE_TTL = 300;
    private const PILAR_MAP = [
        'ETHICOM'   => 'ETHICOM',
        'ETHI-KOM'  => 'ETHICOM',
        'ETHI KOM'  => 'ETHICOM',
        'ETHIPROM'  => 'ETHIPROM',
        'ETHI-PROM' => 'ETHIPROM',
        'ETHI PROM' => 'ETHIPROM',
        'OGB'       => 'OGB',
        'GENERIK'   => 'OGB',
        'OTC'       => 'OTC',
        'ALKES'     => 'ALKES',
        'TOLL IN'   => 'TOLL IN',
        'EXPORT'    => 'EXPORT',
    ];

    public function promoPilarSql(string $column): string
    {
        $value = "CAST(TRIM({$column}) AS UNSIGNED)";

        return "CASE
            WHEN {$value} IN (101, 102, 103, 104, 105) THEN 'OTC'
            WHEN {$value} IN (206, 207, 208, 209) THEN 'ETHIPROM'
            WHEN {$value} IN (311, 312, 313, 314, 315, 316, 317, 318, 319) THEN 'OGB'
            WHEN {$value} IN (417, 418, 419, 420) THEN 'ETHICOM'
            WHEN {$value} = 510 THEN 'ALKES'
            WHEN {$value} IN (610, 611, 612, 613, 614) THEN 'TOLL IN'
            WHEN {$value} = 700 THEN 'EXPORT'
            ELSE CONCAT('LAINNYA ', {$value})
        END";
    }

    public function canonicalPilar(?string $pilar): string
    {
        $upper = strtoupper(trim((string) $pilar));
        if ($upper === '') {
            return 'EXPORT';
        }

        return self::PILAR_MAP[$upper] ?? $upper;
    }

    private function normalizePilarValue(?string $pilar): ?string
    {
        if ($pilar === null || trim($pilar) === '') {
            return 'EXPORT';
        }

        return strtoupper(trim($pilar));
    }

    private function normalizeDateRange(array $dateRange): array
    {
        return [
            Carbon::parse($dateRange[0])->startOfDay()->toDateTimeString(),
            Carbon::parse($dateRange[1])->endOfDay()->toDateTimeString(),
        ];
    }

    public function cacheTtl(): int
    {
        return self::CACHE_TTL;
    }

    public function cacheKey(string $prefix, SellingInFilterRequest $request, ?string $extra = null): string
    {
        return 'selling_in:' . $prefix . ':' . md5(implode('|', [
            SelloutQueryService::cacheVersion('sellout'),
            $request->startDate(),
            $request->endDate(),
            json_encode($request->get('pilar', [])),
            json_encode($request->get('product', [])),
            json_encode($request->get('pm', [])),
            $extra ?? '',
        ]));
    }

    public function annualCacheKey(string $prefix, SellingInFilterRequest $request, ?string $extra = null): string
    {
        return 'selling_in:' . $prefix . ':' . md5(implode('|', [
            SelloutQueryService::cacheVersion('sellout'),
            $request->tahun(),
            json_encode($request->get('pilar', [])),
            json_encode($request->get('product', [])),
            json_encode($request->get('pm', [])),
            $extra ?? '',
        ]));
    }

    /**
     * Query langsung ph_tr_hist tanpa derived table fromSub agar index tr_eff_date terpakai penuh.
     */
    public function directTransactionQuery(
        array $dateRange,
        array $pilars = [],
        array $products = [],
        array $pms = []
    ): Builder {
        [$start, $end] = $this->normalizeDateRange($dateRange);

        $query = DB::connection(self::CONN_EIS)
            ->table('ph_tr_hist')
            ->whereBetween('tr_eff_date', [$start, $end]);

        if (!empty($pilars)) {
            $normalized = collect($pilars)
                ->map(fn($p) => $this->normalizePilarValue((string) $p))
                ->unique()
                ->values()
                ->all();

            if (!empty($normalized)) {
                $query->whereIn(DB::raw($this->promoPilarSql('tr_promo')), $normalized);
            }
        }

        if (!empty($products)) {
            $query->whereIn('tr_part', array_values($products));
        }

        if (!empty($pms)) {
            $parts = $this->getPartsByPm(array_values($pms));
            $query->whereIn('tr_part', !empty($parts) ? $parts : ['__no_match__']);
        }

        return $query;
    }

    public function directRequestQuery(SellingInFilterRequest $request, ?array $dateRange = null): Builder
    {
        return $this->directTransactionQuery(
            $dateRange ?? [$request->startDate(), $request->endDate()],
            (array) $request->input('pilar', []),
            (array) $request->input('product', []),
            (array) $request->input('pm', [])
        );
    }

    /**
     * Opsi filter Produk & PM aktif untuk komponen <x-filter-bar> pada halaman Selling In.
     */
    public function getFilterOptions(): array
    {
        $cacheKey = 'selling_in:filter_options:' . SelloutQueryService::cacheVersion('options');

        return Cache::remember($cacheKey, self::CACHE_TTL, function () {
            $products = MPart::select('pt_ph as value', DB::raw('MIN(pt_desc) as label'))
                ->whereNotNull('pt_ph')
                ->where('pt_ph', '!=', '')
                ->groupBy('pt_ph')
                ->orderBy('label')
                ->get()
                ->map(fn($p) => [
                    'value' => (string) $p->value,
                    'label' => trim((string) $p->label) !== '' ? "{$p->value} - {$p->label}" : (string) $p->value,
                ])
                ->values()
                ->all();

            $pmRows = DB::connection(self::CONN_DWH)
                ->table('crm_mst_mappings')
                ->where('cov_level_desc', 'PM')
                ->where('is_active', 1)
                ->whereNull('deleted_at')
                ->whereNotNull('cov_nik')
                ->where('cov_nik', '!=', '')
                ->get(['cov_nik', 'cov_desc']);

            $niks = $pmRows->pluck('cov_nik')->map(fn($v) => trim((string) $v))->filter()->unique()->values()->all();
            $users = !empty($niks)
                ? User::whereIn('nik', $niks)->pluck('name', 'nik')->all()
                : [];

            $pms = $pmRows
                ->groupBy(fn($row) => trim((string) $row->cov_nik))
                ->map(function ($group, $nik) use ($users) {
                    $first = $group->first();
                    $name = (isset($users[$nik]) && trim((string) $users[$nik]) !== '')
                        ? trim((string) $users[$nik])
                        : (trim((string) ($first ? $first->cov_desc : '')) ?: $nik);

                    return [
                        'value' => (string) $nik,
                        'label' => $name,
                    ];
                })
                ->sort(fn($a, $b) => strcasecmp($a['label'], $b['label']))
                ->values()
                ->all();

            return [
                'products' => $products,
                'pms'      => $pms,
            ];
        });
    }

    /**
     * Ambil map PM aktif per kode produk (pt_ph -> pm_key, nik, name, cov_pilar).
     */
    public function activePmByParts(array $parts): Collection
    {
        if (empty($parts)) {
            return collect();
        }

        $productRows = DB::connection(self::CONN_DWH)
            ->table('crm_mst_products')
            ->whereIn('pt_ph', $parts)
            ->whereNull('deleted_at')
            ->get(['pt_ph', 'id_coverage']);

        if ($productRows->isEmpty()) {
            return collect();
        }

        $covIds = $productRows->pluck('id_coverage')->filter()->unique()->values()->all();
        $mappings = DB::connection(self::CONN_DWH)
            ->table('crm_mst_mappings')
            ->where('cov_level_desc', 'PM')
            ->where('is_active', 1)
            ->whereNull('deleted_at')
            ->whereIn('id_coverage', $covIds)
            ->orderBy('id')
            ->get(['id_coverage', 'cov_nik', 'cov_desc', 'cov_pilar'])
            ->keyBy('id_coverage');

        if ($mappings->isEmpty()) {
            return collect();
        }

        $niks = $mappings->pluck('cov_nik')->map(fn($v) => trim((string) $v))->filter()->unique()->values()->all();
        $users = !empty($niks)
            ? User::whereIn('nik', $niks)->pluck('name', 'nik')->all()
            : [];

        $map = [];
        foreach ($productRows as $prod) {
            if (isset($map[$prod->pt_ph]) || !$mappings->has($prod->id_coverage)) {
                continue;
            }

            $mc = $mappings->get($prod->id_coverage);
            $nik = trim((string) $mc->cov_nik);
            $name = ($nik !== '' && isset($users[$nik]) && trim((string) $users[$nik]) !== '')
                ? trim((string) $users[$nik])
                : (trim((string) $mc->cov_desc) ?: ($nik !== '' ? $nik : (string) $mc->id_coverage));

            $map[$prod->pt_ph] = (object) [
                'pm_key'    => $nik !== '' ? $nik : ('COV:' . $mc->id_coverage),
                'nik'       => $nik !== '' ? $nik : '-',
                'name'      => $name,
                'cov_pilar' => trim((string) $mc->cov_pilar),
            ];
        }

        return collect($map);
    }

    /**
     * Cari daftar kode produk milik PM aktif yang namanya/NIK-nya cocok dengan pencarian DataTables.
     */
    public function partsMatchingPmSearch(string $search): array
    {
        $needle = trim($search);
        if ($needle === '') {
            return [];
        }

        $matchingNiks = User::where('name', 'like', "%{$needle}%")
            ->orWhere('nik', 'like', "%{$needle}%")
            ->pluck('nik')
            ->map(fn($v) => trim((string) $v))
            ->filter()
            ->unique()
            ->all();

        $covIds = DB::connection(self::CONN_DWH)
            ->table('crm_mst_mappings')
            ->where('cov_level_desc', 'PM')
            ->where('is_active', 1)
            ->whereNull('deleted_at')
            ->where(function ($q) use ($matchingNiks, $needle) {
                if (!empty($matchingNiks)) {
                    $q->whereIn('cov_nik', $matchingNiks);
                }
                $q->orWhere('cov_nik', 'like', "%{$needle}%")
                    ->orWhere('cov_desc', 'like', "%{$needle}%");
            })
            ->pluck('id_coverage')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($covIds)) {
            return [];
        }

        return DB::connection(self::CONN_DWH)
            ->table('crm_mst_products')
            ->whereIn('id_coverage', $covIds)
            ->whereNull('deleted_at')
            ->pluck('pt_ph')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function getPartsByPm(array $niks): array
    {
        if (empty($niks)) {
            return [];
        }

        $covIds = DB::connection(self::CONN_DWH)
            ->table('crm_mst_mappings')
            ->where('cov_level_desc', 'PM')
            ->where('is_active', 1)
            ->whereNull('deleted_at')
            ->whereIn('cov_nik', $niks)
            ->pluck('id_coverage')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (empty($covIds)) {
            return [];
        }

        return DB::connection(self::CONN_DWH)
            ->table('crm_mst_products')
            ->whereIn('id_coverage', $covIds)
            ->whereNull('deleted_at')
            ->pluck('pt_ph')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
