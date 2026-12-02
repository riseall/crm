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
            'sfa_call_plan_dashboards',
            ['visit_date', 'actual_approval_status', 'visit_status', 'pic_nik', 'location_code'],
            'idx_sfa_visit_period_scope'
        );

        $this->addIndexIfColumnsExist(
            'sfa_visit_target_achievements',
            ['visit_date', 'nik'],
            'idx_sfa_target_period_nik'
        );
    }

    public function down(): void
    {
        $this->dropIndexIfExists('sfa_call_plan_dashboards', 'idx_sfa_visit_period_scope');
        $this->dropIndexIfExists('sfa_visit_target_achievements', 'idx_sfa_target_period_nik');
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
