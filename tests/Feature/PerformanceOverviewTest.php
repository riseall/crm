<?php

namespace Tests\Feature;

use App\Http\Requests\DashboardFilterRequest;
use App\Models\User;
use App\Services\PerformanceOverviewService;
use App\Services\SelloutQueryService;
use App\Services\StockService;
use App\Http\Requests\StockFilterRequest;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PerformanceOverviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.mysql' => [
                'driver'   => 'sqlite',
                'database' => ':memory:',
                'prefix'   => '',
            ],
            'database.connections.db_dwh' => [
                'driver'   => 'sqlite',
                'database' => ':memory:',
                'prefix'   => '',
            ],
            'database.connections.db_eis' => [
                'driver'   => 'sqlite',
                'database' => ':memory:',
                'prefix'   => '',
            ],
        ]);

        DB::purge('mysql');
        DB::purge('db_dwh');
        DB::purge('db_eis');
        Cache::flush();

        // Register fungsi MySQL MONTH() di SQLite agar query konsolidasi dapat dijalankan end-to-end.
        DB::connection('db_dwh')->getPdo()->sqliteCreateFunction('MONTH', function ($date) {
            if ($date === null || $date === '') {
                return null;
            }

            return (int) date('n', strtotime((string) $date));
        }, 1);

        $this->createTestSchemas();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createTestSchemas(): void
    {
        $mysql = Schema::connection('mysql');
        $mysql->create('users', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('nik')->nullable();
            $table->string('name');
            $table->string('email')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $mysql->create('permissions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        $mysql->create('roles', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        $mysql->create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        $mysql->create('model_has_roles', function (Blueprint $table) {
            $table->unsignedBigInteger('role_id');
            $table->string('model_type');
            $table->unsignedBigInteger('model_id');
        });
        $mysql->create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedBigInteger('permission_id');
            $table->unsignedBigInteger('role_id');
        });

        $dwh = Schema::connection('db_dwh');
        $dwh->create('crm_mst_mappings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_coverage');
            $table->string('cov_desc')->nullable();
            $table->string('cov_pilar')->nullable();
            $table->string('cov_nik')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        $dwh->create('crm_sellout_summary', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->dateTime('tgl_faktur');
            $table->string('dist');
            $table->string('id_konversi')->nullable();
            $table->string('code_prod_ph')->nullable();
            $table->string('pilar_sub')->nullable();
            $table->string('divisi')->nullable();
            $table->string('regional')->nullable();
            $table->decimal('netto', 18, 2)->default(0);
        });
        $dwh->create('crm_top_marketing', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('tahun', 10);
            $table->unsignedTinyInteger('bulan');
            $table->string('pilar')->nullable();
            $table->string('kode_ph')->nullable();
            $table->string('divisi')->nullable();
            $table->string('region')->nullable();
            $table->string('gm')->nullable();
            $table->string('rm')->nullable();
            $table->string('sam')->nullable();
            $table->string('am')->nullable();
            $table->string('mr')->nullable();
            $table->string('pm')->nullable();
            $table->decimal('val_net', 18, 2)->default(0);
        });
        $dwh->create('crm_stock_summary', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('source');
            $table->string('pilar')->nullable();
            $table->string('cabang')->nullable();
            $table->string('pt_ph')->nullable();
            $table->string('kelompok_ed')->nullable();
            $table->decimal('stock', 18, 2)->default(0);
            $table->decimal('value', 18, 2)->default(0);
            $table->timestamps();
        });
        $dwh->create('crm_stock_monthly_snapshots', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedSmallInteger('tahun');
            $table->unsignedTinyInteger('bulan');
            $table->string('source');
            $table->decimal('total_stock', 18, 2)->default(0);
            $table->decimal('total_value', 18, 2)->default(0);
            $table->unsignedInteger('total_sku')->default(0);
        });
    }

    private function actingGlobalOverviewUser(): User
    {
        $perm = Permission::create(['name' => 'view-performance-overview', 'guard_name' => 'web']);
        $role = Role::create(['name' => 'Marketing Insight', 'guard_name' => 'web']);
        $role->givePermissionTo($perm);

        $user = User::create([
            'nik'   => 'MK001',
            'name'  => 'Tester KP',
            'email' => 'tester@example.test',
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_stock_section_fixes_sellout_eom_boundary_pilar_filter_and_single_source_query(): void
    {
        $user = $this->actingGlobalOverviewUser();

        DB::connection('db_dwh')->table('crm_stock_summary')->insert([
            [
                'source'      => 'GPJ',
                'pilar'       => 'ETHICOM',
                'cabang'      => 'PUSAT',
                'pt_ph'       => 'P01',
                'kelompok_ed' => 'gt_18',
                'stock'       => 50,
                'value'       => 500,
                'updated_at'  => '2026-11-20 14:30:00',
            ],
            [
                'source'      => 'AAM',
                'pilar'       => 'ETHICOM',
                'cabang'      => 'JKT',
                'pt_ph'       => 'P01',
                'kelompok_ed' => '1_3',
                'stock'       => 100,
                'value'       => 1000,
                'updated_at'  => '2026-11-20 14:30:00',
            ],
            [
                'source'      => 'AAM',
                'pilar'       => 'OTC',
                'cabang'      => 'JKT',
                'pt_ph'       => 'P02',
                'kelompok_ed' => 'gt_18',
                'stock'       => 999,
                'value'       => 9000,
                'updated_at'  => '2026-11-20 14:30:00',
            ],
        ]);

        // SO Sep-Nov 2026: sertakan transaksi 30 Nov jam 22:15 (harus masuk via 23:59:59) dan pilar OTC (harus tersaring keluar).
        DB::connection('db_dwh')->table('crm_sellout_summary')->insert([
            ['tgl_faktur' => '2026-09-10 08:00:00', 'dist' => 'AAM', 'pilar_sub' => 'ETHICOM', 'netto' => 1500],
            ['tgl_faktur' => '2026-11-30 22:15:00', 'dist' => 'AAM', 'pilar_sub' => 'ETHICOM', 'netto' => 1500],
            ['tgl_faktur' => '2026-10-05 10:00:00', 'dist' => 'AAM', 'pilar_sub' => 'OTC', 'netto' => 6000],
        ]);

        // Verifikasi StockService::getPerSource hanya menjalankan 1 query SQL.
        $stockService = app(StockService::class);
        $stockReq = new StockFilterRequest(['pilar' => ['ETHICOM']]);
        DB::connection('db_dwh')->enableQueryLog();
        $sources = $stockService->getPerSource($stockReq);
        $perSourceQueries = DB::connection('db_dwh')->getQueryLog();
        DB::connection('db_dwh')->disableQueryLog();

        $this->assertCount(1, $perSourceQueries);
        $this->assertCount(2, $sources);

        $response = $this->actingAs($user)
            ->getJson('/performance-overview/data?section=stock&tahun=2026&bulan=11&pilar[]=ETHICOM');

        $response->assertOk()
            ->assertJsonPath('stock.table_mtd.last_updated', '20 Nov 2026 14:30')
            ->assertJsonPath('stock.table_mtd.total.unit', 100)
            ->assertJsonPath('stock.table_mtd.total.value_hjp', 1000)
            // Avg SO 3M ETHICOM = (1500 + 1500) / 3 = 1000 -> idx = 1000 / 1000 = 1.0
            ->assertJsonPath('stock.table_mtd.total.idx', 1);

        $json = $response->json();
        $this->assertArrayNotHasKey('selling_out', $json);
        $this->assertArrayNotHasKey('selling_in', $json);

        // Endpoint tanpa parameter section tetap mengembalikan ketiga section secara penuh (isolasi error EIS).
        $fullJson = $this->actingAs($user)
            ->getJson('/performance-overview/data?tahun=2026&bulan=11&pilar[]=ETHICOM')
            ->assertOk()
            ->json();

        $this->assertArrayHasKey('selling_out', $fullJson);
        $this->assertArrayHasKey('selling_in', $fullJson);
        $this->assertArrayHasKey('stock', $fullJson);
        $this->assertNotEmpty($fullJson['selling_in']['error'] ?? '');
    }

    public function test_stock_monthly_chart_preserves_historical_years_and_updates_active_month(): void
    {
        $user = $this->actingGlobalOverviewUser();

        DB::connection('db_dwh')->table('crm_stock_summary')->insert([
            [
                'source'      => 'GPJ',
                'pilar'       => 'ETHICOM',
                'pt_ph'       => 'P01',
                'kelompok_ed' => 'gt_18',
                'stock'       => 10,
                'value'       => 999,
                'updated_at'  => '2026-11-20 10:00:00',
            ],
            [
                'source'      => 'AAM',
                'pilar'       => 'ETHICOM',
                'pt_ph'       => 'P01',
                'kelompok_ed' => 'gt_18',
                'stock'       => 20,
                'value'       => 444,
                'updated_at'  => '2026-11-20 10:00:00',
            ],
        ]);

        DB::connection('db_dwh')->table('crm_stock_monthly_snapshots')->insert([
            ['tahun' => 2025, 'bulan' => 5, 'source' => 'GPJ', 'total_value' => 5000],
            ['tahun' => 2026, 'bulan' => 11, 'source' => 'GPJ', 'total_value' => 100],
            ['tahun' => 2026, 'bulan' => 11, 'source' => 'AAM', 'total_value' => 200],
        ]);

        // Tahun historis (2025) tidak boleh tertimpa stock live 2026 meski filter pilar aktif.
        $histRes = $this->actingAs($user)
            ->getJson('/performance-overview/data?section=stock&tahun=2025&bulan=11&pilar[]=ETHICOM')
            ->assertOk()
            ->json('stock.chart_monthly');

        $this->assertEquals(array_fill(0, 12, 0), $histRes['gpj']);
        $this->assertEquals(array_fill(0, 12, 0), $histRes['cabang']);

        // Tahun berjalan (2026) memakai snapshot lama untuk bulan lain dan menimpa bulan live (index 10 = Nov) dengan nilai live.
        $activeRes = $this->actingAs($user)
            ->getJson('/performance-overview/data?section=stock&tahun=2026&bulan=11')
            ->assertOk()
            ->json('stock.chart_monthly');

        $this->assertSame(999, $activeRes['gpj'][10]);
        $this->assertSame(444, $activeRes['cabang'][10]);
    }

    public function test_selling_out_section_consolidates_queries_and_builds_cumulative_daily_chart_capped_at_today(): void
    {
        Carbon::setTestNow('2026-11-05 15:00:00');
        $user = $this->actingGlobalOverviewUser();

        DB::connection('db_dwh')->table('crm_top_marketing')->insert([
            ['tahun' => '2026', 'bulan' => 10, 'pilar' => 'ETHICOM', 'val_net' => 1000],
            ['tahun' => '2026', 'bulan' => 11, 'pilar' => 'ETHICOM', 'val_net' => 500],
        ]);

        DB::connection('db_dwh')->table('crm_sellout_summary')->insert([
            ['tgl_faktur' => '2026-10-15 10:00:00', 'dist' => 'AAM', 'pilar_sub' => 'ETHICOM', 'netto' => 800],
            ['tgl_faktur' => '2026-11-01 10:00:00', 'dist' => 'AAM', 'pilar_sub' => 'ETHICOM', 'netto' => 100],
            ['tgl_faktur' => '2026-11-03 10:00:00', 'dist' => 'AAM', 'pilar_sub' => 'ETHICOM', 'netto' => 150],
        ]);

        DB::connection('db_dwh')->enableQueryLog();
        $res = $this->actingAs($user)
            ->getJson('/performance-overview/data?section=selling_out&tahun=2026&bulan=11')
            ->assertOk();
        $queries = DB::connection('db_dwh')->getQueryLog();
        DB::connection('db_dwh')->disableQueryLog();

        $so = $res->json('selling_out');

        // 1 query TOP + 2 query SO = max 3 queries ke db_dwh
        $this->assertLessThanOrEqual(3, count($queries));
        $this->assertSame(1050, (int) $so['cards']['netto_ytd']);
        $this->assertSame(1500, (int) $so['cards']['top_ytd']);
        $this->assertSame(250, (int) $so['cards']['netto_mtd']);
        $this->assertSame(500, (int) $so['cards']['top_mtd']);

        // Grafik harian berhenti pada 05 Nov (5 hari) dan bersifat kumulatif dengan target TOP.
        $this->assertCount(5, $so['chart_mtd']['labels']);
        $this->assertSame([100, 100, 250, 250, 250], array_map('intval', $so['chart_mtd']['realisasi']));
        $this->assertSame([500, 500, 500, 500, 500], array_map('intval', $so['chart_mtd']['top']));
    }

    public function test_selling_in_eis_failure_returns_isolated_error_without_caching_and_keeps_non_cumulative_cutoff(): void
    {
        Carbon::setTestNow('2026-11-04 09:00:00');
        $user = $this->actingGlobalOverviewUser();

        DB::connection('db_dwh')->table('crm_top_marketing')->insert([
            ['tahun' => '2026', 'bulan' => 11, 'pilar' => 'ETHICOM', 'val_net' => 400],
        ]);

        // Tabel ph_tr_hist sengaja tidak dibuat pada db_eis untuk mensimulasikan kegagalan koneksi/query EIS.
        $res = $this->actingAs($user)
            ->getJson('/performance-overview/data?section=selling_in&tahun=2026&bulan=11')
            ->assertOk();

        $si = $res->json('selling_in');
        $this->assertNotEmpty($si['error'] ?? '');
        $this->assertSame([400, 400, 400, 400], array_map('intval', $si['chart_mtd']['top']));
        $this->assertCount(4, $si['chart_mtd']['labels']);
        $this->assertSame([0, 0, 0, 0], array_map('intval', $si['chart_mtd']['realisasi']));

        // Pastikan payload error Selling In tidak disimpan ke cache section.
        $req = new DashboardFilterRequest(['tahun' => 2026, 'bulan' => 11, 'section' => 'selling_in']);
        $sectionKey = app(SelloutQueryService::class)->cacheKey('po_selling_in', $req, '2026-11');
        $this->assertNull(Cache::get($sectionKey));
    }

    public function test_selling_in_uses_direct_ph_tr_hist_queries_and_top_respects_user_scope(): void
    {
        $sqlLogs = DB::connection('db_eis')->pretend(function () {
            $req = new DashboardFilterRequest(['tahun' => 2026, 'bulan' => 11]);
            app(PerformanceOverviewService::class)->getSectionData($req, 'selling_in');
        });

        $this->assertCount(2, $sqlLogs);
        foreach ($sqlLogs as $log) {
            $sql = strtolower($log['query']);
            $this->assertStringContainsString('ph_tr_hist', $sql);
            $this->assertStringNotContainsString('from (select', $sql);
        }

        // Verifikasi topMarketingYearQuery menerapkan scope coverage user ketika $applyScope = true.
        $rmRole = Role::create(['name' => 'Regional Manager', 'guard_name' => 'web']);
        $rmUser = User::create(['nik' => 'RM001', 'name' => 'RM Barat', 'email' => 'rm@example.test']);
        $rmUser->assignRole($rmRole);

        DB::connection('db_dwh')->table('crm_mst_mappings')->insert([
            'id_coverage' => 'RM10',
            'cov_nik'     => 'RM001',
            'is_active'   => true,
        ]);

        $this->actingAs($rmUser);

        $scopedSql = app(SelloutQueryService::class)
            ->topMarketingYearQuery(2026, new DashboardFilterRequest(['tahun' => 2026, 'bulan' => 11]), true)
            ->toSql();

        $this->assertStringContainsString('top', strtolower($scopedSql));
        $this->assertStringContainsString('rm', strtolower($scopedSql));
    }

    public function test_blade_view_contains_cumulative_sellout_title_and_section_status_indicators(): void
    {
        $html = view('page.dashboard.performance_overview', [
            'selectedMonth' => 11,
            'selectedYear'  => 2026,
        ])->render();

        $this->assertStringContainsString('Tren MTD (Harian Kumulatif)', $html);
        $this->assertStringContainsString('Tren MTD (Harian)', $html);
        $this->assertStringContainsString('soSectionStatus', $html);
        $this->assertStringContainsString('siSectionStatus', $html);
        $this->assertStringContainsString('stockSectionStatus', $html);
        $this->assertStringContainsString('siErrorAlert', $html);
    }
}
