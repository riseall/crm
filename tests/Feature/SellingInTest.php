<?php

namespace Tests\Feature;

use App\Http\Requests\SellingInFilterRequest;
use App\Models\User;
use App\Services\SellingInQueryService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SellingInTest extends TestCase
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

        // Register fungsi MySQL di SQLite agar ph_tr_hist query (CONCAT_WS, DATE_FORMAT) jalan end-to-end.
        $eisPdo = DB::connection('db_eis')->getPdo();
        $eisPdo->sqliteCreateFunction('CONCAT', fn(...$args) => implode('', $args), -1);
        $eisPdo->sqliteCreateFunction('CONCAT_WS', function ($sep, ...$args) {
            return implode((string) $sep, array_filter($args, fn($v) => $v !== null && $v !== ''));
        }, -1);
        $eisPdo->sqliteCreateFunction('DATE_FORMAT', function ($date, $format) {
            if ($date === null || $date === '') {
                return null;
            }
            $ts = strtotime((string) $date);

            return $format === '%Y-%m' ? date('Y-m', $ts) : date('Y-m-d', $ts);
        }, 2);

        // Gunakan SQLite INTEGER cast pada test agar CASE promoPilarSql dapat dieksekusi di SQLite.
        $this->app->bind(SellingInQueryService::class, function () {
            return new class extends SellingInQueryService {
                public function promoPilarSql(string $column): string
                {
                    return str_replace(
                        'AS UNSIGNED',
                        'AS INTEGER',
                        parent::promoPilarSql($column)
                    );
                }
            };
        });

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
        $dwh->create('v_pt_mstr_dist', function (Blueprint $table) {
            $table->string('pt_ph')->nullable();
            $table->string('pt_desc')->nullable();
            $table->string('dist')->nullable();
        });
        $dwh->create('crm_mst_products', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_coverage');
            $table->string('pt_ph');
            $table->softDeletes();
        });
        $dwh->create('crm_mst_mappings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('id_coverage');
            $table->string('cov_desc')->nullable();
            $table->string('cov_pilar')->nullable();
            $table->unsignedTinyInteger('cov_level')->nullable();
            $table->string('cov_level_desc')->nullable();
            $table->string('cov_nik')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        $eis = Schema::connection('db_eis');
        $eis->create('ph_tr_hist', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->dateTime('tr_eff_date');
            $table->string('tr_part');
            $table->string('tr_desc1')->nullable();
            $table->string('tr_desc2')->nullable();
            $table->string('tr_promo')->nullable();
            $table->decimal('tr_price', 18, 2)->default(0);
            $table->decimal('tr_qty', 18, 2)->default(0);
        });
    }

    private function actingSellingInUser(): User
    {
        $perm = Permission::create(['name' => 'view-selling-in', 'guard_name' => 'web']);
        $role = Role::create(['name' => 'Marketing Insight', 'guard_name' => 'web']);
        $role->givePermissionTo($perm);

        $user = User::create([
            'nik'   => 'MK01',
            'name'  => 'KP Analyst',
            'email' => 'kp@example.test',
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_sell_in_view_uses_native_filter_bar_component_controls_for_product_and_pm(): void
    {
        $user = $this->actingSellingInUser();

        User::create(['nik' => 'PM01', 'name' => 'Feny Anna']);
        DB::connection('db_dwh')->table('v_pt_mstr_dist')->insert([
            ['pt_ph' => 'P001', 'pt_desc' => 'ANTIMO TABLET', 'dist' => 'AAM'],
        ]);
        DB::connection('db_dwh')->table('crm_mst_mappings')->insert([
            ['id_coverage' => '3.11', 'cov_level_desc' => 'PM', 'cov_nik' => 'PM01', 'cov_desc' => 'PM ETHICOM', 'is_active' => 1],
            ['id_coverage' => '3.12', 'cov_level_desc' => 'PM', 'cov_nik' => 'PM99', 'cov_desc' => 'PM NONAKTIF', 'is_active' => 0],
        ]);

        $options = app(SellingInQueryService::class)->getFilterOptions();
        $this->assertCount(1, $options['products']);
        $this->assertCount(1, $options['pms']);
        $this->assertSame('PM01', $options['pms'][0]['value']);

        $html = view('page.dashboard.sell_in', [
            'pilars'   => ['ETHIPROM', 'ETHICOM', 'OGB', 'OTC', 'ALKES', 'TOLL IN', 'EXPORT'],
            'products' => $options['products'],
            'pms'      => $options['pms'],
            'months'   => [11 => 'November'],
            'years'    => [2026],
        ])->render();

        $this->assertStringContainsString('id="filterProduct"', $html);
        $this->assertStringContainsString('id="filterPm"', $html);
        $this->assertStringContainsString('ANTIMO TABLET', $html);
        $this->assertStringContainsString('Feny Anna', $html);
        $this->assertStringNotContainsString('filter-item-product', $html);
        $this->assertStringNotContainsString('pmLookup', $html);
        $this->assertStringContainsString('<th class="text-right">Value</th>', $html);
    }

    public function test_top_pm_and_pilars_and_top_produk_aggregate_directly_without_temp_tables(): void
    {
        Carbon::setTestNow('2026-11-10 10:00:00');
        $user = $this->actingSellingInUser();

        User::create(['nik' => 'PM01', 'name' => 'Feny Anna']);
        // PM02 sengaja tidak ada di tabel users untuk menguji fallback cov_desc.
        DB::connection('db_dwh')->table('crm_mst_mappings')->insert([
            ['id_coverage' => '3.11', 'cov_level_desc' => 'PM', 'cov_nik' => 'PM01', 'cov_desc' => 'PM ETHICAL', 'cov_pilar' => 'ETHICAL', 'is_active' => 1],
            ['id_coverage' => '3.11', 'cov_level_desc' => 'PM', 'cov_nik' => 'PM_OLD', 'cov_desc' => 'PM LAMA', 'cov_pilar' => 'ETHICOM', 'is_active' => 0],
            ['id_coverage' => '3.15', 'cov_level_desc' => 'PM', 'cov_nik' => 'PM02', 'cov_desc' => 'PM ALKES', 'cov_pilar' => 'ALKES', 'is_active' => 1],
        ]);
        DB::connection('db_dwh')->table('crm_mst_products')->insert([
            ['id_coverage' => '3.11', 'pt_ph' => 'P001'],
            ['id_coverage' => '3.15', 'pt_ph' => 'P002'],
        ]);

        // tr_qty negatif pada ph_tr_hist (netto = tr_price * (tr_qty * -1)).
        // P001 dijual di dua promo code berbeda (417 ETHICOM & 206 ETHIPROM) untuk menguji grouping by Produk.
        DB::connection('db_eis')->table('ph_tr_hist')->insert([
            ['tr_eff_date' => '2026-11-01 00:00:00', 'tr_part' => 'P001', 'tr_desc1' => 'Prod', 'tr_desc2' => 'One', 'tr_promo' => '417', 'tr_price' => 100, 'tr_qty' => -5],
            ['tr_eff_date' => '2026-11-02 00:00:00', 'tr_part' => 'P001', 'tr_desc1' => 'Prod', 'tr_desc2' => 'One', 'tr_promo' => '206', 'tr_price' => 100, 'tr_qty' => -3],
            ['tr_eff_date' => '2026-11-03 00:00:00', 'tr_part' => 'P002', 'tr_desc1' => 'Prod', 'tr_desc2' => 'Alkes', 'tr_promo' => '510', 'tr_price' => 200, 'tr_qty' => -2],
        ]);

        // Verifikasi query langsung ke ph_tr_hist tanpa CREATE TEMPORARY TABLE / fromSub.
        DB::connection('db_eis')->enableQueryLog();
        $topPm = $this->actingAs($user)
            ->postJson('/selling-in/top-pm', ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'])
            ->assertOk()
            ->json();
        $eisQueries = DB::connection('db_eis')->getQueryLog();
        DB::connection('db_eis')->disableQueryLog();

        $this->assertCount(1, $eisQueries);
        $this->assertStringNotContainsString('tmp_selling_in', strtolower($eisQueries[0]['query']));
        $this->assertCount(2, $topPm);
        $this->assertSame('Feny Anna', $topPm[0]['name']);
        $this->assertSame(800, $topPm[0]['total_netto']);
        $this->assertSame(1, $topPm[0]['total_sku']);
        $this->assertContains($topPm[0]['pilar'], ['ETHICOM', 'ETHIPROM']);
        $this->assertSame('PM ALKES', $topPm[1]['name']);
        $this->assertSame(400, $topPm[1]['total_netto']);

        // Grafik by Pilar harus menyertakan ALKES (510).
        $pilarChart = $this->actingAs($user)
            ->postJson('/selling-in/chart/pilar', ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'])
            ->assertOk()
            ->json();
        $this->assertContains('ALKES', $pilarChart['labels']);

        // Grafik by Produk harus menggabungkan P001 (tidak terpecah per tr_promo).
        $topProduk = $this->actingAs($user)
            ->postJson('/selling-in/top-produk', ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'])
            ->assertOk()
            ->json();
        $this->assertCount(2, $topProduk);
        $this->assertSame('P001', $topProduk[0]['kode']);
        $this->assertSame(800, $topProduk[0]['total_netto']);

        // Filter ETHICAL harus otomatis diekspansi ke ETHICOM & ETHIPROM.
        $req = SellingInFilterRequest::create('/selling-in/chart/pilar', 'POST', ['pilar' => ['ETHICAL']]);
        $req->setContainer($this->app)->validateResolved();
        $this->assertSame(['ETHICOM', 'ETHIPROM'], $req->input('pilar'));

        // Grafik harian bulan berjalan harus berhenti di Carbon::today (10 Nov -> 10 titik).
        $daily = $this->actingAs($user)
            ->postJson('/selling-in/chart/hari', ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'])
            ->assertOk()
            ->json();
        $this->assertCount(10, $daily['labels']);

        // Tabel detail harus mendukung pencarian nama PM dan sorting.
        $tableRes = $this->actingAs($user)
            ->postJson('/selling-in/table', [
                'start_date' => '2026-11-01',
                'end_date'   => '2026-11-30',
                'search'     => ['value' => 'Feny'],
                'order'      => [['column' => 8, 'dir' => 'asc']],
            ])
            ->assertOk()
            ->json();
        $this->assertSame(3, $tableRes['recordsTotal']);
        $this->assertSame(2, $tableRes['recordsFiltered']);
        $this->assertSame('P001', $tableRes['data'][0]['kode_produk']);
        $this->assertSame(300, (int) $tableRes['data'][0]['netto']);
        $this->assertSame('Feny Anna', $tableRes['data'][0]['pm_name']);
    }
}
