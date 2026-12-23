<?php

namespace App\Services\LocalInvoice;

use DOMElement;
use Generator;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Common\Helper\Escaper\XLSX as Escaper;
use OpenSpout\Reader\Exception\NoSheetsFoundException;
use OpenSpout\Reader\Wrapper\XMLReader;
use OpenSpout\Reader\XLSX\Helper\CellHelper;
use OpenSpout\Reader\XLSX\Helper\CellValueFormatter;
use OpenSpout\Reader\XLSX\Manager\SharedStringsManager;
use OpenSpout\Reader\XLSX\Manager\StyleManager;
use OpenSpout\Reader\XLSX\Manager\WorkbookRelationshipsManager;
use OpenSpout\Reader\XLSX\Options;

/**
 * Reads the first worksheet of an Infor export, building only the columns the
 * import maps. The other cells are skipped without a DOM node or a Cell object.
 *
 * Values come from OpenSpout's own formatter, and rows are numbered the way its
 * RowIterator does with SHOULD_PRESERVE_EMPTY_ROWS, so both readers return the
 * same data. LocalProcurementProjectedReaderTest compares them.
 */
final class LocalProcurementProjectedXlsxReader
{
    public int $extraSheets = 0;

    /** @param list<int> $columns zero-based column indexes */
    public function __construct(private readonly string $path, private readonly array $columns, private readonly string $temporary) {}

    /** @return Generator<array{int, array<int, mixed>, list<int>, int}> row number, cells, formula columns, calendar */
    public function rows(): Generator
    {
        $relationships = new WorkbookRelationshipsManager($this->path);
        $options = new Options;
        $options->setTempFolder($this->temporary);
        $strings = new SharedStringsManager($this->path, $options, $relationships, new ImportSharedStringsCacheFactory($this->path));
        $reader = new XMLReader;
        try {
            if ($strings->hasSharedStrings()) {
                $strings->extractSharedStrings();
            }
            [$sheetId, $uses1904Dates] = $this->workbook();
            $part = $this->worksheetPart($sheetId);
            $formatter = new CellValueFormatter(
                $strings,
                new StyleManager($this->path, $relationships->hasStylesXMLFile() ? $relationships->getStylesXMLFilePath() : null),
                false,
                $uses1904Dates,
                new Escaper,
            );
            if (! $reader->openFileInZip($this->path, $part)) {
                throw new IOException("Could not open \"{$part}\".");
            }
            yield from $this->worksheetRows($reader, $formatter, $uses1904Dates ? 1904 : 1900);
        } finally {
            $reader->close();
            $strings->cleanup();
        }
    }

    private function worksheetRows(XMLReader $reader, CellValueFormatter $formatter, int $calendar): Generator
    {
        $sheetColumns = 0;
        $lastRow = 0;
        $number = 0;
        $cells = $formulas = [];
        while (true) {
            $number++;
            if ($lastRow === 0 || $lastRow < $number) {
                $cells = $formulas = [];
                $lastColumn = $highestColumn = -1;
                $rowComplete = false;
                $more = $reader->read();
                while ($more && ! $rowComplete) {
                    $type = $reader->nodeType;
                    $name = $type === XMLReader::ELEMENT || $type === XMLReader::END_ELEMENT ? $reader->localName : '';
                    if ($type === XMLReader::ELEMENT && $name === 'c') {
                        $reference = $reader->getAttribute('r');
                        $column = $reference !== null ? CellHelper::getColumnIndexFromCellIndex($reference) : $lastColumn + 1;
                        $lastColumn = $column;
                        $highestColumn = max($highestColumn, $column);
                        if (in_array($column, $this->columns, true)) {
                            $node = $reader->expand();
                            assert($node instanceof DOMElement);
                            $cell = $formatter->extractAndFormatNodeValue($node);
                            $cells[$column] = $cell->getValue();
                            $formulas = array_values(array_diff($formulas, [$column]));
                            if ($cell instanceof FormulaCell) {
                                $formulas[] = $column;
                            }
                        }
                        $more = $reader->next();

                        continue;
                    }
                    if ($type === XMLReader::ELEMENT && $name === 'row') {
                        $row = $reader->getAttribute('r');
                        $lastRow = $row !== null ? (int) $row : $lastRow + 1;
                        $spans = $reader->getAttribute('spans');
                        $width = $spans !== null && $spans !== '' ? (int) (explode(':', $spans)[1] ?? 0) : $sheetColumns;
                        $cells = $this->blankCells($width);
                        $formulas = [];
                        $lastColumn = $highestColumn = -1;
                    } elseif ($type === XMLReader::ELEMENT && $name === 'dimension') {
                        if (preg_match('/[A-Z]+\d+:([A-Z]+\d+)/', (string) $reader->getAttribute('ref'), $matches) === 1) {
                            $sheetColumns = CellHelper::getColumnIndexFromCellIndex($matches[1]) + 1;
                        }
                    } elseif ($type === XMLReader::END_ELEMENT && $name === 'row') {
                        if ($sheetColumns === 0) {
                            $cells += $this->blankCells($highestColumn + 1);
                        }
                        $rowComplete = true;

                        continue;
                    } elseif ($type === XMLReader::END_ELEMENT && $name === 'worksheet') {
                        return;
                    }
                    $more = $reader->read();
                }
                if (! $rowComplete) {
                    return;
                }
            }
            // A gap in the row numbers is an empty row and counts towards the limit.
            $current = $lastRow === $number;
            yield [$number, $current ? $cells : [], $current ? $formulas : [], $calendar];
        }
    }

