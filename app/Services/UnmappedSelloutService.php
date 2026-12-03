<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class UnmappedSelloutService
{
    private const CONN_DWH = 'db_dwh';
    private const STATS_CACHE_TTL = 300;

    /**
     * Helper to get table with database name on DWH connection.
     */
    private function dwhTable(string $table): string
    {
        $conn = DB::connection(self::CONN_DWH);

        return $conn->getDriverName() === 'sqlite' ? $table : $conn->getDatabaseName() . '.' . $table;
    }

    private function statsCacheKey(string $suffix): string
    {
        return 'outlet:unmapped:' . SelloutQueryService::cacheVersion('sellout') . ':' . $suffix;
    }

    private function pilarExprSql(): string
    {
        return "CASE WHEN so.pilar_sub IN ('ETHICOM', 'ETHIPROM', 'ETHICAL') THEN 'ETHICAL' ELSE COALESCE(NULLIF(so.pilar_sub, ''), 'ETHICAL') END";
    }

    private function applyUncoveredPilarNotExists($query): void
    {
        $query->whereNotExists(function ($sub) {
            $sub->select(DB::raw(1))
                ->from(DB::raw($this->dwhTable('crm_mst_cust_cov') . ' as cov'))
                ->whereColumn('cov.id_konversi', 'so.id_konversi')
                ->whereNull('cov.deleted_at')
                ->whereRaw("(cov.pilar = so.pilar OR (so.pilar = 'ETHICAL' AND cov.pilar IN ('ETHICOM', 'ETHIPROM', 'ETHICAL')))");
        });
    }

    // =========================================================================
    // LEVEL 1: UNMAPPED MASTER (id_konversi IS NULL)
    // =========================================================================

    /**
     * Base query for sellout rows without id_konversi.
     */
    public function getUnmappedMasterBaseQuery()
    {
        return DB::connection(self::CONN_DWH)
            ->table('crm_sellout_summary as so')
            ->where(function ($q) {
                $q->whereNull('so.id_konversi')
                    ->orWhere('so.id_konversi', '');
            });
    }

    /**
     * Grouped distinct unmapped sellout outlets query.
     */
    public function getUnmappedMasterQuery()
    {
        return $this->getUnmappedMasterBaseQuery()
            ->groupBy([
                'so.dist',
                'so.id_cbg',
                'so.id_outlet',
                'so.nama_outlet',
                'so.segment_dist',
            ])
            ->select([
                'so.dist',
                'so.id_cbg',
                'so.id_outlet',
                'so.nama_outlet',
                'so.segment_dist',
            ]);
    }

    public function getCachedUnmappedMasterCount(): ?int
    {
        $cached = Cache::get($this->statsCacheKey('master_count'));

        return $cached !== null ? (int) $cached : null;
    }

    /**
     * Total count of distinct unmapped master outlets (including name/segment variations).
     */
    public function getUnmappedMasterCount(bool $forceRefresh = false): int
    {
        $key = $this->statsCacheKey('master_count');
        if ($forceRefresh) {
            Cache::forget($key);
        }

        return (int) Cache::remember($key, self::STATS_CACHE_TTL, function () {
            return (int) DB::connection(self::CONN_DWH)
                ->query()
                ->fromSub($this->getUnmappedMasterQuery(), 'unmapped_agg')
                ->count();
        });
    }

    // =========================================================================
    // LEVEL 2: UNCOVERED PILAR (Has id_konversi, but missing pilar coverage)
    // =========================================================================

    /**
     * Base query for sellout rows with id_konversi but no matching coverage for transaction's pilar.
     */
    public function getUncoveredPilarBaseQuery()
    {
        return DB::connection(self::CONN_DWH)
            ->table('crm_sellout_summary as so')
            ->whereNotNull('so.id_konversi')
            ->where('so.id_konversi', '!=', '')
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from(DB::raw($this->dwhTable('crm_mst_cust_cov') . ' as cov'))
                    ->whereColumn('cov.id_konversi', 'so.id_konversi')
                    ->whereNull('cov.deleted_at')
                    ->whereRaw("(cov.pilar = so.pilar_sub OR (cov.pilar = 'ETHICAL' AND so.pilar_sub IN ('ETHICOM', 'ETHIPROM')))");
            });
    }

    /**
     * Grouped distinct uncovered pilar query.
     * Pre-aggregates distinct (id_konversi, pilar) pairs before joining master & checking coverage.
     */
    public function getUncoveredPilarQuery(bool $withDistCount = false)
    {
        $pilarExpr = $this->pilarExprSql();

        $agg = DB::connection(self::CONN_DWH)
            ->table('crm_sellout_summary as so')
            ->whereNotNull('so.id_konversi')
            ->where('so.id_konversi', '!=', '');

        if ($withDistCount) {
            $agg->groupBy([
                'so.id_konversi',
                DB::raw($pilarExpr),
            ])->select([
                'so.id_konversi',
                DB::raw("{$pilarExpr} as pilar"),
                DB::raw("COUNT(DISTINCT CONCAT(COALESCE(so.dist, ''), '_', COALESCE(so.id_cbg, ''), '_', COALESCE(so.id_outlet, ''))) as total_dist_outlets"),
            ]);
        } else {
            $agg->selectRaw("DISTINCT so.id_konversi, {$pilarExpr} as pilar");
        }

        $query = DB::connection(self::CONN_DWH)
            ->query()
            ->fromSub($agg, 'so')
            ->leftJoin(DB::raw($this->dwhTable('crm_mst_cust') . ' as master'), 'so.id_konversi', '=', 'master.id_konversi')
            ->select([
                'so.id_konversi',
                'master.nama_outlet',
                'master.segment',
                'so.pilar',
                $withDistCount ? 'so.total_dist_outlets' : DB::raw('0 as total_dist_outlets'),
            ]);

        $this->applyUncoveredPilarNotExists($query);

        return $query;
    }

    /**
     * Batch-compute distinct distributor outlet counts only for the visible page's id_konversi list.
     *
     * @param  array<int, string>  $idKonversiList
     * @return array<string, int>  Keyed by "{id_konversi}|{pilar}"
     */
    public function getDistOutletCounts(array $idKonversiList): array
    {
        $ids = array_values(array_unique(array_filter($idKonversiList)));
        if (empty($ids)) {
            return [];
        }

        $pilarExpr = $this->pilarExprSql();
        $rows = DB::connection(self::CONN_DWH)
            ->table('crm_sellout_summary as so')
            ->whereIn('so.id_konversi', $ids)
            ->selectRaw("DISTINCT so.id_konversi, {$pilarExpr} as pilar, so.dist, so.id_cbg, so.id_outlet")
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $key = $row->id_konversi . '|' . $row->pilar;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return $counts;
    }

    public function getCachedUncoveredPilarCount(): ?int
    {
        $cached = Cache::get($this->statsCacheKey('uncovered_count'));

        return $cached !== null ? (int) $cached : null;
    }

    /**
     * Total count of distinct (id_konversi, pilar) needing coverage assignment.
     */
    public function getUncoveredPilarCount(bool $forceRefresh = false): int
    {
        $key = $this->statsCacheKey('uncovered_count');
        if ($forceRefresh) {
            Cache::forget($key);
        }

        return (int) Cache::remember($key, self::STATS_CACHE_TTL, function () {
            $pilarExpr = $this->pilarExprSql();

            $agg = DB::connection(self::CONN_DWH)
                ->table('crm_sellout_summary as so')
                ->whereNotNull('so.id_konversi')
                ->where('so.id_konversi', '!=', '')
                ->selectRaw("DISTINCT so.id_konversi, {$pilarExpr} as pilar");

            $query = DB::connection(self::CONN_DWH)
                ->query()
                ->fromSub($agg, 'so');

            $this->applyUncoveredPilarNotExists($query);

            return (int) $query->count();
        });
    }
}
