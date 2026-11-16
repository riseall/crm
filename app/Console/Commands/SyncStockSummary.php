<?php

namespace App\Console\Commands;

use App\Models\StockSummary;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Log;

class SyncStockSummary extends Command
{
    protected $signature = 'stock:refresh-summary';
    protected $description = 'Sinkronisasi data langsung dari tabel-tabel DWH ke tabel lokal crm_stock_summary via Truncate';

    private string $dwh = 'db_dwh'; // Nama koneksi DWH Anda
    private string $eis = 'db_eis'; // Nama koneksi database EIS (tabel inventory GPJ)

    public function handle()
    {
        $this->info('Memulai sinkronisasi langsung dari tabel DWH...');

        try {
            // 1. Kosongkan tabel lokal terlebih dahulu
            StockSummary::truncate();

            // 2. Jalankan sinkronisasi per masing-masing Source
            $this->syncGPJ();
            $this->syncAAM();
            $this->syncKFTD();
            $this->syncMETD();
            $this->recordMonthlySnapshot();

            $this->info('Sinkronisasi seluruh source selesai dengan sukses!');
            return Command::SUCCESS;
        } catch (\Exception $e) {
            Log::error('Gagal sinkronisasi stock summary: ' . $e->getMessage());
            $this->error('Terjadi kesalahan: ' . $e->getMessage());
            return Command::FAILURE;
        }
    }

