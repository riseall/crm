<?php

namespace Tests\Feature;

use App\Http\Requests\DashboardFilterRequest;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\SelloutQueryService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class DashboardSelloutTest extends TestCase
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

        // Register fungsi MySQL yg dipakai topMarketingBaseQuery & detailAnggota agar SQLite bisa eksekusi test end-to-end.
        $pdo = DB::connection('db_dwh')->getPdo();
        $pdo->sqliteCreateFunction('DATE_FORMAT', function ($date, $format) {
            if ($date === null || $date === '') {
                return null;
            }
            $ts = strtotime((string) $date);

            return $format === '%Y-%m' ? date('Y-m', $ts) : date('Y-m-d', $ts);
        }, 2);
        $pdo->sqliteCreateFunction('STR_TO_DATE', fn($str) => $str ? substr((string) $str, 0, 10) : null, 2);
        $pdo->sqliteCreateFunction('LPAD', fn($val, $len, $pad) => str_pad((string) $val, (int) $len, (string) $pad, STR_PAD_LEFT), 3);
        $pdo->sqliteCreateFunction('CONCAT', fn(...$args) => implode('', $args), -1);
        $pdo->sqliteCreateFunction('SUBSTRING_INDEX', function ($str, $delim, $count) {
            $parts = explode((string) $delim, (string) $str);

            return implode((string) $delim, array_slice($parts, 0, (int) $count));
        }, 3);

        $this->createTestSchemas();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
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
            $table->string('cov_divisi')->nullable();
            $table->string('cov_ket_cbg')->nullable();
            $table->string('cov_pilar')->nullable();
            $table->unsignedTinyInteger('cov_level')->nullable();
            $table->string('cov_level_desc')->nullable();
            $table->string('cov_nik')->nullable();
            $table->string('tanggung_jwb_pilar')->nullable();
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        $dwh->create('crm_mst_products', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_coverage');
            $table->string('pt_ph');
            $table->softDeletes();
        });
        $dwh->create('crm_mst_cust', function (Blueprint $table) {
            $table->string('id_konversi')->primary();
            $table->string('nama_outlet')->nullable();
        });
        $dwh->create('crm_mst_cust_cov', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_konversi');
            $table->string('pilar');
            $table->string('id_coverage');
            $table->softDeletes();
        });
        $dwh->create('crm_mst_cust_dist', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_konversi');
            $table->string('id_outlet');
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
        $dwh->create('crm_sellout_summary', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('source_table')->nullable();
            $table->string('source_id')->nullable();
            $table->dateTime('tgl_faktur');
            $table->string('dist');
            $table->string('id_outlet')->nullable();
            $table->string('id_konversi')->nullable();
            $table->string('nama_outlet')->nullable();
            $table->string('code_product')->nullable();
            $table->string('code_prod_ph')->nullable();
            $table->string('desc')->nullable();
            $table->string('pilar_sub')->nullable();
            $table->string('divisi')->nullable();
            $table->string('regional')->nullable();
            $table->decimal('netto', 18, 2)->default(0);
        });
    }

    public function test_achievement_by_pm_shows_only_active_pms_and_scopes_pm_multi_coverage(): void
    {
        $role = Role::create(['name' => 'Marketing Insight', 'guard_name' => 'web']);
        $globalUser = User::create(['nik' => 'MK01', 'name' => 'KP User']);
        $globalUser->assignRole($role);

        User::create(['nik' => 'PM01', 'name' => 'HENDRIZAL']);
        User::create(['nik' => 'PM_OLD', 'name' => 'DINDIN NURODIN']);

        DB::connection('db_dwh')->table('crm_mst_mappings')->insert([
            [
                'id_coverage'    => '3.11',
                'cov_level'      => 2,
                'cov_level_desc' => 'PM',
                'cov_nik'        => 'PM01',
                'cov_desc'       => 'PM ETHICOM',
                'cov_ket_cbg'    => 'ETHICOM',
                'is_active'      => 1,
            ],
            [
                // Duplikat nonaktif tidak boleh tampil lagi
                'id_coverage'    => '3.11',
                'cov_level'      => 2,
                'cov_level_desc' => 'PM',
                'cov_nik'        => 'PM01',
                'cov_desc'       => 'PM ETHICOM OLD',
                'cov_ket_cbg'    => null,
                'is_active'      => 0,
            ],
            [
                // PM lama nonaktif tidak boleh tampil
                'id_coverage'    => '3.12',
                'cov_level'      => 2,
                'cov_level_desc' => 'PM',
                'cov_nik'        => 'PM_OLD',
                'cov_desc'       => 'PM OGB OLD',
                'cov_ket_cbg'    => null,
                'is_active'      => 0,
            ],
        ]);

        $this->actingAs($globalUser);
        $req = new DashboardFilterRequest(['start_date' => '2026-11-01', 'end_date' => '2026-11-30']);
        $rows = app(SelloutQueryService::class)->achievementByPm($req);

        $this->assertCount(1, $rows);
        $this->assertSame('3.11', $rows->first()->coverage_id);
        $this->assertSame('HENDRIZAL', $rows->first()->name);
        $this->assertSame('ETHICOM', $rows->first()->cov_ket_cbg);

        // User Product Manager hanya melihat PM miliknya yang aktif.
        $pmRole = Role::create(['name' => 'Product Manager', 'guard_name' => 'web']);
        $pmUser = User::where('nik', 'PM01')->first();
        $pmUser->assignRole($pmRole);
        $this->actingAs($pmUser);

        $pmRows = app(SelloutQueryService::class)->achievementByPm($req);
        $this->assertCount(1, $pmRows);
        $this->assertSame('3.11', $pmRows->first()->coverage_id);
    }

    public function test_scoped_user_cannot_toggle_race_or_detail_table_to_pm_mode(): void
    {
        $perm = Permission::create(['name' => 'view-selling-out', 'guard_name' => 'web']);
        $rmRole = Role::create(['name' => 'Regional Manager', 'guard_name' => 'web']);
        $rmRole->givePermissionTo($perm);

        $rmUser = User::create(['nik' => 'RM01', 'name' => 'RM Region 1']);
        $rmUser->assignRole($rmRole);

        DB::connection('db_dwh')->table('crm_mst_mappings')->insert([
            'id_coverage'    => '2.1',
            'cov_level'      => 2,
            'cov_level_desc' => 'RM',
            'cov_nik'        => 'RM01',
            'is_active'      => 1,
        ]);

        $roleCtx = app(DashboardService::class)->getUserRoleContext($rmUser);
        $this->assertFalse($roleCtx['allow_toggle']);
        $this->assertSame('rm', $roleCtx['default_mode']);

        // Pastikan Blade menyembunyikan kedua toggle (Race & Table) untuk user non-toggle.
        $html = view('page.dashboard.index', [
            'dashboardAccess' => ['user_role_context' => $roleCtx],
            'pilars'          => ['ETHICOM'],
            'divisis'         => [],
            'regions'         => [],
            'pms'             => [],
            'employees'       => [],
            'products'        => [],
            'months'          => [11 => 'November'],
        ])->render();
        $this->assertMatchesRegularExpression('/id="raceModeToggle"[^>]*display:none;/', $html);
        $this->assertMatchesRegularExpression('/id="tableModeToggle"[^>]*display:none;/', $html);

        // Pastikan request paksa mode=pm/race_mode=pm dari RM diblok dan dipaksa kembali ke 'rm'.
        $raceRes = $this->actingAs($rmUser)
            ->getJson('/dashboard/chart/race?start_date=2026-11-01&end_date=2026-11-30&race_mode=pm')
            ->assertOk()
            ->json();
        $this->assertSame('rm', $raceRes['mode']);
        $this->assertFalse($raceRes['allow_toggle']);

        // Uji via DB::pretend karena sqlite tidak memiliki cross-db prefix db_dwh.crm_mst_mappings di drilldownAggregateQuery.
        $tableRes = null;
        DB::connection('db_dwh')->pretend(function () use (&$tableRes) {
            $req = new DashboardFilterRequest([
                'start_date' => '2026-11-01',
                'end_date'   => '2026-11-30',
                'mode'       => 'pm',
            ]);
            $tableRes = app(DashboardService::class)->getTableAchievement($req);
        });
        $this->assertSame('rm', $tableRes['mode']);
    }

    public function test_detail_anggota_blocks_cross_region_access_fixes_pareto_math_and_versions_cache(): void
    {
        $perm = Permission::create(['name' => 'view-selling-out', 'guard_name' => 'web']);
        $rmRole = Role::create(['name' => 'Regional Manager', 'guard_name' => 'web']);
        $rmRole->givePermissionTo($perm);

        $rmR1 = User::create(['nik' => 'RM01', 'name' => 'RM R1']);
        $rmR1->assignRole($rmRole);
        User::create(['nik' => 'MR01', 'name' => 'MR R1']);
        User::create(['nik' => 'MR04', 'name' => 'MR R4']);

        DB::connection('db_dwh')->table('crm_mst_mappings')->insert([
            ['id_coverage' => '2.1', 'cov_level' => 2, 'cov_level_desc' => 'RM', 'cov_nik' => 'RM01', 'cov_pilar' => null, 'is_active' => 1],
            ['id_coverage' => '2.1.1.1.1', 'cov_level' => 5, 'cov_level_desc' => 'MR', 'cov_nik' => 'MR01', 'cov_pilar' => 'ETHICOM', 'is_active' => 1],
            ['id_coverage' => '2.4.1.1.1', 'cov_level' => 5, 'cov_level_desc' => 'MR', 'cov_nik' => 'MR04', 'cov_pilar' => 'ETHICOM', 'is_active' => 1],
        ]);

        // RM R1 membuka MR dari Region 4 harus ditolak (403).
        $this->actingAs($rmR1)
            ->get('/dashboard/anggota/MR04')
            ->assertStatus(403);

        // RM R1 membuka MR Region 1 sendiri harus diizinkan & perhitungan Pareto per outlet akurat.
        DB::connection('db_dwh')->table('crm_mst_cust')->insert([
            ['id_konversi' => 'K1', 'nama_outlet' => 'Apotek Satu'],
            ['id_konversi' => 'K2', 'nama_outlet' => 'Apotek Besar'],
        ]);
        DB::connection('db_dwh')->table('crm_mst_cust_cov')->insert([
            ['id_konversi' => 'K1', 'pilar' => 'ETHICOM', 'id_coverage' => '2.1.1.1.1'],
            ['id_konversi' => 'K2', 'pilar' => 'ETHICOM', 'id_coverage' => '2.1.1.1.1'],
        ]);
        DB::connection('db_dwh')->table('crm_mst_cust_dist')->insert([
            ['id_konversi' => 'K1', 'id_outlet' => 'O1'],
            ['id_konversi' => 'K2', 'id_outlet' => 'O2'],
        ]);

        DB::connection('db_dwh')->table('crm_sellout_summary')->insert([
            // Outlet O1 total = 1000 (P1=800 -> 80% 'A', P2=200 -> 100% 'C').
            ['tgl_faktur' => '2026-11-10 10:00:00', 'dist' => 'AAM', 'id_outlet' => 'O1', 'id_konversi' => 'K1', 'code_product' => 'P1', 'code_prod_ph' => 'P1', 'desc' => 'Prod A', 'pilar_sub' => 'ETHICOM', 'netto' => 800],
            ['tgl_faktur' => '2026-11-10 11:00:00', 'dist' => 'AAM', 'id_outlet' => 'O1', 'id_konversi' => 'K1', 'code_product' => 'P2', 'code_prod_ph' => 'P2', 'desc' => 'Prod C', 'pilar_sub' => 'ETHICOM', 'netto' => 200],
            // Outlet O2 besar (10000) ikut menyumbang $grandTotal untuk memastikan pembagi memakai total outlet O1, bukan $grandTotal.
            ['tgl_faktur' => '2026-11-10 12:00:00', 'dist' => 'AAM', 'id_outlet' => 'O2', 'id_konversi' => 'K2', 'code_product' => 'P3', 'code_prod_ph' => 'P3', 'desc' => 'Prod Big', 'pilar_sub' => 'ETHICOM', 'netto' => 10000],
        ]);

        // Gunakan DB::pretend? Tidak, SQLite langsung jalan; kita cek getAnggotaDetail via service/controller.
        $res = $this->actingAs($rmR1)
            ->get('/dashboard/anggota/MR01?start_date=2026-11-01&end_date=2026-11-30');
        $res->assertOk();

        $detail = app(DashboardService::class)->getAnggotaDetail('MR01', request());
        $o1 = collect($detail['outlets'])->firstWhere('id_outlet', 'O1');
        $this->assertNotNull($o1);
        $this->assertEqualsWithDelta(80.0, $o1->products[0]->contribution_percentage, 0.01);
        $this->assertSame('A', $o1->products[0]->pareto_group);
        $this->assertEqualsWithDelta(20.0, $o1->products[1]->contribution_percentage, 0.01);
        $this->assertSame('C', $o1->products[1]->pareto_group);

        // Bump cache version sellout harus membuat key baru terpisah.
        $prevVer = SelloutQueryService::cacheVersion('sellout');
        $newVer = SelloutQueryService::bumpCacheVersion('sellout');
        $this->assertSame($prevVer + 1, $newVer);
    }
}