    /** Cells missing inside the sheet's width read as '' and cells outside it as null. */
    private function blankCells(int $width): array
    {
        return array_fill_keys(array_filter($this->columns, fn (int $column) => $column < $width), '');
    }

    /** @return array{string, bool} relationship ID of the first sheet, 1904 date system */
    /**
     * Last row number in the worksheet's <dimension> element, read without the rows. Only an
     * estimate for progress: Excel counts formatted empty rows, other writers omit the element.
     */
    public function dimensionRows(): ?int
    {
        try {
            [$sheetId] = $this->workbook();
            $reader = new XMLReader;
            if (! $reader->openFileInZip($this->path, $this->worksheetPart($sheetId))) {
                return null;
            }
            try {
                while ($reader->read()) {
                    if ($reader->isPositionedOnStartingNode('dimension')) {
                        return preg_match('/(\d+)$/', (string) $reader->getAttribute('ref'), $match) ? (int) $match[1] : null;
                    }
                    if ($reader->isPositionedOnStartingNode('sheetData')) {
                        return null;
                    }
                }
            } finally {
                $reader->close();
            }
        } catch (\Throwable) {
            // The estimate is advisory; reading the rows reports a broken file.
        }

        return null;
    }

    private function workbook(): array
    {
        $reader = new XMLReader;
        $sheetId = null;
        $sheets = 0;
        $uses1904Dates = false;
        if ($reader->openFileInZip($this->path, 'xl/workbook.xml')) {
            while ($reader->read() && ! $reader->isPositionedOnEndingNode('sheets')) {
                if ($reader->isPositionedOnStartingNode('workbookPr')) {
                    $uses1904Dates = filter_var($reader->getAttribute('date1904'), FILTER_VALIDATE_BOOLEAN);
                } elseif ($reader->isPositionedOnStartingNode('sheet')) {
                    $sheetId ??= (string) $reader->getAttribute('r:id');
                    $sheets++;
                }
            }
            $reader->close();
        }
        if ($sheetId === null) {
            throw new NoSheetsFoundException('The file must contain at least one sheet.');
        }
        $this->extraSheets = $sheets - 1;

        return [$sheetId, $uses1904Dates];
    }

    private function worksheetPart(string $sheetId): string
    {
        $reader = new XMLReader;
        $target = '';
        if ($reader->openFileInZip($this->path, 'xl/_rels/workbook.xml.rels')) {
            while ($reader->read()) {
                if ($reader->isPositionedOnStartingNode('Relationship') && $reader->getAttribute('Id') === $sheetId) {
                    $target = (string) $reader->getAttribute('Target');
                    break;
                }
            }
            $reader->close();
        }

        return ltrim(str_starts_with($target, '/xl/') ? $target : '/xl/'.$target, '/');
    }
}