    /**
     * SINKRONISASI SOURCE: GPJ (langsung dari tabel inventory di database db_eis)
     */
    private function syncGPJ()
    {
        $this->info('Mengonversi data GPJ dari database EIS (inventory)...');

        $query = DB::connection($this->eis)
            ->table('inventory as inv')
            ->whereNotNull('inv.ItemNumber')
            ->where('inv.ItemNumber', '<>', '')
            ->where('inv.QtyOh', '>', 0)
            ->selectRaw("
                'GPJ' AS source,
                inv.ItemNumber AS pt_ph,
                '' AS pt_dist,
                COALESCE(inv.NamaProduct, '') AS pt_desc,
                'GPJ' AS cabang,
                COALESCE(inv.QtyOh, 0) AS stock,
                COALESCE(inv.HasatHjp, 0) AS ptprice,
                inv.NilaiHjp AS value,
                (CASE 
                    WHEN UPPER(TRIM(inv.tim)) = 'ETH.COMM' THEN 'ETHICOM'
                    WHEN UPPER(TRIM(inv.tim)) = 'ETH.NON COMM' THEN 'ETHIPROM'
                    WHEN UPPER(TRIM(inv.tim)) = 'GENERIK' THEN 'OGB'
                    WHEN UPPER(TRIM(inv.tim)) = 'OTC' THEN 'OTC'
                    WHEN UPPER(TRIM(inv.comments)) LIKE '%EKSPORT%' OR UPPER(TRIM(inv.comments)) LIKE '%EXPORT%' THEN 'EXPORT'
                    WHEN UPPER(TRIM(inv.comments)) LIKE '%TOLL%' THEN 'TOLL IN'
                    ELSE 'LAINNYA'
                END) AS pilar,
                inv.TglExpired AS exp_date,
                (CASE 
                    WHEN inv.TglExpired < CURDATE() THEN 'sudah_ed'
                    WHEN inv.TglExpired < (CURDATE() + INTERVAL 3 MONTH) THEN '1_3'
                    WHEN inv.TglExpired < (CURDATE() + INTERVAL 7 MONTH) THEN '4_7'
                    WHEN inv.TglExpired < (CURDATE() + INTERVAL 12 MONTH) THEN '8_12'
                    WHEN inv.TglExpired < (CURDATE() + INTERVAL 17 MONTH) THEN '13_17'
                    ELSE 'gt_18'
                END) AS kelompok_ed
            ")
            ->orderBy('inv.ItemNumber');

        $query->chunk(2000, function ($rows) {
            $this->insertToLocal($rows);
        });
    }

    /**
     * SINKRONISASI SOURCE: AAM
     */
    private function syncAAM()
    {
        $this->info('Mengonversi data AAM...');

        $query = DB::connection($this->dwh)
            ->table('stock_ph_in_aam as sa')
            ->leftJoin('v_pt_mstr_dist as vp', 'vp.pt_dist', '=', 'sa.material')
            ->leftJoin('mst_warehouse_aam as mw', 'mw.warehouse_code', '=', 'sa.plant')
            ->leftJoin('mst_cbg_dist_new as mc', 'mc.kode_cbg_dist', '=', 'mw.kode_cbg_aam')
            ->selectRaw("
                'AAM' AS source,
                vp.pt_ph AS pt_ph,
                sa.material AS pt_dist,
                vp.pt_desc AS pt_desc,
                (CASE WHEN mc.nama_cbg = 'JAKARTA 1' THEN 'AAM PUSAT' ELSE mc.nama_cbg END) AS cabang,
                sa.unrestricted_qty_per_um AS stock,
                COALESCE(vp.pt_price, 0) AS ptprice,
                (sa.unrestricted_qty_per_um * COALESCE(vp.pt_price, 0)) AS value,
                (CASE WHEN vp.pilar_sub = 'GENERIK' THEN 'OGB' ELSE vp.pilar_sub END) AS pilar,
                sa.sled AS exp_date,
                (CASE 
                    WHEN sa.sled < CURDATE() THEN 'sudah_ed'
                    WHEN sa.sled < (CURDATE() + INTERVAL 3 MONTH) THEN '1_3'
                    WHEN sa.sled < (CURDATE() + INTERVAL 7 MONTH) THEN '4_7'
                    WHEN sa.sled < (CURDATE() + INTERVAL 12 MONTH) THEN '8_12'
                    WHEN sa.sled < (CURDATE() + INTERVAL 17 MONTH) THEN '13_17'
                    ELSE 'gt_18'
                END) AS kelompok_ed
            ")
            ->orderBy('sa.material');

        $query->chunk(2000, function ($rows) {
            $this->insertToLocal($rows);
        });
    }

    /**
     * SINKRONISASI SOURCE: KFTD
     */
    private function syncKFTD()
    {
        $this->info('Mengonversi data KFTD...');

        $query = DB::connection($this->dwh)
            ->table('stock_ph_in_kftd as sk')
            ->leftJoin('v_pt_mstr_dist as vp', 'vp.pt_dist', '=', 'sk.material')
            ->leftJoin('mst_conv_qty_kftd as ck', 'ck.item_number', '=', 'vp.pt_ph')
            ->where('sk.principle', '7000000344')
            ->selectRaw("
                'KFTD' AS source,
                vp.pt_ph AS pt_ph,
                sk.material AS pt_dist,
                vp.pt_desc AS pt_desc,
                UPPER(TRIM(LEADING 'KFTD ' FROM sk.plant_desc)) AS cabang,
                (sk.unrestricted / COALESCE(NULLIF(ck.pcs_per_sku, 0), 1)) AS stock,
                COALESCE(vp.pt_price, 0) AS ptprice,
                ((sk.unrestricted / COALESCE(NULLIF(ck.pcs_per_sku, 0), 1)) * COALESCE(vp.pt_price, 0)) AS value,
                (CASE WHEN vp.pilar_sub = 'GENERIK' THEN 'OGB' ELSE vp.pilar_sub END) AS pilar,
                sk.sled_date AS exp_date,
                (CASE 
                    WHEN sk.sled_date < CURDATE() THEN 'sudah_ed'
                    WHEN sk.sled_date < (CURDATE() + INTERVAL 3 MONTH) THEN '1_3'
                    WHEN sk.sled_date < (CURDATE() + INTERVAL 7 MONTH) THEN '4_7'
                    WHEN sk.sled_date < (CURDATE() + INTERVAL 12 MONTH) THEN '8_12'
                    WHEN sk.sled_date < (CURDATE() + INTERVAL 17 MONTH) THEN '13_17'
                    ELSE 'gt_18'
                END) AS kelompok_ed
            ")
            ->orderBy('sk.material');

        $query->chunk(2000, function ($rows) {
            $this->insertToLocal($rows);
        });
    }

    /**
     * SINKRONISASI SOURCE: METD
     */
    private function syncMETD()
    {
        $this->info('Mengonversi data METD...');

        $query = DB::connection($this->dwh)
            ->table('stock_ph_in_metd as sm')
            ->leftJoin('v_pt_mstr_dist as vp', 'vp.pt_dist', '=', 'sm.kode_brg_metd')
            ->selectRaw("
                'METD' AS source,
                vp.pt_ph AS pt_ph,
                sm.kode_brg_metd AS pt_dist,
                vp.pt_desc AS pt_desc,
                'METD' AS cabang,
                sm.qty_selleable AS stock,
                COALESCE(vp.pt_price, 0) AS ptprice,
                (sm.qty_selleable * COALESCE(vp.pt_price, 0)) AS value,
                (CASE WHEN vp.pilar_sub = 'GENERIK' THEN 'OGB' ELSE vp.pilar_sub END) AS pilar,
                sm.expired_date AS exp_date,
                (CASE 
                    WHEN sm.expired_date < CURDATE() THEN 'sudah_ed'
                    WHEN sm.expired_date < (CURDATE() + INTERVAL 3 MONTH) THEN '1_3'
                    WHEN sm.expired_date < (CURDATE() + INTERVAL 7 MONTH) THEN '4_7'
                    WHEN sm.expired_date < (CURDATE() + INTERVAL 12 MONTH) THEN '8_12'
                    WHEN sm.expired_date < (CURDATE() + INTERVAL 17 MONTH) THEN '13_17'
                    ELSE 'gt_18'
                END) AS kelompok_ed
            ")
            ->orderBy('sm.kode_brg_metd');

        $query->chunk(2000, function ($rows) {
            $this->insertToLocal($rows);
        });
    }

    /**
     * HELPER: Fungsi untuk insert data hasil chunk ke tabel lokal crm_stock_summary
     */
    private function insertToLocal($rows)
    {
        $insertData = [];
        $now = now();

        foreach ($rows as $row) {
            $insertData[] = [
                'source'      => $row->source,
                'pt_ph'       => $row->pt_ph,
                'pt_dist'     => $row->pt_dist,
                'pt_desc'     => $row->pt_desc,
                'cabang'      => $row->cabang,
                'stock'       => $row->stock,
                'ptprice'     => $row->ptprice,
                'value'       => $row->value,
                'pilar'       => $row->pilar,
                'exp_date'    => $row->exp_date,
                'kelompok_ed' => $row->kelompok_ed,
                'created_at'  => $now,
                'updated_at'  => $now,
            ];
        }

        StockSummary::insert($insertData);
    }

    /**
     * Simpan/perbarui snapshot bulanan per source agar tren stok bulanan tetap tersedia meski summary di-truncate.
     */
    private function recordMonthlySnapshot(): void
    {
        if (!Schema::connection($this->dwh)->hasTable('crm_stock_monthly_snapshots')) {
            return;
        }

        $now = now();
        $rows = DB::connection($this->dwh)
            ->table('crm_stock_summary')
            ->select(
                'source',
                DB::raw('COALESCE(SUM(stock), 0) as total_stock'),
                DB::raw('COALESCE(SUM(value), 0) as total_value')
            )
            ->whereNotNull('source')
            ->groupBy('source')
            ->get();

        foreach ($rows as $row) {
            DB::connection($this->dwh)
                ->table('crm_stock_monthly_snapshots')
                ->updateOrInsert(
                    [
                        'tahun'  => (int) $now->year,
                        'bulan'  => (int) $now->month,
                        'source' => (string) $row->source,
                    ],
                    [
                        'total_stock'   => round((float) $row->total_stock, 2),
                        'total_value'   => round((float) $row->total_value, 2),
                        'snapshot_date' => $now->toDateString(),
                        'updated_at'    => $now,
                        'created_at'    => $now,
                    ]
                );
        }
    }
}
