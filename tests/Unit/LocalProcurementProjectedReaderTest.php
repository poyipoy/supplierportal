<?php

namespace Tests\Unit;

use App\Services\LocalInvoice\ImportSharedStringsCacheFactory;
use App\Services\LocalInvoice\LocalProcurementStreamingReader;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\FileBasedStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InforExportFixtures;
use Tests\TestCase;

/** The projected reader and the OpenSpout reader must return the same rows, warnings and refusals. */
class LocalProcurementProjectedReaderTest extends TestCase
{
    private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private array $files = [];

    protected function tearDown(): void
    {
        array_map(fn (string $file) => is_file($file) && unlink($file), $this->files);
        InforExportFixtures::cleanup();
        parent::tearDown();
    }

    private function workbook(string $sheet, array $strings = [], string $workbookProperties = '', int $sheets = 1, ?int $uniqueCount = null): string
    {
        $this->files[] = $path = storage_path('framework/cache/projected-'.uniqid().'.xlsx');
        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE);
        $overrides = $tabs = $relations = '';
        for ($i = 1; $i <= $sheets; $i++) {
            $overrides .= "<Override PartName=\"/xl/worksheets/sheet{$i}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            $tabs .= "<sheet name=\"S{$i}\" sheetId=\"{$i}\" r:id=\"rId{$i}\"/>";
            $relations .= "<Relationship Id=\"rId{$i}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$i}.xml\"/>";
            $zip->addFromString("xl/worksheets/sheet{$i}.xml", '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="'.self::NS.'">'.($i === 1 ? $sheet : '<sheetData/>').'</worksheet>');
        }
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'.$overrides.'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="'.self::NS.'" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'.$workbookProperties.'<sheets>'.$tabs.'</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relations
            .'<Relationship Id="rIdS" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/><Relationship Id="rIdY" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0"?><styleSheet xmlns="'.self::NS.'"><numFmts count="1"><numFmt numFmtId="164" formatCode="dd/mm/yyyy"/></numFmts><cellXfs count="3"><xf numFmtId="0"/><xf numFmtId="14" applyNumberFormat="1"/><xf numFmtId="164" applyNumberFormat="1"/></cellXfs></styleSheet>');
        $count = $uniqueCount ?? count($strings);
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="'.self::NS."\" count=\"{$count}\" uniqueCount=\"{$count}\">".implode('', array_map(fn (string $s) => "<si>{$s}</si>", $strings)).'</sst>');
        $zip->close();

        return $path;
    }

    private function row(int|string $number, string $gr, string $extra = '', string $date = '<c r="T%s"><v>46000</v></c>', string $attributes = ''): string
    {
        return "<row r=\"{$number}\" {$attributes}><c r=\"I{$number}\" t=\"inlineStr\"><is><t>Desc {$gr}</t></is></c><c r=\"J{$number}\" t=\"inlineStr\"><is><t>{$gr}</t></is></c>"
            ."<c r=\"L{$number}\" t=\"inlineStr\"><is><t>PO-1</t></is></c><c r=\"P{$number}\"><v>1.5</v></c><c r=\"Q{$number}\" t=\"inlineStr\"><is><t>pcs</t></is></c>"
            .sprintf($date, $number).$extra.'</row>';
    }

    public static function worksheets(): array
    {
        return ['dimension' => ['<dimension ref="A1:U9"/>'], 'no dimension' => [''], 'narrow dimension' => ['<dimension ref="A1:K9"/>'], 'single cell dimension' => ['<dimension ref="A1"/>']];
    }

    private function readWith(bool $projected, string $path, string $kind): array
    {
        config(['local_procurement_imports.projected_reader' => $projected]);
        $reader = app(LocalProcurementStreamingReader::class);
        $rows = [];
        $error = null;
        try {
            foreach ($reader->rows($path, $kind) as $row) {
                $rows[] = $row;
            }
        } catch (ValidationException $exception) {
            $error = $exception->errors();
        } catch (\Throwable $exception) {
            $error = $exception::class;
        }

        return ['rows' => $rows, 'warnings' => $reader->warnings, 'error' => $error];
    }

    private function assertSameReading(string $path, string $kind = 'GR'): array
    {
        $expected = $this->readWith(false, $path, $kind);
        $this->assertSame($expected, $this->readWith(true, $path, $kind));

        return $expected;
    }

    #[DataProvider('worksheets')]
    public function test_gaps_spans_types_and_formulas_read_the_same(string $dimension): void
    {
        $path = $this->workbook($dimension.'<sheetData>'
            .'<row r="1"><c r="J1" t="inlineStr"><is><t>Wrong header</t></is></c><c r="Z1" t="inlineStr"><is><t>ignored</t></is></c></row>'
            .$this->row(2, 'GR-1')
            .$this->row(5, 'GR-5', '<c r="XFD5"><v>1</v></c>', '<c r="T%s" s="1"><v>46000</v></c>', 'spans="1:21"')
            .'<row r="6"/>'
            .'<row r="7" spans="1:3"><c r="J7" t="s"><v>0</v></c><c r="L7" t="s"><v>1</v></c><c r="P7"><f>1+1</f><v>2</v></c><c r="Q7" t="b"><v>1</v></c><c r="T7" t="d"><v>2026-10-02</v></c></row>'
            .$this->row(8, 'GR-8', '', '<c r="T%s" s="2"><v>46000.75</v></c>')
            .'<row r="9"><c r="J9" t="e"><v>#REF!</v></c><c r="L9"/><c r="P9"><v>1E-2</v></c><c r="T9" t="str"><f>TODAY()</f><v>2026-10-02</v></c></row>'
            .'<row><c t="inlineStr"><is><t>A</t></is></c><c><v>2</v></c></row>'
            .'</sheetData><mergeCells count="1"><mergeCell ref="A1:B1"/></mergeCells>',
            ['<r><t xml:space="preserve">Rich &amp; </t></r><r><t>text 日本語</t></r>', '<t xml:space="preserve"> PO-1 </t>'], sheets: 3);

        $reading = $this->assertSameReading($path);

        $this->assertNull($reading['error']);
        $this->assertSame([2, 5, 7, 8, 9], array_column($reading['rows'], '_row'));
        $this->assertSame('Rich & text 日本語', $reading['rows'][2]['gr_number']);
        $this->assertContains('qty', $reading['rows'][2]['_formula_columns']);
        $this->assertSame(['J', 'worksheet'], array_column($reading['warnings'], 'column'));
        $this->assertSameReading($path, 'PO');
    }

    public function test_the_1904_calendar_reads_the_same(): void
    {
        $path = $this->workbook('<sheetData>'.$this->row(1, 'head').$this->row(2, 'GR-1').$this->row(3, 'GR-2', '', '<c r="T%s" s="1"><v>46000</v></c>').'</sheetData>', workbookProperties: '<workbookPr date1904="1"/>');

        $this->assertSame(['2029-12-10', '2029-12-10'], array_column($this->assertSameReading($path)['rows'], 'gr_date'));
    }

    public function test_infor_exports_read_the_same(): void
    {
        $this->assertCount(InforExportFixtures::GR_ROWS, $this->assertSameReading(InforExportFixtures::goodsReceipts())['rows']);
        $this->assertCount(InforExportFixtures::PO_ROWS, $this->assertSameReading(InforExportFixtures::purchaseOrders(), 'PO')['rows']);
    }

    public function test_empty_sheets_row_limits_missing_strings_and_broken_xml_are_refused_the_same(): void
    {
        $this->assertNotNull($this->assertSameReading($this->workbook('<sheetData/>'))['error']);
        $this->assertNotNull($this->assertSameReading($this->workbook('<sheetData>'.$this->row(1, 'head').'</sheetData>'))['error']);
        $this->assertNotNull($this->assertSameReading($this->workbook('<sheetData>'.$this->row(1, 'head').'<row r="2"><c r="J2" t="s"><v>9</v></c></row></sheetData>', ['<t>only</t>']))['error']);
        $this->assertNotNull($this->assertSameReading($this->workbook('<sheetData>'.$this->row(1, 'head').'<row r="2"><c r="J2"></row></sheetData>'))['error']);
        $this->assertNotNull($this->assertSameReading($this->workbook('<sheetData>'.$this->row(1, 'head').$this->row(2, 'GR').'</sheetData>', workbookProperties: '<!DOCTYPE x>'))['error']);
        config(['local_procurement_imports.max_rows' => 3]);
        $this->assertCount(1, $this->assertSameReading($this->workbook('<sheetData>'.$this->row(1, 'head').$this->row(2, 'GR-1').$this->row(6, 'GR-6').'</sheetData>'))['rows']);
    }

    public function test_declared_string_counts_cannot_select_unbounded_memory(): void
    {
        $sheet = '<sheetData>'.$this->row(1, 'head').'</sheetData>';
        $strings = array_fill(0, 50, '<t>GR</t>');
        $choose = fn (string $path, ?int $count) => (new ImportSharedStringsCacheFactory($path))->createBestCachingStrategy($count, storage_path('framework/cache'));
        $path = $this->workbook($sheet, $strings);

        $this->assertNotInstanceOf(FileBasedStrategy::class, $choose($path, 50));
        $this->assertInstanceOf(FileBasedStrategy::class, $choose($path, null));
        $this->assertInstanceOf(FileBasedStrategy::class, $choose($path, -1));
        // More entries than the part could hold, and more than the ceiling.
        $this->assertInstanceOf(FileBasedStrategy::class, $choose($path, 5_000));
        $this->assertInstanceOf(FileBasedStrategy::class, $choose($path, ImportSharedStringsCacheFactory::MAX_STRINGS + 1));
    }

    public function test_a_file_with_more_strings_than_declared_overflows_to_the_file_cache(): void
    {
        $strategy = (new ImportSharedStringsCacheFactory($this->workbook('<sheetData/>', ['<t>one</t>'])))->createBestCachingStrategy(1, storage_path('framework/cache'));
        $limit = ImportSharedStringsCacheFactory::MAX_STRINGS;
        foreach ([0 => 'first', $limit - 1 => 'last in memory', $limit => 'first on disk', $limit + 1 => 'second on disk'] as $index => $value) {
            $strategy->addStringForIndex($value, $index);
        }
        $strategy->closeCache();
        try {
            $this->assertSame('first', $strategy->getStringAtIndex(0));
            $this->assertSame('last in memory', $strategy->getStringAtIndex($limit - 1));
            $this->assertSame('first on disk', $strategy->getStringAtIndex($limit));
            $this->assertSame('second on disk', $strategy->getStringAtIndex($limit + 1));
        } finally {
            $strategy->clearCache();
        }
    }

    public function test_an_understated_count_still_reads_every_string(): void
    {
        $path = $this->workbook('<sheetData>'.$this->row(1, 'head').'<row r="2"><c r="J2" t="s"><v>2</v></c></row></sheetData>', ['<t>a</t>', '<t>b</t>', '<t>GR-LAST</t>'], uniqueCount: 1);

        $this->assertSame('GR-LAST', $this->assertSameReading($path)['rows'][0]['gr_number']);
    }
}
