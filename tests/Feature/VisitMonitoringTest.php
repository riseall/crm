<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class VisitMonitoringTest extends TestCase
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
            $table->string('jabatan')->nullable();
            $table->boolean('is_active')->default(true);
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
        $dwh->create('sfa_call_plan_dashboards', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('call_plan_id')->nullable();
            $table->date('visit_date');
            $table->string('pic_nik')->nullable();
            $table->string('pic_nama')->nullable();
            $table->string('pic_jabatan')->nullable();
            $table->string('branch_name')->nullable();
            $table->string('branch_code')->nullable();
            $table->string('location_code')->nullable();
            $table->string('location_name')->nullable();
            $table->string('outlet_code')->nullable();
            $table->string('outlet_name')->nullable();
            $table->tinyInteger('is_doctor')->default(0);
            $table->string('customer_channel_name')->nullable();
            $table->string('customer_name')->nullable();
            $table->string('doctor_name')->nullable();
            $table->string('specialist')->nullable();
            $table->string('pilar_name')->nullable();
            $table->string('visit_latitude')->nullable();
            $table->string('visit_longitude')->nullable();
            $table->string('start_visit_time')->nullable();
            $table->string('end_visit_time')->nullable();
            $table->string('in_outlet_time')->nullable();
            $table->text('visit_resume')->nullable();
            $table->text('customer_discussion')->nullable();
            $table->text('product_detailing')->nullable();
            $table->string('actual_approval_status')->nullable();
            $table->string('visit_status')->nullable();
        });

        $dwh->create('sfa_visit_target_achievements', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->date('visit_date');
            $table->string('nik');
            $table->string('employee')->nullable();
            $table->string('position')->nullable();
            $table->decimal('target', 12, 2)->default(0);
            $table->decimal('konversi_leave', 12, 2)->default(0);
            $table->integer('total_kunjungan')->default(0);
            $table->integer('user_visit')->default(0);
            $table->integer('outlet_visit')->default(0);
        });

        $dwh->create('crm_sellout_summary', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->dateTime('tgl_faktur');
            $table->string('dist')->default('KFTD');
            $table->string('id_outlet')->nullable();
            $table->string('id_konversi')->nullable();
            $table->string('code_product')->nullable();
            $table->string('code_prod_ph')->nullable();
            $table->string('desc')->nullable();
            $table->string('pilar_sub')->nullable();
            $table->string('divisi')->nullable();
            $table->string('regional')->nullable();
            $table->decimal('netto', 20, 4)->default(0);
        });

        $dwh->create('crm_mst_mappings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_coverage');
            $table->string('cov_desc')->nullable();
            $table->string('cov_ket_cbg')->nullable();
            $table->string('cov_pilar')->nullable();
            $table->unsignedTinyInteger('cov_level')->nullable();
            $table->string('cov_level_desc')->nullable();
            $table->string('cov_nik')->nullable();
            $table->date('valid_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        $dwh->create('crm_mst_outlets', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_coverage');
            $table->softDeletes();
        });

        $dwh->create('crm_mst_regional', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_coverage');
            $table->string('sub_divisi')->nullable();
            $table->string('regional')->nullable();
            $table->boolean('is_active')->default(true);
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
            $table->string('pilar');
            $table->string('id_coverage');
            $table->softDeletes();
        });

        $dwh->create('crm_mst_cust_dist', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_konversi');
            $table->string('dist')->nullable();
            $table->string('id_outlet')->nullable();
        });

        $dwh->create('crm_mst_products', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_coverage');
            $table->string('pt_ph');
            $table->softDeletes();
        });

        $dwh->create('v_pt_mstr_dist', function (Blueprint $table) {
            $table->string('pt_ph')->nullable();
            $table->string('pt_desc')->nullable();
            $table->string('dist')->nullable();
            $table->string('pilar_sub')->nullable();
        });
    }

    private function createUserWithPermissions(string $roleName, string $nik, array $permissions): User
    {
        $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
        foreach ($permissions as $permName) {
            $perm = Permission::firstOrCreate(['name' => $permName, 'guard_name' => 'web']);
            $role->givePermissionTo($perm);
        }

        $user = User::create([
            'nik'       => $nik,
            'name'      => $roleName . ' ' . $nik,
            'email'     => $nik . '@example.com',
            'jabatan'   => $roleName,
            'is_active' => true,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function seedVisitFixtures(): void
    {
        // Coverage hierarchy: Regional 1 (110 -> 1101) vs Regional 2 (210 -> 2101)
        DB::connection('db_dwh')->table('crm_mst_mappings')->insert([
            [
                'id_coverage'    => '110',
                'cov_desc'       => 'RM BARAT',
                'cov_pilar'      => 'Ethical',
                'cov_level'      => 2,
                'cov_level_desc' => 'REGIONAL MANAGER',
                'cov_nik'        => 'NIK-RM-1',
                'is_active'      => 1,
            ],
            [
                'id_coverage'    => '1101',
                'cov_desc'       => 'AM JAKARTA',
                'cov_pilar'      => 'Ethical',
                'cov_level'      => 4,
                'cov_level_desc' => 'AREA MANAGER',
                'cov_nik'        => 'NIK-AM-1',
                'is_active'      => 1,
            ],
            [
                'id_coverage'    => '110101',
                'cov_desc'       => 'SAM JAKARTA',
                'cov_pilar'      => 'Ethical',
                'cov_level'      => 3,
                'cov_level_desc' => 'SENIOR AREA MANAGER',
                'cov_nik'        => 'NIK-SAM-1',
                'is_active'      => 1,
            ],
            [
                'id_coverage'    => '210',
                'cov_desc'       => 'RM TIMUR',
                'cov_pilar'      => 'Ethical',
                'cov_level'      => 2,
                'cov_level_desc' => 'REGIONAL MANAGER',
                'cov_nik'        => 'NIK-RM-2',
                'is_active'      => 1,
            ],
            [
                'id_coverage'    => '2101',
                'cov_desc'       => 'AM SURABAYA',
                'cov_pilar'      => 'OTC',
                'cov_level'      => 4,
                'cov_level_desc' => 'AREA MANAGER',
                'cov_nik'        => 'NIK-AM-2',
                'is_active'      => 1,
            ],
        ]);

        // Visit call plans on 2026-11-10
        DB::connection('db_dwh')->table('sfa_call_plan_dashboards')->insert([
            [
                'call_plan_id'           => 'CP-1',
                'visit_date'             => '2026-11-10',
                'pic_nik'                => 'NIK-AM-1',
                'pic_nama'               => 'Budi AM',
                'pic_jabatan'            => 'AREA MANAGER',
                'branch_name'            => 'JKT-1',
                'location_code'          => 'OUT-001',
                'location_name'          => 'RS HARAPAN',
                'outlet_code'            => 'OUT-001',
                'outlet_name'            => 'RS HARAPAN',
                'is_doctor'              => 1,
                'customer_channel_name'  => 'DOKTER',
                'customer_name'          => 'DR. ANDI',
                'doctor_name'            => 'DR. ANDI',
                'specialist'             => 'PENYAKIT DALAM',
                'pilar_name'             => 'ETHICOM',
                'visit_latitude'         => '-6.2000',
                'visit_longitude'        => '106.8000',
                'start_visit_time'       => '09:00:00',
                'end_visit_time'         => '09:30:00',
                'in_outlet_time'         => '30 menit',
                'visit_resume'           => 'Resume diskusi RS Harapan',
                'customer_discussion'    => 'Stok aman',
                'product_detailing'      => 'Produk A',
                'actual_approval_status' => 'APPROVED',
                'visit_status'           => 'VISITED',
            ],
            [
                'call_plan_id'           => 'CP-2',
                'visit_date'             => '2026-11-10',
                'pic_nik'                => 'NIK-SAM-1',
                'pic_nama'               => 'Sari SAM',
                'pic_jabatan'            => 'SENIOR AREA MANAGER',
                'branch_name'            => 'JKT-1',
                'location_code'          => 'OUT-002',
                'location_name'          => 'APOTEK SEHAT',
                'outlet_code'            => 'OUT-002',
                'outlet_name'            => 'APOTEK SEHAT',
                'is_doctor'              => 0,
                'customer_channel_name'  => 'APOTEK',
                'customer_name'          => 'APOTEK SEHAT',
                'doctor_name'            => null,
                'specialist'             => null,
                'pilar_name'             => 'OGB',
                'visit_latitude'         => '-6.2100',
                'visit_longitude'        => '106.8100',
                'start_visit_time'       => '10:00:00',
                'end_visit_time'         => '10:20:00',
                'in_outlet_time'         => '20 menit',
                'visit_resume'           => 'Resume Apotek Sehat',
                'customer_discussion'    => 'Order baru',
                'product_detailing'      => 'Produk OGB',
                'actual_approval_status' => 'APPROVED',
                'visit_status'           => 'VISITED',
            ],
            [
                'call_plan_id'           => 'CP-3',
                'visit_date'             => '2026-11-10',
                'pic_nik'                => 'NIK-AM-2',
                'pic_nama'               => 'Dedi Timur',
                'pic_jabatan'            => 'AREA MANAGER',
                'branch_name'            => 'SBY-1',
                'location_code'          => 'OUT-999',
                'location_name'          => 'RS TIMUR',
                'outlet_code'            => 'OUT-999',
                'outlet_name'            => 'RS TIMUR',
                'is_doctor'              => 1,
                'customer_channel_name'  => 'DOKTER',
                'customer_name'          => 'DR. TIMUR',
                'doctor_name'            => 'DR. TIMUR',
                'specialist'             => 'ANAK',
                'pilar_name'             => 'OTC',
                'visit_latitude'         => '-7.2500',
                'visit_longitude'        => '112.7500',
                'start_visit_time'       => '11:00:00',
                'end_visit_time'         => '11:25:00',
                'in_outlet_time'         => '25 menit',
                'visit_resume'           => 'Resume RS Timur',
                'customer_discussion'    => 'Follow up',
                'product_detailing'      => 'Produk OTC',
                'actual_approval_status' => 'APPROVED',
                'visit_status'           => 'VISITED',
            ],
        ]);

        // Sellout records including 23:59:59 timestamp & lowercase ethicom/ethiprom variants
        DB::connection('db_dwh')->table('crm_mst_cust')->insert([
            [
                'id_konversi' => 'OUT-001',
                'nama_outlet' => 'RS HARAPAN',
                'kota'        => 'JAKARTA',
                'segment'     => 'RS',
            ],
            [
                'id_konversi' => 'OUT-002',
                'nama_outlet' => 'APOTEK SEHAT',
                'kota'        => 'JAKARTA',
                'segment'     => 'APOTEK',
            ],
        ]);

        DB::connection('db_dwh')->table('crm_sellout_summary')->insert([
            [
                'tgl_faktur'  => '2026-11-10 23:59:59',
                'id_konversi' => 'OUT-001',
                'pilar_sub'   => 'Ethicom',
                'netto'       => 1500000,
            ],
            [
                'tgl_faktur'  => '2026-11-10 14:15:00',
                'id_konversi' => 'OUT-001',
                'pilar_sub'   => 'ETHIPROM',
                'netto'       => 500000,
            ],
            [
                'tgl_faktur'  => '2026-11-10 08:00:00',
                'id_konversi' => 'OUT-002',
                'pilar_sub'   => 'OGB',
                'netto'       => 250000,
            ],
        ]);
    }

    public function test_visit_realization_aggregates_sql_includes_eod_sellout_and_paginates_table(): void
    {
        $this->seedVisitFixtures();
        $user = $this->createUserWithPermissions('Marketing Insight', 'MI-01', ['view-kunjungan-realisasi']);

        // Index must not preload outlets and must not embed the dead detail modal.
        $indexRes = $this->actingAs($user)->get('/visits');
        $indexRes->assertOk();
        $indexRes->assertViewHas('outlets', []);
        $indexRes->assertDontSee('modalVisitDetail');

        // Lightweight /visits/data returns summary + map_markers with canonical sellout breakdown.
        $dataRes = $this->actingAs($user)->getJson('/visits/data?start_date=2026-11-10&end_date=2026-11-10');
        $dataRes->assertOk();
        $dataRes->assertJsonPath('summary.total_kunjungan', 3);
        $dataRes->assertJsonPath('summary.jumlah_ff', 3);
        $dataRes->assertJsonPath('summary.jumlah_user_terkunjungi', 2);
        $this->assertEquals(2250000, (float) $dataRes->json('summary.total_realisasi'));

        $markers = collect($dataRes->json('map_markers'))->keyBy('outlet_name');
        $this->assertEquals(2000000, (float) $markers['RS HARAPAN']['selling_out_total']);
        $this->assertEquals(1500000, (float) $markers['RS HARAPAN']['selling_breakdown']['ETHICOM']);
        $this->assertEquals(500000, (float) $markers['RS HARAPAN']['selling_breakdown']['ETHIPROM']);
        $this->assertEquals(250000, (float) $markers['APOTEK SEHAT']['selling_out_total']);
        $this->assertEquals(250000, (float) $markers['APOTEK SEHAT']['selling_breakdown']['OGB']);

        // Server-side DataTable paginates (length=1) while preserving filtered footer totals.
        $tableRes = $this->actingAs($user)->getJson('/visits/table?start_date=2026-11-10&end_date=2026-11-10&draw=1&start=0&length=1');
        $tableRes->assertOk();
        $tableRes->assertJsonPath('recordsTotal', 3);
        $tableRes->assertJsonPath('recordsFiltered', 3);
        $this->assertCount(1, $tableRes->json('data'));
        $tableRes->assertJsonPath('totals.total_kunjungan', 3);
        $this->assertEquals(2250000, (float) $tableRes->json('totals.total_selling_out'));
    }

    public function test_visit_scoping_filters_and_shared_outlet_lookup_permissions(): void
    {
        $this->seedVisitFixtures();

        // Regional Manager 1 (cov_nik = NIK-RM-1, id_coverage = 110 -> descendants 1101, 110101).
        $rmUser = $this->createUserWithPermissions('Regional Manager', 'NIK-RM-1', [
            'view-kunjungan-realisasi',
            'view-detail-kunjungan',
        ]);

        // Cross-region NIK (?nik=NIK-AM-2 in 2101) must be rejected with 403.
        $this->actingAs($rmUser)
            ->get('/visits?nik=NIK-AM-2')
            ->assertStatus(403);

        // RM user must not see cross-region doctors via detail-doctors or cross-region markers.
        $docOutOfScope = $this->actingAs($rmUser)
            ->getJson('/visits/detail-doctors?start_date=2026-11-10&end_date=2026-11-10&nik=NIK-AM-2&location_code=OUT-999');
        $docOutOfScope->assertOk();
        $this->assertCount(0, $docOutOfScope->json('data'));

        $docInScope = $this->actingAs($rmUser)
            ->getJson('/visits/detail-doctors?start_date=2026-11-10&end_date=2026-11-10&nik=NIK-AM-1&location_code=OUT-001');
        $docInScope->assertOk();
        $this->assertCount(1, $docInScope->json('data'));

        // level[]=AM must exclude SENIOR AREA MANAGER (NIK-SAM-1), keeping only NIK-AM-1.
        $amOnlyRes = $this->actingAs($rmUser)
            ->getJson('/visits/data?start_date=2026-11-10&end_date=2026-11-10&level[]=AM');
        $amOnlyRes->assertOk();
        $amOnlyRes->assertJsonPath('summary.total_kunjungan', 1);

        // divisi[]=Ethical filters ETHIC* only (1 row in region 1); divisi[]=Reguler includes ETHICOM & OGB (2 rows); divisi[]=OTC excludes them (0 rows).
        $ethRes = $this->actingAs($rmUser)
            ->getJson('/visits/data?start_date=2026-11-10&end_date=2026-11-10&divisi[]=Ethical');
        $ethRes->assertOk();
        $ethRes->assertJsonPath('summary.total_kunjungan', 1);

        $regRes = $this->actingAs($rmUser)
            ->getJson('/visits/data?start_date=2026-11-10&end_date=2026-11-10&divisi[]=Reguler');
        $regRes->assertOk();
        $regRes->assertJsonPath('summary.total_kunjungan', 2);

        $otcRes = $this->actingAs($rmUser)
            ->getJson('/visits/data?start_date=2026-11-10&end_date=2026-11-10&divisi[]=OTC');
        $otcRes->assertOk();
        $otcRes->assertJsonPath('summary.total_kunjungan', 0);

        // A user who ONLY has view-detail-kunjungan can query the shared outlet-lookup endpoint.
        $detailOnlyUser = $this->createUserWithPermissions('Detail Viewer', 'DET-01', ['view-detail-kunjungan']);
        $lookupRes = $this->actingAs($detailOnlyUser)
            ->getJson('/visits/outlet-lookup?q=HARAPAN');
        $lookupRes->assertOk();
        $this->assertNotEmpty($lookupRes->json('results'));
    }

    public function test_visit_details_dynamic_call_rate_scoped_fallback_and_server_side_table(): void
    {
        $this->seedVisitFixtures();

        // Active FF users in mysql for fallback roster verification when sfa_visit_target_achievements is empty.
        User::create([
            'nik'       => 'NIK-AM-1',
            'name'      => 'Budi AM',
            'email'     => 'budi@example.com',
            'jabatan'   => 'AREA MANAGER',
            'is_active' => true,
        ]);
        User::create([
            'nik'       => 'NIK-SAM-1',
            'name'      => 'Sari SAM',
            'email'     => 'sari@example.com',
            'jabatan'   => 'SENIOR AREA MANAGER',
            'is_active' => true,
        ]);
        User::create([
            'nik'       => 'NIK-AM-2',
            'name'      => 'Dedi Timur',
            'email'     => 'dedi@example.com',
            'jabatan'   => 'AREA MANAGER',
            'is_active' => true,
        ]);

        // Test 1: Fallback roster scoped to RM1 (should count 1 AM + 1 SAM in scope, NOT NIK-AM-2).
        // Range = 2026-11-01..2026-11-10 -> 10 calendar days -> 2 visits / 10 days = 0.2 Call Rate.
        $rmUser = $this->createUserWithPermissions('Regional Manager', 'NIK-RM-1', ['view-detail-kunjungan']);
        $fallbackRes = $this->actingAs($rmUser)
            ->getJson('/visit-details/data?start_date=2026-11-01&end_date=2026-11-10');
        $fallbackRes->assertOk();
        $fallbackRes->assertJsonPath('summary.total_am', 1);
        $fallbackRes->assertJsonPath('summary.total_sam', 1);
        $fallbackRes->assertJsonPath('summary.total_kunjungan', 2);
        $this->assertEquals(0.2, (float) $fallbackRes->json('summary.call_rate'));

        // Verify raw narrative text columns are NOT bloated into /visit-details/data markers,
        // and ARE served via /visit-details/table pagination.
        $markers = $fallbackRes->json('map_markers');
        $this->assertArrayNotHasKey('visit_resume', $markers[0]);

        $tableRes = $this->actingAs($rmUser)
            ->getJson('/visit-details/table?start_date=2026-11-01&end_date=2026-11-10&draw=1&start=0&length=1');
        $tableRes->assertOk();
        $tableRes->assertJsonPath('recordsTotal', 2);
        $this->assertCount(1, $tableRes->json('data'));
        $this->assertArrayHasKey('visit_resume', $tableRes->json('data.0'));

        // Test 2: Target table rows present + period change alters Call Rate dynamically.
        DB::connection('db_dwh')->table('sfa_visit_target_achievements')->insert([
            [
                'visit_date'      => '2026-11-10',
                'nik'             => 'NIK-AM-1',
                'employee'        => 'Budi AM',
                'position'        => 'AM',
                'target'          => 10,
                'konversi_leave'  => 1,
                'total_kunjungan' => 2,
                'user_visit'      => 1,
                'outlet_visit'    => 1,
            ],
        ]);

        // Global user over 5-day period (2026-11-10..2026-11-14): 2 target visits / 5 days = 0.4 Call Rate.
        $miUser = $this->createUserWithPermissions('Marketing Insight', 'MI-01', ['view-detail-kunjungan']);
        $targetRes = $this->actingAs($miUser)
            ->getJson('/visit-details/data?start_date=2026-11-10&end_date=2026-11-14');
        $targetRes->assertOk();
        $targetRes->assertJsonPath('summary.target_kunjungan', 10);
        $targetRes->assertJsonPath('summary.leave_conversion', 1);
        $targetRes->assertJsonPath('summary.total_kunjungan', 2);
        $this->assertEquals(0.4, (float) $targetRes->json('summary.call_rate'));
    }
}
