<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'db_dwh';

    private const REDUNDANT_INDEXES = [
        'crm_top_marketing_tahun_index' => 'idx_top_marketing_period',
        'crm_top_marketing_divisi_index' => 'idx_top_marketing_divisi_region',
    ];

    public function up(): void
    {
        if (!Schema::connection($this->connection)->hasTable('crm_top_marketing')) {
            return;
        }

        $existing = $this->existingIndexNames();

        Schema::connection($this->connection)->table('crm_top_marketing', function (Blueprint $table) use ($existing) {
            foreach (self::REDUNDANT_INDEXES as $redundant => $covering) {
                if (isset($existing[$redundant]) && isset($existing[$covering])) {
                    $table->dropIndex($redundant);
                }
            }
        });
    }

    public function down(): void
    {
        if (!Schema::connection($this->connection)->hasTable('crm_top_marketing')) {
            return;
        }

        $existing = $this->existingIndexNames();

        Schema::connection($this->connection)->table('crm_top_marketing', function (Blueprint $table) use ($existing) {
            if (!isset($existing['crm_top_marketing_tahun_index']) && Schema::connection($this->connection)->hasColumn('crm_top_marketing', 'tahun')) {
                $table->index('tahun', 'crm_top_marketing_tahun_index');
            }
            if (!isset($existing['crm_top_marketing_divisi_index']) && Schema::connection($this->connection)->hasColumn('crm_top_marketing', 'divisi')) {
                $table->index('divisi', 'crm_top_marketing_divisi_index');
            }
        });
    }

    /**
     * @return array<string, bool>
     */
    private function existingIndexNames(): array
    {
        $rows = DB::connection($this->connection)->select('SHOW INDEX FROM `crm_top_marketing`');
        $names = [];

        foreach ($rows as $row) {
            if (isset($row->Key_name)) {
                $names[(string) $row->Key_name] = true;
            }
        }

        return $names;
    }
};
