<?php

namespace Tests\Feature;

use App\Http\Controllers\OutletPerformanceController;
use App\Models\User;
use App\Services\SelloutQueryService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class OutletPerformanceTest extends TestCase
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
        ]);

        DB::purge('mysql');
        DB::purge('db_dwh');
        Cache::flush();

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
            $table->string('cov_ket_cbg')->nullable();
            $table->string('cov_pilar')->nullable();
            $table->unsignedTinyInteger('cov_level')->nullable();
            $table->string('cov_level_desc')->nullable();
            $table->string('cov_nik')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        $dwh->create('crm_mst_cust', function (Blueprint $table) {
            $table->string('id_konversi')->primary();
            $table->string('nama_outlet')->nullable();
            $table->string('kota')->nullable();
            $table->string('segment')->nullable();
        });
        $dwh->create('crm_mst_regional', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_coverage');
            $table->string('sub_divisi')->nullable();
            $table->string('regional')->nullable();
            $table->boolean('is_active')->default(true);
        });
        $dwh->create('v_pt_mstr_dist', function (Blueprint $table) {
            $table->string('pt_ph')->nullable();
            $table->string('pt_desc')->nullable();
            $table->string('dist')->nullable();
            $table->string('pilar_sub')->nullable();
        });
        $dwh->create('mst_segment', function (Blueprint $table) {
            $table->string('segment_mi')->nullable();
        });
        $dwh->create('crm_mst_cust_cov', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_konversi');
            $table->string('pilar');
            $table->string('id_coverage');
            $table->softDeletes();
        });
        $dwh->create('crm_mst_products', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_coverage');
            $table->string('pt_ph');
            $table->softDeletes();
        });
        $dwh->create('crm_sellout_summary', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('source_table')->default('KFTD');
            $table->unsignedBigInteger('source_id')->default(1);
            $table->dateTime('tgl_faktur');
            $table->string('dist')->default('KFTD');
            $table->string('id_outlet');
            $table->string('id_konversi')->nullable();
            $table->string('nama_outlet')->nullable();
            $table->string('segment_mi')->nullable();
            $table->string('code_prod_ph')->nullable();
            $table->string('pilar_sub')->nullable();
            $table->string('divisi')->nullable();
            $table->string('regional')->nullable();
            $table->decimal('netto', 20, 4)->default(0);
        });
    }

    private function createUserWithRole(string $roleName, string $nik, ?string $coverageId = null): User
    {
        $perm = Permission::firstOrCreate(['name' => 'view-outlet-transaksi', 'guard_name' => 'web']);
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        $role->givePermissionTo($perm);

        $user = User::create([
            'nik'   => $nik,
            'name'  => $roleName . ' ' . $nik,
            'email' => $nik . '@example.test',
        ]);
        $user->assignRole($role);

        if ($coverageId !== null) {
            DB::connection('db_dwh')->table('crm_mst_mappings')->insert([
                'id_coverage' => $coverageId,
                'cov_level'   => 2,
                'cov_nik'     => $nik,
                'is_active'   => 1,
            ]);
        }

        return $user;
    }

    public function test_non_global_user_class_data_scopes_via_cust_cov_and_isolates_cache(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');

        $rm1 = $this->createUserWithRole('Regional Manager', '101', '2.1');
        $rm2 = $this->createUserWithRole('Regional Manager', '102', '2.2');
        $direksi = $this->createUserWithRole('Direksi', '100');

        DB::connection('db_dwh')->table('crm_mst_cust_cov')->insert([
            ['id_konversi' => 'CONV_1', 'pilar' => 'ETHICAL', 'id_coverage' => '2.1.1'],
            ['id_konversi' => 'CONV_2', 'pilar' => 'ETHICAL', 'id_coverage' => '2.2.1'],
        ]);

        DB::connection('db_dwh')->table('crm_sellout_summary')->insert([
            [
                'source_id'   => 1,
                'tgl_faktur'  => '2026-11-10 10:00:00',
                'id_outlet'   => 'O1',
                'id_konversi' => 'CONV_1',
                'nama_outlet' => 'Outlet Wilayah 1',
                'pilar_sub'   => 'ETHICOM',
                'netto'       => 1000,
            ],
            [
                'source_id'   => 2,
                'tgl_faktur'  => '2026-11-10 10:00:00',
                'id_outlet'   => 'O2',
                'id_konversi' => 'CONV_2',
                'nama_outlet' => 'Outlet Wilayah 2',
                'pilar_sub'   => 'ETHICOM',
                'netto'       => 2000,
            ],
        ]);

        $res1 = $this->actingAs($rm1)->getJson(route('outlet.history.class_data', ['class_filter' => 'NO']));
        $res1->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.outlet_name', 'Outlet Wilayah 1');

        $res2 = $this->actingAs($rm2)->getJson(route('outlet.history.class_data', ['class_filter' => 'NO']));
        $res2->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.outlet_name', 'Outlet Wilayah 2');

        $resGlobal = $this->actingAs($direksi)->getJson(route('outlet.history.class_data', ['class_filter' => 'NO']));
        $resGlobal->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_class_data_handles_duplicate_names_spelling_changes_and_january_rollover(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        $direksi = $this->createUserWithRole('Direksi', '200');

        DB::connection('db_dwh')->table('crm_sellout_summary')->insert([
            // Dua outlet berbeda bernama sama: CONV_A1 aktif Nov (NO), CONV_A2 hanya Mar (LO)
            [
                'source_id'   => 11,
                'tgl_faktur'  => '2026-11-10 09:00:00',
                'id_outlet'   => 'A1',
                'id_konversi' => 'CONV_A1',
                'nama_outlet' => 'APOTEK SEHAT',
                'netto'       => 500,
            ],
            [
                'source_id'   => 12,
                'tgl_faktur'  => '2026-03-10 09:00:00',
                'id_outlet'   => 'A2',
                'id_konversi' => 'CONV_A2',
                'nama_outlet' => 'APOTEK SEHAT',
                'netto'       => 500,
            ],
            // Satu outlet dengan variasi ejaan nama antara Mar dan Sep -> masuk Existing saja (tidak ganda ke LO)
            [
                'source_id'   => 13,
                'tgl_faktur'  => '2026-03-15 09:00:00',
                'id_outlet'   => 'B1',
                'id_konversi' => 'CONV_B',
                'nama_outlet' => 'APOTEK MAJU',
                'netto'       => 500,
            ],
            [
                'source_id'   => 14,
                'tgl_faktur'  => '2026-09-20 09:00:00',
                'id_outlet'   => 'B1',
                'id_konversi' => 'CONV_B',
                'nama_outlet' => 'APOTEK MAJU JAYA',
                'netto'       => 500,
            ],
            // Transaksi Oct + Nov -> Existing
            [
                'source_id'   => 15,
                'tgl_faktur'  => '2026-10-05 09:00:00',
                'id_outlet'   => 'C1',
                'id_konversi' => 'CONV_C',
                'nama_outlet' => 'APOTEK LAMA',
                'netto'       => 500,
            ],
            [
                'source_id'   => 16,
                'tgl_faktur'  => '2026-11-12 09:00:00',
                'id_outlet'   => 'C1',
                'id_konversi' => 'CONV_C',
                'nama_outlet' => 'APOTEK LAMA',
                'netto'       => 500,
            ],
        ]);

        $noRes = $this->actingAs($direksi)->getJson(route('outlet.history.class_data', ['class_filter' => 'NO']));
        $noRes->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.outlet_name', 'APOTEK SEHAT');

        $loRes = $this->actingAs($direksi)->getJson(route('outlet.history.class_data', ['class_filter' => 'LO']));
        $loRes->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.outlet_name', 'APOTEK SEHAT');

        $exRes = $this->actingAs($direksi)->getJson(route('outlet.history.class_data', ['class_filter' => 'Existing']));
        $exRes->assertOk()->assertJsonCount(2, 'data');

        // Cek transisi tahun baru (Jan 2027): pembeli Nov 2026 + Jan 2027 tetap Existing, pembeli baru Jan 2027 jadi NO
        Carbon::setTestNow('2027-01-15 10:00:00');
        Cache::flush();
        DB::connection('db_dwh')->table('crm_sellout_summary')->insert([
            [
                'source_id'   => 17,
                'tgl_faktur'  => '2027-01-10 09:00:00',
                'id_outlet'   => 'C1',
                'id_konversi' => 'CONV_C',
                'nama_outlet' => 'APOTEK LAMA',
                'netto'       => 500,
            ],
            [
                'source_id'   => 18,
                'tgl_faktur'  => '2027-01-12 09:00:00',
                'id_outlet'   => 'D1',
                'id_konversi' => 'CONV_D',
                'nama_outlet' => 'APOTEK BARU 2027',
                'netto'       => 500,
            ],
        ]);

        $janNo = $this->actingAs($direksi)->getJson(route('outlet.history.class_data', ['class_filter' => 'NO']));
        $janNo->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.outlet_name', 'APOTEK BARU 2027');

        $janEx = $this->actingAs($direksi)->getJson(route('outlet.history.class_data', ['class_filter' => 'Existing']));
        $janEx->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_summary_builds_dynamic_rollup_queries_and_scopes_without_so_coverage_id(): void
    {
        Carbon::setTestNow('2027-02-10 10:00:00');
        $rm1 = $this->createUserWithRole('Regional Manager', '301', '2.1');
        $this->actingAs($rm1);

        $controller = app(OutletPerformanceController::class);
        $queries = DB::connection('db_dwh')->pretend(function () use ($controller) {
            $controller->summary(Request::create('/outlet/history/summary', 'GET'));
        });

        $selloutQueries = array_values(array_filter(
            $queries,
            fn($q) => strpos($q['query'], 'crm_sellout_summary') !== false
        ));

        $this->assertCount(4, $selloutQueries);

        $sqlAll = implode("\n", array_column($selloutQueries, 'query'));
        $this->assertStringNotContainsString('so.coverage_id', $sqlAll);
        $this->assertStringNotContainsString('COUNT(DISTINCT CASE WHEN', $sqlAll);
        $this->assertStringContainsString('crm_mst_cust_cov', $sqlAll);
        $this->assertStringContainsString('WITH ROLLUP', $sqlAll);

        $bindingsAll = json_encode(array_column($selloutQueries, 'bindings'));
        $this->assertStringContainsString('2026-01-01 00:00:00', $bindingsAll);
        $this->assertStringContainsString('2027-01-01 00:00:00', $bindingsAll);

        // Pastikan tiap ?part= hanya menjalankan tepat 1 query sellout dan tidak menunggu bagian lain
        foreach (['trend', 'distributor', 'curr', 'prev'] as $part) {
            Cache::flush();
            $partQueries = DB::connection('db_dwh')->pretend(function () use ($controller, $part) {
                $controller->summary(Request::create('/outlet/history/summary', 'GET', ['part' => $part]));
            });
            $partSellout = array_values(array_filter(
                $partQueries,
                fn($q) => strpos($q['query'], 'crm_sellout_summary') !== false
            ));
            $this->assertCount(1, $partSellout, "Expected 1 sellout query for part={$part}");
        }
    }

    public function test_index_uses_master_tables_without_scanning_sellout_summary_and_isolates_simulation_options(): void
    {
        $dwh = DB::connection('db_dwh');
        $dwh->table('crm_mst_regional')->insert([
            ['id_coverage' => '2.1', 'sub_divisi' => 'REGULER', 'regional' => '1', 'is_active' => 1],
        ]);
        $dwh->table('v_pt_mstr_dist')->insert([
            ['pt_ph' => 'P1', 'pt_desc' => 'Produk Satu', 'dist' => 'KFTD', 'pilar_sub' => 'ETHICOM'],
            ['pt_ph' => 'P2', 'pt_desc' => 'Produk Dua', 'dist' => 'AAM', 'pilar_sub' => 'OGB'],
        ]);
        $dwh->table('crm_mst_mappings')->insert([
            ['id_coverage' => '3.11', 'cov_level' => 2, 'cov_level_desc' => 'PM', 'cov_nik' => '901', 'is_active' => 1],
        ]);
        $dwh->table('crm_mst_products')->insert([
            ['id_coverage' => '3.11', 'pt_ph' => 'P1'],
        ]);
        $dwh->table('crm_mst_cust')->insert([
            ['id_konversi' => 'CONV_BDG', 'nama_outlet' => 'Apotek BDG', 'kota' => 'BANDUNG', 'segment' => 'APT'],
        ]);
        $dwh->table('mst_segment')->insert([
            ['segment_mi' => 'HOS'],
        ]);

        $direksi1 = $this->createUserWithRole('Direksi', '401');
        $direksi2 = $this->createUserWithRole('Direksi', '402');
        Role::firstOrCreate(['name' => 'Product Manager', 'guard_name' => 'web']);

        $dwh->enableQueryLog();
        $this->actingAs($direksi1);
        $viewGlobal1 = app(OutletPerformanceController::class)->index();
        $queries1 = $dwh->getQueryLog();
        $dwh->flushQueryLog();

        $selloutScans = array_filter($queries1, fn($q) => strpos($q['query'], 'crm_sellout_summary') !== false);
        $this->assertCount(0, $selloutScans);

        $opts1 = $viewGlobal1->getData()['filterOptions'];
        $this->assertSame(['BANDUNG'], $opts1['kotas']);
        $this->assertSame(['APT', 'HOS'], $opts1['segments']);
        $this->assertCount(2, $opts1['products']);

        // User global kedua harus berbagi cache global yang sama (0 query ke db_dwh)
        $this->actingAs($direksi2);
        app(OutletPerformanceController::class)->index();
        $this->assertCount(0, $dwh->getQueryLog());

        // Simulasi Product Manager tidak boleh bocor memakai cache global
        $this->actingAs($direksi1);
        session(['simulated_role' => 'Product Manager', 'simulated_coverage_id' => '3.11']);
        $viewSimPm = app(OutletPerformanceController::class)->index();
        session()->forget(['simulated_role', 'simulated_coverage_id']);

        $this->assertTrue($viewSimPm->getData()['isPm']);
        $simProducts = $viewSimPm->getData()['filterOptions']['products'];
        $this->assertCount(1, $simProducts);
        $this->assertSame('P1', $simProducts[0]['value']);
    }

    public function test_pm_multi_coverage_kota_inner_join_and_scoped_cache_invalidation(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');

        $dwh = DB::connection('db_dwh');
        $pm = $this->createUserWithRole('Product Manager', '501', '3.11');
        $dwh->table('crm_mst_mappings')->insert([
            ['id_coverage' => '3.12', 'cov_level' => 2, 'cov_level_desc' => 'PM', 'cov_nik' => '501', 'is_active' => 1],
        ]);
        $dwh->table('crm_mst_products')->insert([
            ['id_coverage' => '3.11', 'pt_ph' => 'P1'],
            ['id_coverage' => '3.12', 'pt_ph' => 'P2'],
        ]);
        $dwh->table('crm_mst_cust')->insert([
            ['id_konversi' => 'CONV_BDG', 'nama_outlet' => 'Apotek BDG', 'kota' => 'BANDUNG', 'segment' => 'APT'],
            ['id_konversi' => 'CONV_JKT', 'nama_outlet' => 'Apotek JKT', 'kota' => 'JAKARTA', 'segment' => 'APT'],
        ]);
        $dwh->table('crm_sellout_summary')->insert([
            ['source_id' => 101, 'tgl_faktur' => '2026-11-10 10:00:00', 'id_outlet' => 'OB', 'id_konversi' => 'CONV_BDG', 'nama_outlet' => 'Apotek BDG', 'code_prod_ph' => 'P1', 'netto' => 100],
            ['source_id' => 102, 'tgl_faktur' => '2026-11-10 10:00:00', 'id_outlet' => 'OJ', 'id_konversi' => 'CONV_JKT', 'nama_outlet' => 'Apotek JKT', 'code_prod_ph' => 'P2', 'netto' => 100],
            ['source_id' => 103, 'tgl_faktur' => '2026-11-10 10:00:00', 'id_outlet' => 'OX', 'id_konversi' => 'CONV_BDG', 'nama_outlet' => 'Apotek Luar PM', 'code_prod_ph' => 'P3', 'netto' => 100],
        ]);

        // Multi-coverage PM melihat gabungan P1 + P2 (2 outlet), tidak melihat P3
        $resAll = $this->actingAs($pm)->getJson(route('outlet.history.class_data', ['class_filter' => 'NO']));
        $resAll->assertOk()->assertJsonCount(2, 'data');

        // Filter kota hanya menampilkan outlet Bandung dan summary SQL memakai INNER JOIN crm_mst_cust
        $resBdg = $this->actingAs($pm)->getJson(route('outlet.history.class_data', ['class_filter' => 'NO', 'kota' => ['BANDUNG']]));
        $resBdg->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.outlet_name', 'Apotek BDG');

        $controller = app(OutletPerformanceController::class);
        $kotaQueries = $dwh->pretend(function () use ($controller) {
            $controller->summary(Request::create('/outlet/history/summary', 'GET', ['part' => 'curr', 'kota' => ['BANDUNG']]));
        });
        $kotaSql = implode("\n", array_column($kotaQueries, 'query'));
        $this->assertStringContainsString('inner join', strtolower($kotaSql));
        $this->assertStringNotContainsString('left join', strtolower($kotaSql));

        // Scoped cache invalidation: bump('top') tidak membuang cache Monitoring Outlet; bump('sellout') hanya membuang data Monitoring Outlet (bukan options)
        $this->actingAs($pm);
        $controller->index(); // warm options cache

        $dwh->enableQueryLog();
        $dwh->flushQueryLog();

        SelloutQueryService::bumpCacheVersion('top');
        $this->getJson(route('outlet.history.class_data', ['class_filter' => 'NO']))->assertOk();
        $this->assertCount(0, array_filter($dwh->getQueryLog(), fn($q) => strpos($q['query'], 'crm_sellout_summary') !== false));

        SelloutQueryService::bumpCacheVersion('sellout');
        $this->getJson(route('outlet.history.class_data', ['class_filter' => 'NO']))->assertOk();
        $this->assertGreaterThan(0, count(array_filter($dwh->getQueryLog(), fn($q) => strpos($q['query'], 'crm_sellout_summary') !== false)));

        $dwh->flushQueryLog();
        $controller->index(); // options cache masih utuh
        $this->assertCount(0, $dwh->getQueryLog());

        SelloutQueryService::bumpCacheVersion('options');
        $controller->index(); // options cache ikut refresh setelah 'options' di-bump
        $this->assertGreaterThan(0, count($dwh->getQueryLog()));
    }
}
