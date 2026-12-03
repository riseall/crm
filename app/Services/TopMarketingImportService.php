<?php

namespace App\Services;

use App\Models\TopMarketing;
use Generator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use XMLReader;
use ZipArchive;

class TopMarketingImportService
{
    private const QUARTER_MONTHS = [
        1 => [1, 2, 3],
        2 => [4, 5, 6],
        3 => [7, 8, 9],
        4 => [10, 11, 12],
    ];

    private const REQUIRED_HEADERS = ['bulan', 'pilar', 'val_net'];

    private const INSERT_COLUMNS = [
        'tahun',
        'bulan',
        'divisi',
        'region',
        'kode_ph',
        'nama_prod',
        'pilar',
        'pm',
        'mr',
        'am',
        'sam',
        'rm',
        'gm',
        'segment',
        'cbg_new',
        'unit',
        'val_net',
        'created_at',
        'updated_at',
    ];

    private const HEADER_ALIASES = [
        'tahun' => ['tahun', 'year'],
        'bulan' => ['bulan', 'month'],
        'divisi' => ['divisi'],
        'region' => ['region'],
        'gm' => ['gm'],
        'rm' => ['rm'],
        'sam' => ['sam'],
        'am' => ['am'],
        'mr' => ['mr'],
        'pm' => ['pm'],
        'pilar' => ['pilar'],
        'kode_ph' => ['kode_ph', 'kode ph', 'kode produk', 'kode_produk', 'pt_ph', 'ph'],
        'nama_prod' => ['nama_prod', 'nama prod', 'nama_produk', 'nama produk', 'produk', 'product'],
        'segment' => ['segment', 'segmen'],
        'cbg_new' => ['cbg_new', 'id_cbg'],
        'unit' => ['unit', 'qty', 'quantity'],
        'val_net' => ['val_net', 'val nett'],
    ];

    /** @var array<string, int> */
    private array $columnIndexCache = [];

    public function import(UploadedFile $file, int $quarter, int $year): array
    {
        if (!isset(self::QUARTER_MONTHS[$quarter])) {
            throw new InvalidArgumentException('Triwulan harus bernilai 1 sampai 4.');
        }

        @set_time_limit(0);

        $quarterMonths = self::QUARTER_MONTHS[$quarter];
        $connection = DB::connection('db_dwh');
        $connection->disableQueryLog();

        $inserted = $connection->transaction(function () use ($file, $quarter, $quarterMonths, $year, $connection) {
            TopMarketing::query()
                ->where('tahun', (string) $year)
                ->whereIn('bulan', $quarterMonths)
                ->delete();

            $chunkSize = $connection->getDriverName() === 'sqlite' ? 40 : 2500;
            $pdo = $connection->getPdo();
            $headerMap = null;
            $errors = [];
            $chunk = [];
            $insertedCount = 0;
            $hasDataRow = false;
            $now = now()->format('Y-m-d H:i:s');
            $yearStr = (string) $year;

            foreach ($this->iterateRows($file) as $lineNumber => $row) {
                if ($headerMap === null) {
                    $headerMap = $this->mapAndValidateHeaders($row);
                    continue;
                }

                if ($this->isEmptyRow($row)) {
                    continue;
                }

                $hasDataRow = true;
                $record = $this->buildRecord($row, $headerMap, $quarter, $quarterMonths, $year, $yearStr, $lineNumber, $now, $errors);

                if ($record !== null && empty($errors)) {
                    $chunk[] = $record;

                    if (count($chunk) >= $chunkSize) {
                        $this->insertChunk($connection, $pdo, $chunk);
                        $insertedCount += count($chunk);
                        $chunk = [];
                    }
                }

                if (count($errors) >= 10) {
                    break;
                }
            }

            if ($headerMap === null || !$hasDataRow) {
                throw new InvalidArgumentException('File tidak memiliki baris data.');
            }

            if (!empty($errors)) {
                throw new InvalidArgumentException(implode(' ', $errors));
            }

            if (!empty($chunk)) {
                $this->insertChunk($connection, $pdo, $chunk);
                $insertedCount += count($chunk);
            }

            if ($insertedCount === 0) {
                throw new InvalidArgumentException('Tidak ada data valid untuk diupload.');
            }

            return $insertedCount;
        });

        SelloutQueryService::bumpCacheVersion('top');

        return [
            'quarter' => $quarter,
            'months' => $quarterMonths,
            'year' => $year,
            'inserted' => $inserted,
        ];
    }

    private function insertChunk(ConnectionInterface $connection, PDO $pdo, array $chunk): void
    {
        $table = $connection->getTablePrefix() . 'crm_top_marketing';
        $colsSql = '`' . implode('`,`', self::INSERT_COLUMNS) . '`';
        $rowsSql = [];

        foreach ($chunk as $record) {
            $valuesSql = [];
            foreach ($record as $value) {
                if ($value === null) {
                    $valuesSql[] = 'NULL';
                } elseif (is_int($value) || is_float($value)) {
                    $valuesSql[] = (string) $value;
                } else {
                    $valuesSql[] = $pdo->quote((string) $value);
                }
            }
            $rowsSql[] = '(' . implode(',', $valuesSql) . ')';
        }

        // Raw multi-row INSERT menghindari ribuan placeholder prepared statement per batch.
        $connection->unprepared("INSERT INTO `{$table}` ({$colsSql}) VALUES " . implode(',', $rowsSql));
    }

