<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'db_dwh';

    public function up(): void
    {
        $this->addIndexIfColumnsExist(
            'crm_sellout_summary',
            ['tgl_faktur', 'dist', 'segment_mi', 'id_konversi', 'id_outlet', 'netto'],
            'idx_summary_period_otr_cover'
        );

        $this->addIndexIfColumnsExist(
            'crm_mst_cust_cov',
            ['id_konversi', 'deleted_at', 'pilar', 'id_coverage'],
            'idx_cust_cov_scope_lookup'
        );
    }

    public function down(): void
    {
        $this->dropIndexIfExists('crm_sellout_summary', 'idx_summary_period_otr_cover');
        $this->dropIndexIfExists('crm_mst_cust_cov', 'idx_cust_cov_scope_lookup');
    }

    private function addIndexIfColumnsExist(string $table, array $columns, string $indexName): void
    {
        if (!Schema::connection($this->connection)->hasTable($table) || $this->hasIndex($table, $indexName)) {
            return;
        }

        foreach ($columns as $column) {
            if (!Schema::connection($this->connection)->hasColumn($table, $column)) {
                return;
            }
        }

        Schema::connection($this->connection)->table($table, function (Blueprint $table) use ($columns, $indexName) {
            $table->index($columns, $indexName);
        });
    }

    private function hasIndex(string $table, string $indexName): bool
    {
        if (!Schema::connection($this->connection)->hasTable($table)) {
            return false;
        }

        $indexes = DB::connection($this->connection)
            ->select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName]);

        return count($indexes) > 0;
    }

    private function dropIndexIfExists(string $table, string $indexName): void
    {
        if (!$this->hasIndex($table, $indexName)) {
            return;
        }

        Schema::connection($this->connection)->table($table, function (Blueprint $table) use ($indexName) {
            $table->dropIndex($indexName);
        });
    }
};
