<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class OutletManagementTest extends TestCase
{
    private string $sqlitePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sqlitePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'crm_outlet_test_' . uniqid('', true) . '.sqlite';
        touch($this->sqlitePath);

        config([
            'database.connections.mysql' => [
                'driver'   => 'sqlite',
                'database' => $this->sqlitePath,
                'prefix'   => '',
            ],
            'database.connections.db_dwh' => [
                'driver'   => 'sqlite',
                'database' => $this->sqlitePath,
                'prefix'   => '',
            ],
        ]);

        DB::purge('mysql');
        DB::purge('db_dwh');
        Cache::flush();

        $pdo = DB::connection('db_dwh')->getPdo();
        $pdo->sqliteCreateFunction('CONCAT', fn (...$args) => implode('', $args), -1);

        $this->createSchemas();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        DB::disconnect('mysql');
        DB::disconnect('db_dwh');
        if (isset($this->sqlitePath) && file_exists($this->sqlitePath)) {
            @unlink($this->sqlitePath);
        }
        parent::tearDown();
    }

    private function createSchemas(): void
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
            $table->unsignedTinyInteger('cov_level')->nullable();
            $table->string('cov_nik')->nullable();
            $table->date('valid_to')->nullable();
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
        $dwh->create('crm_mst_cust_cov', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_konversi');
            $table->string('pilar')->nullable();
            $table->string('id_coverage')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $dwh->create('crm_mst_outlets', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_coverage')->nullable();
            $table->boolean('needs_replacement')->default(false);
            $table->softDeletes();
        });
        $dwh->create('crm_mst_products', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_coverage')->nullable();
            $table->boolean('needs_replacement')->default(false);
            $table->softDeletes();
        });
        $dwh->create('crm_sellout_summary', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('dist')->nullable();
            $table->string('id_cbg')->nullable();
            $table->string('id_outlet')->nullable();
            $table->string('id_konversi')->nullable();
            $table->string('nama_outlet')->nullable();
            $table->string('segment_dist')->nullable();
            $table->string('pilar_sub')->nullable();
        });

        // Mark deleted_at cache as present so ensureSoftDeletesColumnExists() stays no-op
        Cache::put('crm_mst_cust_cov_has_deleted_at', true, 86400);
    }

    private function createAdmin(): User
    {
        $perm = Permission::firstOrCreate(['name' => 'view-data-master', 'guard_name' => 'web']);
        $role = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $role->givePermissionTo($perm);

        $user = User::create([
            'nik'   => '999',
            'name'  => 'Admin User',
            'email' => 'admin@example.test',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function seedSampleData(): void
    {
        User::create(['nik' => '101', 'name' => 'Budi Sales', 'email' => 'budi@example.test']);
        User::create(['nik' => '102', 'name' => 'Siti Rep', 'email' => 'siti@example.test']);

        DB::connection('db_dwh')->table('crm_mst_mappings')->insert([
            [
                'id_coverage' => '1.1.1',
                'cov_nik'     => '101',
                'cov_level'   => 5,
                'valid_to'    => null,
                'is_active'   => 1,
            ],
            [
                'id_coverage' => '1.1.2',
                'cov_nik'     => '102',
                'cov_level'   => 5,
                'valid_to'    => '2026-01-01',
                'is_active'   => 0,
            ],
        ]);

        DB::connection('db_dwh')->table('crm_mst_cust')->insert([
            ['id_konversi' => 'CONV_1', 'nama_outlet' => 'APOTEK SEHAT', 'kota' => 'JAKARTA', 'segment' => 'APOTEK'],
            ['id_konversi' => 'CONV_2', 'nama_outlet' => 'KLINIK JAYA', 'kota' => 'BANDUNG', 'segment' => 'KLINIK'],
            ['id_konversi' => 'CONV_3', 'nama_outlet' => 'RS HARAPAN', 'kota' => 'SURABAYA', 'segment' => 'RUMAH SAKIT'],
        ]);

        DB::connection('db_dwh')->table('crm_mst_cust_cov')->insert([
            ['id_konversi' => 'CONV_1', 'pilar' => 'ETHICAL', 'id_coverage' => '1.1.1'],
            ['id_konversi' => 'CONV_2', 'pilar' => 'OGB', 'id_coverage' => '1.1.2'],
            ['id_konversi' => 'CONV_3', 'pilar' => 'OTC', 'id_coverage' => ''],
        ]);

        DB::connection('db_dwh')->table('crm_sellout_summary')->insert([
            // Unmapped master (2 distinct distributor outlets)
            ['dist' => 'KFTD', 'id_cbg' => 'CBG1', 'id_outlet' => 'O1', 'id_konversi' => null, 'nama_outlet' => 'TOKO BARU', 'segment_dist' => 'TOKO OBAT', 'pilar_sub' => 'OTC'],
            ['dist' => 'KFTD', 'id_cbg' => 'CBG1', 'id_outlet' => 'O1', 'id_konversi' => null, 'nama_outlet' => 'TOKO BARU', 'segment_dist' => 'TOKO OBAT', 'pilar_sub' => 'OGB'],
            ['dist' => 'AAM',  'id_cbg' => 'CBG2', 'id_outlet' => 'O2', 'id_konversi' => '',   'nama_outlet' => 'APOTEK LAMA', 'segment_dist' => 'APOTEK', 'pilar_sub' => 'OTC'],

            // Covered (CONV_1 has ETHICAL)
            ['dist' => 'KFTD', 'id_cbg' => 'CBG1', 'id_outlet' => 'O10', 'id_konversi' => 'CONV_1', 'nama_outlet' => 'APOTEK SEHAT', 'segment_dist' => 'APOTEK', 'pilar_sub' => 'ETHICOM'],

            // Uncovered pilar (CONV_1 missing OGB across 2 dist outlets, CONV_2 missing ETHICAL across 1 dist outlet)
            ['dist' => 'KFTD', 'id_cbg' => 'CBG1', 'id_outlet' => 'O10', 'id_konversi' => 'CONV_1', 'nama_outlet' => 'APOTEK SEHAT', 'segment_dist' => 'APOTEK', 'pilar_sub' => 'OGB'],
            ['dist' => 'AAM',  'id_cbg' => 'CBG2', 'id_outlet' => 'O11', 'id_konversi' => 'CONV_1', 'nama_outlet' => 'APOTEK SEHAT', 'segment_dist' => 'APOTEK', 'pilar_sub' => 'OGB'],
            ['dist' => 'KFTD', 'id_cbg' => 'CBG1', 'id_outlet' => 'O20', 'id_konversi' => 'CONV_2', 'nama_outlet' => 'KLINIK JAYA', 'segment_dist' => 'KLINIK', 'pilar_sub' => 'ETHIPROM'],
        ]);
    }

    public function test_index_renders_non_blocking_on_cold_cache_and_uses_warm_cache(): void
    {
        $admin = $this->createAdmin();
        $this->seedSampleData();

        // Cold cache: page should render immediately with pending placeholders
        $coldResponse = $this->actingAs($admin)->get(route('outlet.index'));
        $coldResponse->assertOk();
        $coldResponse->assertViewHas('statsPending', true);
        $coldResponse->assertViewHas('totalData', 3);
        $coldResponse->assertViewHas('totalTercoverage', 2);
        $coldResponse->assertViewHas('totalBelumCoverage', 1);

        // Stats endpoint populates cache
        $statsResponse = $this->actingAs($admin)->getJson(route('outlet.unmapped.stats'));
        $statsResponse->assertOk()->assertJson([
            'total_unmapped_outlet' => 2,
            'total_uncovered_pilar' => 2,
        ]);

        // Subsequent index hit should be warm and synchronous
        $warmResponse = $this->actingAs($admin)->get(route('outlet.index'));
        $warmResponse->assertOk();
        $warmResponse->assertViewHas('statsPending', false);
        $warmResponse->assertViewHas('totalUnmappedSellout', 2);
        $warmResponse->assertViewHas('totalUncoveredPilar', 2);
    }

    public function test_data_endpoint_fast_path_returns_expected_rows(): void
    {
        $admin = $this->createAdmin();
        $this->seedSampleData();

        $fastRes = $this->actingAs($admin)->getJson(route('outlet.data', [
            'draw'   => 1,
            'start'  => 0,
            'length' => 10,
            'order'  => [['column' => 1, 'dir' => 'asc']],
            'columns' => [
                ['data' => 'DT_RowIndex', 'name' => 'DT_RowIndex', 'searchable' => 'false', 'orderable' => 'false'],
                ['data' => 'id_outlet', 'name' => 'cov.id_konversi', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'cov_nik', 'name' => 'mapping.cov_nik', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'user_name', 'name' => 'users.name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'status', 'name' => 'status', 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ]));

        $fastRes->assertOk()
            ->assertJsonPath('recordsTotal', 3)
            ->assertJsonPath('recordsFiltered', 3)
            ->assertJsonPath('data.0.id_outlet', 'CONV_1')
            ->assertJsonPath('data.0.cov_nik', '101')
            ->assertJsonPath('data.0.user_name', 'Budi Sales');
        $this->assertStringContainsString('OK', $fastRes->json('data.0.status'));
        $this->assertStringContainsString('Butuh Pengganti', $fastRes->json('data.1.status'));
        $this->assertStringContainsString('Unmapped', $fastRes->json('data.2.status'));
    }

    public function test_data_endpoint_search_by_sales_rep_filters_accurately(): void
    {
        $admin = $this->createAdmin();
        $this->seedSampleData();

        $searchRes = $this->actingAs($admin)->getJson(route('outlet.data', [
            'draw'   => 2,
            'start'  => 0,
            'length' => 10,
            'search' => ['value' => 'Budi'],
            'columns' => [
                ['data' => 'id_outlet', 'name' => 'cov.id_konversi', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'cov_nik', 'name' => 'mapping.cov_nik', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'user_name', 'name' => 'users.name', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'status', 'name' => 'status', 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ]));

        $searchRes->assertOk()
            ->assertJsonPath('recordsTotal', 3)
            ->assertJsonPath('recordsFiltered', 1)
            ->assertJsonPath('data.0.id_outlet', 'CONV_1');
    }

    public function test_data_endpoint_sort_by_status_works(): void
    {
        $admin = $this->createAdmin();
        $this->seedSampleData();

        $sortRes = $this->actingAs($admin)->getJson(route('outlet.data', [
            'draw'   => 3,
            'start'  => 0,
            'length' => 10,
            'order'  => [['column' => 1, 'dir' => 'desc']],
            'columns' => [
                ['data' => 'id_outlet', 'name' => 'cov.id_konversi', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'status', 'name' => 'status', 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ]));

        $sortRes->assertOk()->assertJsonPath('data.0.id_outlet', 'CONV_1');
    }

    public function test_unmapped_and_by_coverage_work_accurately(): void
    {
        $admin = $this->createAdmin();
        $this->seedSampleData();

        $unmappedRes = $this->actingAs($admin)->getJson(route('outlet.unmapped.data', [
            'draw'   => 1,
            'start'  => 0,
            'length' => 10,
            'columns' => [
                ['data' => 'dist', 'name' => 'so.dist', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'id_cbg', 'name' => 'so.id_cbg', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'id_outlet', 'name' => 'so.id_outlet', 'searchable' => 'true', 'orderable' => 'true'],
            ],
        ]));

        $unmappedRes->assertOk()
            ->assertJsonPath('recordsTotal', 2)
            ->assertJsonPath('recordsFiltered', 2)
            ->assertJsonCount(2, 'data');

        $byCovRes = $this->actingAs($admin)->getJson(route('outlet.outlet.by.coverage', '1.1.2'));
        $byCovRes->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id_outlet', 'CONV_2')
            ->assertJsonPath('0.needs_replacement', true);
    }

    public function test_uncovered_datatable_default_path_computes_dist_outlets(): void
    {
        $admin = $this->createAdmin();
        $this->seedSampleData();

        $uncoveredRes = $this->actingAs($admin)->getJson(route('outlet.uncovered.data', [
            'draw'   => 1,
            'start'  => 0,
            'length' => 10,
            'order'  => [['column' => 0, 'dir' => 'asc']],
            'columns' => [
                ['data' => 'id_konversi', 'name' => 'so.id_konversi', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'total_dist_outlets', 'name' => 'total_dist_outlets', 'searchable' => 'false', 'orderable' => 'true'],
            ],
        ]));

        $uncoveredRes->assertOk()
            ->assertJsonPath('recordsTotal', 2)
            ->assertJsonPath('recordsFiltered', 2)
            ->assertJsonPath('data.0.id_konversi', 'CONV_1')
            ->assertJsonPath('data.0.total_dist_outlets', 2)
            ->assertJsonPath('data.1.id_konversi', 'CONV_2')
            ->assertJsonPath('data.1.total_dist_outlets', 1);
    }

    public function test_uncovered_datatable_sort_by_dist_outlets_works(): void
    {
        $admin = $this->createAdmin();
        $this->seedSampleData();

        $uncoveredSortedRes = $this->actingAs($admin)->getJson(route('outlet.uncovered.data', [
            'draw'   => 2,
            'start'  => 0,
            'length' => 10,
            'order'  => [['column' => 1, 'dir' => 'asc']],
            'columns' => [
                ['data' => 'id_konversi', 'name' => 'so.id_konversi', 'searchable' => 'true', 'orderable' => 'true'],
                ['data' => 'total_dist_outlets', 'name' => 'total_dist_outlets', 'searchable' => 'false', 'orderable' => 'true'],
            ],
        ]));

        $uncoveredSortedRes->assertOk()
            ->assertJsonPath('data.0.id_konversi', 'CONV_2')
            ->assertJsonPath('data.1.id_konversi', 'CONV_1');
    }

    public function test_stats_refresh_bypasses_stale_cache(): void
    {
        $admin = $this->createAdmin();
        $this->seedSampleData();

        $this->actingAs($admin)->getJson(route('outlet.unmapped.stats'))
            ->assertOk()
            ->assertJson(['total_unmapped_outlet' => 2]);

        // Simulate external ETL inserting a new unmapped outlet
        DB::connection('db_dwh')->table('crm_sellout_summary')->insert([
            'dist'         => 'METD',
            'id_cbg'       => 'CBG3',
            'id_outlet'    => 'O99',
            'id_konversi'  => null,
            'nama_outlet'  => 'OUTLET ETL BARU',
            'segment_dist' => 'APOTEK',
            'pilar_sub'    => 'OTC',
        ]);

        // Without refresh=1 -> cached value 2
        $this->actingAs($admin)->getJson(route('outlet.unmapped.stats'))
            ->assertOk()
            ->assertJson(['total_unmapped_outlet' => 2]);

        // With refresh=1 -> recomputed value 3
        $this->actingAs($admin)->getJson(route('outlet.unmapped.stats', ['refresh' => 1]))
            ->assertOk()
            ->assertJson(['total_unmapped_outlet' => 3]);
    }
}
