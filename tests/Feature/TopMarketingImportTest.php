<?php

namespace Tests\Feature;

use App\Models\TopMarketing;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use ZipArchive;

class TopMarketingImportTest extends TestCase
{
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.mysql' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
            'database.connections.db_dwh' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ],
        ]);

        DB::purge('mysql');
        DB::purge('db_dwh');
        Cache::flush();

        $this->createSchemas();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_it_imports_xlsx_per_quarter_in_chunks_and_preserves_other_quarters(): void
    {
        $user = $this->actingAsMasterUser();

        TopMarketing::query()->insert([
            [
                'tahun' => '2026',
                'bulan' => 1,
                'pilar' => 'OLD_Q1',
                'val_net' => 100,
                'unit' => 1,
            ],
            [
                'tahun' => '2026',
                'bulan' => 4,
                'pilar' => 'KEEP_Q2',
                'val_net' => 500,
                'unit' => 5,
            ],
        ]);

        // 90 baris lintas bulan 1, 2, 3 untuk memverifikasi streaming + multi-chunk insert (chunk sqlite = 40).
        $rows = [
            ['tahun', 'bulan', 'divisi', 'region', 'pm', 'pilar', 'kode_ph', 'nama_prod', 'segment', 'id_cbg', 'unit', 'val_net'],
        ];
        for ($i = 1; $i <= 90; $i++) {
            $month = (($i - 1) % 3) + 1;
            $rows[] = ['2026', (string) $month, 'REGULER', '1', '3.1', 'ETHICOM', 'PH-' . $i, 'Produk ' . $i, 'RS', 'CBG-1', '2.5', '1500.5'];
        }

        $xlsxPath = $this->createXlsxFile($rows);
        $uploadedFile = new UploadedFile($xlsxPath, 'top_q1_2026.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

        $response = $this->actingAs($user)->postJson('/top-marketing/upload', [
            'tahun' => 2026,
            'triwulan' => 1,
            'file' => $uploadedFile,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.quarter', 1)
            ->assertJsonPath('data.year', 2026)
            ->assertJsonPath('data.inserted', 90);

        $this->assertSame(0, TopMarketing::query()->where('pilar', 'OLD_Q1')->count());
        $this->assertSame(1, TopMarketing::query()->where('pilar', 'KEEP_Q2')->where('bulan', 4)->count());
        $this->assertSame(30, TopMarketing::query()->where('tahun', '2026')->where('bulan', 1)->count());
        $this->assertSame(30, TopMarketing::query()->where('tahun', '2026')->where('bulan', 2)->count());
        $this->assertSame(30, TopMarketing::query()->where('tahun', '2026')->where('bulan', 3)->count());
    }

    public function test_it_rolls_back_and_rejects_rows_outside_selected_quarter(): void
    {
        $user = $this->actingAsMasterUser();

        TopMarketing::query()->insert([
            'tahun' => '2026',
            'bulan' => 2,
            'pilar' => 'EXISTING_Q1',
            'val_net' => 999,
            'unit' => 9,
        ]);

        $csvPath = $this->createCsvFile(
            "\xEF\xBB\xBFtahun;bulan;pilar;unit;val_net\n"
            . "2026;1;ETHICOM;1;1000\n"
            . "2026;4;ETHICOM;1;2000\n"
        );

        $uploadedFile = new UploadedFile($csvPath, 'bad_quarter.csv', 'text/csv', null, true);

        $response = $this->actingAs($user)->postJson('/top-marketing/upload', [
            'tahun' => 2026,
            'triwulan' => 1,
            'file' => $uploadedFile,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        $this->assertSame(1, TopMarketing::query()->where('pilar', 'EXISTING_Q1')->where('bulan', 2)->count());
        $this->assertSame(0, TopMarketing::query()->where('pilar', 'ETHICOM')->count());
    }

    public function test_it_imports_semicolon_csv_for_quarter(): void
    {
        $user = $this->actingAsMasterUser();

        $csvPath = $this->createCsvFile(
            "\xEF\xBB\xBFtahun;bulan;pilar;unit;val_net\n"
            . "2026;7;ETHIPROM;3;3000\n"
            . "2026;8;ETHICOM;4;4000\n"
            . "2026;9;ETHICOM;5;5000\n"
        );

        $uploadedFile = new UploadedFile($csvPath, 'q3_2026.csv', 'text/csv', null, true);

        $response = $this->actingAs($user)->postJson('/top-marketing/upload', [
            'tahun' => 2026,
            'triwulan' => 3,
            'file' => $uploadedFile,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.inserted', 3);

        $this->assertSame(3, TopMarketing::query()->where('tahun', '2026')->whereIn('bulan', [7, 8, 9])->count());
    }

    private function actingAsMasterUser(): User
    {
        Permission::firstOrCreate(['name' => 'view-data-master', 'guard_name' => 'web']);

        $user = User::create([
            'nik' => '99999',
            'name' => 'Tester',
            'email' => 'tester@example.com',
        ]);
        $user->givePermissionTo('view-data-master');

        return $user;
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

        Schema::connection('db_dwh')->create('crm_top_marketing', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('tahun', 10)->index();
            $table->unsignedTinyInteger('bulan')->index();
            $table->string('divisi', 100)->nullable();
            $table->string('region', 100)->nullable();
            $table->string('kode_ph', 50)->nullable();
            $table->string('nama_prod', 255)->nullable();
            $table->string('pilar', 100)->nullable();
            $table->string('pm', 150)->nullable();
            $table->string('mr', 150)->nullable();
            $table->string('am', 150)->nullable();
            $table->string('sam', 150)->nullable();
            $table->string('rm', 150)->nullable();
            $table->string('gm', 150)->nullable();
            $table->string('segment', 100)->nullable();
            $table->string('cbg_new', 100)->nullable();
            $table->decimal('unit', 20, 4)->default(0);
            $table->decimal('val_net', 20, 4)->default(0);
            $table->timestamps();
        });
    }

    private function createCsvFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'topcsv_') . '.csv';
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }

    private function createXlsxFile(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'topxlsx_') . '.xlsx';
        $this->tempFiles[] = $path;

        $sharedStrings = [];
        $sharedIndex = [];
        $sheetRowsXml = '';

        foreach ($rows as $rowIdx => $row) {
            $excelRow = $rowIdx + 1;
            $cellsXml = '';

            foreach ($row as $colIdx => $value) {
                $colLetter = $this->columnLetters($colIdx);
                $ref = $colLetter . $excelRow;

                if ($rowIdx === 0 || ($colIdx % 2 === 0 && !is_numeric($value))) {
                    $strVal = (string) $value;
                    if (!array_key_exists($strVal, $sharedIndex)) {
                        $sharedIndex[$strVal] = count($sharedStrings);
                        $sharedStrings[] = $strVal;
                    }
                    $cellsXml .= '<c r="' . $ref . '" t="s"><v>' . $sharedIndex[$strVal] . '</v></c>';
                } elseif (is_numeric($value)) {
                    $cellsXml .= '<c r="' . $ref . '"><v>' . $value . '</v></c>';
                } else {
                    $escaped = htmlspecialchars((string) $value, ENT_XML1, 'UTF-8');
                    $cellsXml .= '<c r="' . $ref . '" t="inlineStr"><is><t>' . $escaped . '</t></is></c>';
                }
            }

            $sheetRowsXml .= '<row r="' . $excelRow . '">' . $cellsXml . '</row>';
        }

        $sharedXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($sharedStrings) . '" uniqueCount="' . count($sharedStrings) . '">';
        foreach ($sharedStrings as $str) {
            $sharedXml .= '<si><t>' . htmlspecialchars($str, ENT_XML1, 'UTF-8') . '</t></si>';
        }
        $sharedXml .= '</sst>';

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetData>' . $sheetRowsXml . '</sheetData>'
            . '</worksheet>';

        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', $sharedXml);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        $zip->close();

        return $path;
    }

    private function columnLetters(int $index): string
    {
        $letters = '';
        $num = $index + 1;
        while ($num > 0) {
            $mod = ($num - 1) % 26;
            $letters = chr(65 + $mod) . $letters;
            $num = intdiv($num - 1, 26);
        }

        return $letters;
    }
}