    private function mapAndValidateHeaders(array $headerRow): array
    {
        $headerMap = $this->mapHeaders($headerRow);
        $missing = array_values(array_filter(self::REQUIRED_HEADERS, fn($key) => !array_key_exists($key, $headerMap)));

        if (!empty($missing)) {
            throw new InvalidArgumentException('Header wajib belum ada: ' . implode(', ', $missing) . '.');
        }

        return $headerMap;
    }

    private function buildRecord(
        array $row,
        array $headerMap,
        int $quarter,
        array $quarterMonths,
        int $year,
        string $yearStr,
        int $line,
        string $now,
        array &$errors
    ): ?array {
        $rawYear = $this->cell($row, $headerMap, 'tahun');
        if ($rawYear !== null && (!is_numeric($rawYear) || (int) $rawYear !== $year)) {
            $errors[] = "Baris {$line}: tahun ({$rawYear}) tidak sesuai dengan tahun upload ({$year}).";
        }

        $rowMonth = $this->parseMonth($this->cell($row, $headerMap, 'bulan'));
        if ($rowMonth === null || !in_array($rowMonth, $quarterMonths, true)) {
            $errors[] = "Baris {$line}: bulan harus berada pada Q{$quarter} (" . implode(', ', $quarterMonths) . ').';
        }

        $pilar = $this->cell($row, $headerMap, 'pilar');
        if ($pilar === null || $pilar === '') {
            $errors[] = "Baris {$line}: pilar wajib diisi.";
        }

        $unit = $this->decimalCell($row, $headerMap, 'unit');
        $valNet = $this->decimalCell($row, $headerMap, 'val_net');
        if ($valNet === null) {
            $errors[] = "Baris {$line}: val_net harus berupa angka.";
        }

        if (!empty($errors)) {
            return null;
        }

        return [
            $yearStr,
            $rowMonth ?? 0,
            $this->cell($row, $headerMap, 'divisi'),
            $this->cell($row, $headerMap, 'region'),
            $this->cell($row, $headerMap, 'kode_ph'),
            $this->cell($row, $headerMap, 'nama_prod'),
            $pilar,
            $this->cell($row, $headerMap, 'pm'),
            $this->cell($row, $headerMap, 'mr'),
            $this->cell($row, $headerMap, 'am'),
            $this->cell($row, $headerMap, 'sam'),
            $this->cell($row, $headerMap, 'rm'),
            $this->cell($row, $headerMap, 'gm'),
            $this->cell($row, $headerMap, 'segment'),
            $this->cell($row, $headerMap, 'cbg_new'),
            $unit ?? 0,
            $valNet,
            $now,
            $now,
        ];
    }

    private function iterateRows(UploadedFile $file): Generator
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $path = $file->getRealPath() ?: $file->getPathname();

        if ($extension === 'csv') {
            yield from $this->iterateCsvRows($path);
            return;
        }

        if ($extension === 'xlsx') {
            yield from $this->iterateXlsxRows($path);
            return;
        }

