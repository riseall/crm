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
        if (!Schema::connection($this->connection)->hasTable('crm_sellout_summary')) {
            return;
        }

        $indexName = 'idx_sellout_konversi_pilar_dist';
        $indexes = DB::connection($this->connection)
            ->select("SHOW INDEX FROM `crm_sellout_summary` WHERE Key_name = ?", [$indexName]);

        if (count($indexes) > 0) {
            return;
        }

        foreach (['id_konversi', 'pilar_sub', 'dist', 'id_cbg', 'id_outlet'] as $column) {
            if (!Schema::connection($this->connection)->hasColumn('crm_sellout_summary', $column)) {
                return;
            }
        }

        Schema::connection($this->connection)->table('crm_sellout_summary', function (Blueprint $table) use ($indexName) {
            $table->index(['id_konversi', 'pilar_sub', 'dist', 'id_cbg', 'id_outlet'], $indexName);
        });
    }

    public function down(): void
    {
        if (!Schema::connection($this->connection)->hasTable('crm_sellout_summary')) {
            return;
        }

        $indexName = 'idx_sellout_konversi_pilar_dist';
        $indexes = DB::connection($this->connection)
            ->select("SHOW INDEX FROM `crm_sellout_summary` WHERE Key_name = ?", [$indexName]);

        if (count($indexes) === 0) {
            return;
        }

        Schema::connection($this->connection)->table('crm_sellout_summary', function (Blueprint $table) use ($indexName) {
            $table->dropIndex($indexName);
        });
    }
};
