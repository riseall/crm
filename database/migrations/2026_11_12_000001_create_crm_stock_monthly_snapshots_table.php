<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateCrmStockMonthlySnapshotsTable extends Migration
{
    /**
     * Connection matching crm_stock_summary in DWH.
     *
     * @var string
     */
    protected $connection = 'db_dwh';

    public function up()
    {
        if (!Schema::connection($this->connection)->hasTable('crm_stock_monthly_snapshots')) {
            Schema::connection($this->connection)->create('crm_stock_monthly_snapshots', function (Blueprint $table) {
                $table->id();
                $table->unsignedSmallInteger('tahun');
                $table->unsignedTinyInteger('bulan');
                $table->string('source', 50);
                $table->decimal('total_stock', 18, 2)->default(0);
                $table->decimal('total_value', 20, 2)->default(0);
                $table->date('snapshot_date')->nullable();
                $table->timestamps();

                $table->unique(['tahun', 'bulan', 'source'], 'uniq_stock_monthly_snapshot');
                $table->index(['tahun', 'bulan'], 'idx_stock_monthly_period');
            });
        }

        $this->seedInitialSnapshotFromSummary();
    }

    public function down()
    {
        Schema::connection($this->connection)->dropIfExists('crm_stock_monthly_snapshots');
    }

    /**
     * Seed current crm_stock_summary totals into snapshot history if available.
     */
    private function seedInitialSnapshotFromSummary(): void
    {
        if (!Schema::connection($this->connection)->hasTable('crm_stock_summary')) {
            return;
        }

        $rows = DB::connection($this->connection)
            ->table('crm_stock_summary')
            ->select(
                'source',
                DB::raw('COALESCE(SUM(stock), 0) as total_stock'),
                DB::raw('COALESCE(SUM(value), 0) as total_value'),
                DB::raw('MAX(updated_at) as last_updated')
            )
            ->whereNotNull('source')
            ->groupBy('source')
            ->get();

        $now = now();
        foreach ($rows as $row) {
            $refDate = $row->last_updated ? Carbon::parse($row->last_updated) : $now;
            DB::connection($this->connection)
                ->table('crm_stock_monthly_snapshots')
                ->updateOrInsert(
                    [
                        'tahun'  => (int) $refDate->year,
                        'bulan'  => (int) $refDate->month,
                        'source' => (string) $row->source,
                    ],
                    [
                        'total_stock'   => round((float) $row->total_stock, 2),
                        'total_value'   => round((float) $row->total_value, 2),
                        'snapshot_date' => $refDate->toDateString(),
                        'updated_at'    => $now,
                        'created_at'    => $now,
                    ]
                );
        }
    }
}