        throw new InvalidArgumentException('Format file harus .xlsx atau .csv.');
    }

    private function iterateCsvRows(string $path): Generator
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw new RuntimeException('File CSV tidak bisa dibaca.');
        }

        try {
            $firstLine = fgets($handle);
            if ($firstLine === false) {
                return;
            }

            $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';
            rewind($handle);

            $lineNumber = 0;
            while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
                $lineNumber++;
                yield $lineNumber => $row;
            }
        } finally {
            fclose($handle);
        }
    }

    private function iterateXlsxRows(string $path): Generator
    {
        $realPath = realpath($path) ?: $path;
        $zip = new ZipArchive();

        if ($zip->open($realPath) !== true) {
            throw new RuntimeException('File Excel tidak bisa dibuka.');
        }

        $hasSharedStrings = $zip->locateName('xl/sharedStrings.xml') !== false;
        $sheetPath = $this->firstWorksheetPath($zip);
        $zip->close();

        $sharedStrings = $hasSharedStrings ? $this->readSharedStrings($realPath) : [];

        $reader = new XMLReader();
        if (!$reader->open('zip://' . $realPath . '#' . $sheetPath, null, LIBXML_NONET)) {
            throw new RuntimeException('Worksheet pertama tidak bisa dibaca.');
        }

        try {
            $inRow = false;
            $inCell = false;
            $row = [];
            $lineNumber = 0;
            $nextColIndex = 0;
            $colIndex = 0;
            $cellType = '';
            $cellValue = '';

            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT) {
                    if ($reader->name === 'row') {
                        $rowAttr = (string) $reader->getAttribute('r');
                        $lineNumber = $rowAttr !== '' ? (int) $rowAttr : ($lineNumber + 1);

                        if ($reader->isEmptyElement) {
                            yield $lineNumber => [];
                            continue;
                        }

                        $inRow = true;
                        $row = [];
                        $nextColIndex = 0;
                    } elseif ($inRow && $reader->name === 'c') {
                        $reference = (string) $reader->getAttribute('r');
                        $colIndex = $reference !== '' ? $this->columnIndex($reference) : $nextColIndex;
                        $nextColIndex = $colIndex + 1;
                        $cellType = (string) $reader->getAttribute('t');
                        $cellValue = '';
                        $inCell = !$reader->isEmptyElement;
                    } elseif ($inCell && $reader->name === 'v') {
                        $cellValue = $reader->readString();
                    } elseif ($inCell && $cellType === 'inlineStr' && $reader->name === 'is') {
                        $cellValue = $this->readInlineString($reader);
                    }
                } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                    if ($reader->name === 'c' && $inCell) {
                        if ($cellType === 's' && $cellValue !== '') {
                            $cellValue = $sharedStrings[(int) $cellValue] ?? '';
                        }

                        $row[$colIndex] = $cellValue;
                        $inCell = false;
                    } elseif ($reader->name === 'row' && $inRow) {
                        $inRow = false;
                        yield $lineNumber => $row;
                    }
                }
            }
        } finally {
            $reader->close();
        }
    }

    private function readInlineString(XMLReader $reader): string
    {
        if ($reader->isEmptyElement) {
            return '';
        }

        $text = '';
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->name === 't') {
                $text .= $reader->readString();
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->name === 'is') {
                break;
            }
        }

        return $text;
    }

    private function readSharedStrings(string $realPath): array
    {
        $reader = new XMLReader();
        if (!$reader->open('zip://' . $realPath . '#xl/sharedStrings.xml', null, LIBXML_NONET)) {
            return [];
        }

        $values = [];
        $inSi = false;
        $inPhonetic = false;
        $text = '';

        try {
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT) {
                    if ($reader->name === 'si') {
                        if ($reader->isEmptyElement) {
                            $values[] = '';
                            continue;
                        }

                        $inSi = true;
                        $inPhonetic = false;
                        $text = '';
                    } elseif ($inSi && $reader->name === 'rPh') {
                        $inPhonetic = !$reader->isEmptyElement;
                    } elseif ($inSi && !$inPhonetic && $reader->name === 't') {
                        $text .= $reader->readString();
                    }
                } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                    if ($reader->name === 'rPh') {
                        $inPhonetic = false;
                    } elseif ($reader->name === 'si' && $inSi) {
                        $values[] = $text;
                        $inSi = false;
                    }
                }
            }
        } finally {
            $reader->close();
        }

        return $values;
    }

    private function firstWorksheetPath(ZipArchive $zip): string
    {
        if ($zip->locateName('xl/worksheets/sheet1.xml') !== false) {
            return 'xl/worksheets/sheet1.xml';
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (strpos($name, 'xl/worksheets/') === 0 && substr($name, -4) === '.xml') {
                return $name;
            }
        }

        throw new RuntimeException('Worksheet Excel tidak ditemukan.');
    }

    private function mapHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $index => $header) {
            $normalized[$this->normalizeHeader((string) $header)] = $index;
        }

        $map = [];
        foreach (self::HEADER_ALIASES as $field => $aliases) {
            foreach ($aliases as $alias) {
                $key = $this->normalizeHeader($alias);
                if (array_key_exists($key, $normalized)) {
                    $map[$field] = $normalized[$key];
                    break;
                }
            }
        }

        return $map;
    }

    private function normalizeHeader(string $value): string
    {
        $value = Str::lower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/', '_', $value);

        return trim((string) $value, '_');
    }

    private function cell(array $row, array $headerMap, string $key): ?string
    {
        if (!isset($headerMap[$key])) {
            return null;
        }

        $value = trim((string) ($row[$headerMap[$key]] ?? ''));

        return $value === '' ? null : $value;
    }

    private function parseMonth(?string $value): ?int
    {
        if ($value === null || !is_numeric($value)) {
            return null;
        }

        $float = (float) $value;
        $int = (int) $float;

        return ($float == $int && $int >= 1 && $int <= 12) ? $int : null;
    }

    private function decimalCell(array $row, array $headerMap, string $key): ?float
    {
        $value = $this->cell($row, $headerMap, $key);

        if ($value === null) {
            return null;
        }

        $value = str_replace([' ', ','], ['', ''], $value);
        if (!is_numeric($value)) {
            return null;
        }

        $float = (float) $value;

        return is_finite($float) ? $float : null;
    }

    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function columnIndex(string $reference): int
    {
        $len = strspn($reference, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz');
        $letters = $len > 0 ? strtoupper(substr($reference, 0, $len)) : 'A';

        if (isset($this->columnIndexCache[$letters])) {
            return $this->columnIndexCache[$letters];
        }

        $index = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $index = ($index * 26) + (ord($letters[$i]) - 64);
        }

        return $this->columnIndexCache[$letters] = $index - 1;
    }
}
