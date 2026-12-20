<?php

namespace App\Domain\Membership\Services;

use App\Domain\Membership\Models\MembershipCategory;
use App\Domain\Shared\Enums\MemberStatus;
use DateTimeInterface;
use InvalidArgumentException;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use ZipArchive;

class MemberImportSpreadsheetService
{
    public const MAX_VALIDATION_ROW = 2001;

    /**
     * Mandatory columns included in the downloadable member import template (Option B).
     *
     * @return array<int, string>
     */
    public static function mandatoryImportHeaders(): array
    {
        return [
            'membership_number',
            'first_name',
            'phone',
            'category_code',
            'status',
            'joined_at',
        ];
    }

    /**
     * Generate an Excel (.xlsx) member import template containing only mandatory columns
     * and native Excel Data Validation dropdown lists for multi-option fields.
     */
    public function generateTemplateXlsx(): string
    {
        if (! class_exists(ZipArchive::class)) {
            throw new InvalidArgumentException('PHP ZipArchive extension is required to generate .xlsx templates.');
        }

        $categories = MembershipCategory::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get(['code', 'name']);

        if ($categories->isEmpty()) {
            $categories = collect([
                (object) ['code' => 'ORD', 'name' => 'Ordinary Member'],
                (object) ['code' => 'LIFE', 'name' => 'Life Member'],
                (object) ['code' => 'CORP', 'name' => 'Corporate Member'],
            ]);
        }

        $statuses = array_map(
            fn (MemberStatus $status): string => $status->value,
            MemberStatus::cases()
        );

        $catCodes = $categories->pluck('code')->map(fn ($c) => strtoupper(trim((string) $c)))->values()->all();
        $sampleRows = [
            ['MC-EX-101', 'Suresh', '+919847011223', $catCodes[0] ?? 'ORD', 'active', '2021-06-15'],
            ['MC-EX-102', 'Lakshmi', '+919895022334', $catCodes[1] ?? ($catCodes[0] ?? 'ORD'), 'active', '2018-04-01'],
            ['MC-EX-103', 'Rajesh', '+919447033445', $catCodes[2] ?? ($catCodes[0] ?? 'ORD'), 'active', '2023-01-10'],
        ];

        $tmpFile = tempnam(sys_get_temp_dir(), 'mc_tpl_') . '.xlsx';

        try {
            $zip = new ZipArchive();
            if ($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new InvalidArgumentException('Failed to initialize temporary .xlsx archive.');
            }

            $zip->addFromString('[Content_Types].xml', $this->buildContentTypesXml());
            $zip->addFromString('_rels/.rels', $this->buildRootRelsXml());
            $zip->addFromString('xl/workbook.xml', $this->buildWorkbookXml());
            $zip->addFromString('xl/_rels/workbook.xml.rels', $this->buildWorkbookRelsXml());
            $zip->addFromString('xl/styles.xml', $this->buildStylesXml());
            $zip->addFromString('xl/worksheets/sheet1.xml', $this->buildMembersSheetXml(
                $sampleRows,
                count($categories),
                count($statuses)
            ));
            $zip->addFromString('xl/worksheets/sheet2.xml', $this->buildOptionsSheetXml($categories->all(), $statuses));
            $zip->close();

            $binary = file_get_contents($tmpFile);
            if ($binary === false) {
                throw new InvalidArgumentException('Failed to read generated .xlsx template.');
            }

            return $binary;
        } finally {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    /**
     * Parse an uploaded .xlsx spreadsheet into the canonical header + row list structure.
     *
     * @param  callable(string): string  $headerNormalizer
     * @return array{headers: array<int, string>, rows: array<int, array{row: int, data: array<string, string>}>}
     */
    public function parseXlsxDocument(string $binaryContent, callable $headerNormalizer): array
    {
        if (trim($binaryContent) === '') {
            return ['headers' => [], 'rows' => []];
        }

        $tmpFile = tempnam(sys_get_temp_dir(), 'mc_imp_') . '.xlsx';
        file_put_contents($tmpFile, $binaryContent);

        $reader = new XlsxReader();

        try {
            $reader->open($tmpFile);

            $headers = [];
            $rows = [];
            $firstSheetProcessed = false;

            foreach ($reader->getSheetIterator() as $sheet) {
                if ($firstSheetProcessed) {
                    break;
                }
                $firstSheetProcessed = true;

                foreach ($sheet->getRowIterator() as $rowIndex => $row) {
                    $cells = array_map(
                        fn ($val): string => $this->stringifyCellValue($val),
                        $row->toArray()
                    );

                    $hasAnyValue = false;
                    foreach ($cells as $cell) {
                        if ($cell !== '') {
                            $hasAnyValue = true;
                            break;
                        }
                    }
                    if (! $hasAnyValue) {
                        continue;
                    }

                    if ($headers === []) {
                        $headers = array_map(fn ($col) => $headerNormalizer((string) $col), $cells);
                        if (empty(array_filter($headers, fn ($h) => $h !== ''))) {
                            return ['headers' => [], 'rows' => []];
                        }

                        continue;
                    }

                    if (count($cells) < count($headers)) {
                        $cells = array_pad($cells, count($headers), '');
                    } elseif (count($cells) > count($headers)) {
                        $cells = array_slice($cells, 0, count($headers));
                    }

                    $assoc = [];
                    foreach ($headers as $i => $header) {
                        if ($header !== '') {
                            $assoc[$header] = $cells[$i] ?? '';
                        }
                    }

                    $rows[] = [
                        'row' => $rowIndex,
                        'data' => $assoc,
                    ];
                }
            }

            return ['headers' => $headers, 'rows' => $rows];
        } catch (\Throwable $e) {
            throw new InvalidArgumentException('Unable to read the uploaded Excel (.xlsx) file. Please verify it is a valid .xlsx workbook.');
        } finally {
            try {
                $reader->close();
            } catch (\Throwable) {
                // Ignore reader close errors on malformed upload cleanup
            }
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    private function stringifyCellValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_float($value) && floor($value) === $value) {
            return number_format($value, 0, '.', '');
        }

        return trim((string) $value);
    }

    private function buildContentTypesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '</Types>';
    }

    private function buildRootRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function buildWorkbookXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>'
            . '<sheet name="Members" sheetId="1" r:id="rId1"/>'
            . '<sheet name="Options" sheetId="2" r:id="rId2"/>'
            . '</sheets>'
            . '</workbook>';
    }

    private function buildWorkbookRelsXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    private function buildStylesXml(): string
    {
        // Styles:
        // 0 = Default text
        // 1 = Navy header (bold white text)
        // 2 = Text format (@) for phone / IDs / ISO dates so Excel preserves leading '+' & YYYY-MM-DD
        // 3 = Options sheet secondary header
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="3">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><color rgb="FF0F172A"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="4">'
            . '<fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FF0F172A"/></patternFill></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFE2E8F0"/></patternFill></fill>'
            . '</fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="4">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="49" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyNumberFormat="1"/>'
            . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '<xf numFmtId="49" fontId="2" fillId="3" borderId="0" xfId="0" applyFont="1" applyFill="1" applyNumberFormat="1"/>'
            . '</cellXfs>'
            . '</styleSheet>';
    }

    /**
     * @param  array<int, array<int, string>>  $sampleRows
     */
    private function buildMembersSheetXml(array $sampleRows, int $categoryCount, int $statusCount): string
    {
        $headers = self::mandatoryImportHeaders();
        $rowsXml = $this->buildRowXml(1, $headers, 1);

        $rowNum = 2;
        foreach ($sampleRows as $sampleRow) {
            $rowsXml .= $this->buildRowXml($rowNum, $sampleRow, 2);
            $rowNum++;
        }

        $catLastRow = max(2, 1 + $categoryCount);
        $statusLastRow = max(2, 1 + $statusCount);
        $maxRow = self::MAX_VALIDATION_ROW;

        // Note: In ECMA-376 SpreadsheetML, omitting showDropDown (or setting "0") displays the in-cell dropdown arrow.
        $validationsXml = '<dataValidations count="2">'
            . sprintf(
                '<dataValidation type="list" allowBlank="0" showInputMessage="1" showErrorMessage="1" '
                . 'promptTitle="Membership Category" prompt="Select an active category code from the dropdown." '
                . 'errorTitle="Invalid Category Code" error="Choose a valid category code from the dropdown list (see Options sheet)." '
                . 'sqref="D2:D%d"><formula1>=Options!$A$2:$A$%d</formula1></dataValidation>',
                $maxRow,
                $catLastRow
            )
            . sprintf(
                '<dataValidation type="list" allowBlank="1" showInputMessage="1" showErrorMessage="1" '
                . 'promptTitle="Member Standing" prompt="Select member standing (defaults to active if blank)." '
                . 'errorTitle="Invalid Status" error="Choose active, suspended, expired, resigned, or terminated." '
                . 'sqref="E2:E%d"><formula1>=Options!$C$2:$C$%d</formula1></dataValidation>',
                $maxRow,
                $statusLastRow
            )
            . '</dataValidations>';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView tabSelected="1" workbookViewId="0">'
            . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
            . '</sheetView></sheetViews>'
            . '<cols>'
            . '<col min="1" max="1" width="22" style="2" customWidth="1"/>'
            . '<col min="2" max="2" width="24" style="2" customWidth="1"/>'
            . '<col min="3" max="3" width="18" style="2" customWidth="1"/>'
            . '<col min="4" max="4" width="18" style="2" customWidth="1"/>'
            . '<col min="5" max="5" width="18" style="2" customWidth="1"/>'
            . '<col min="6" max="6" width="16" style="2" customWidth="1"/>'
            . '</cols>'
            . '<sheetData>' . $rowsXml . '</sheetData>'
            . $validationsXml
            . '</worksheet>';
    }

    /**
     * @param  array<int, object>  $categories
     * @param  array<int, string>  $statuses
     */
    private function buildOptionsSheetXml(array $categories, array $statuses): string
    {
        $rowsXml = $this->buildRowXml(1, ['category_code', 'category_name', 'status'], 3);
        $totalRows = max(count($categories), count($statuses));

        for ($i = 0; $i < $totalRows; $i++) {
            $cat = $categories[$i] ?? null;
            $status = $statuses[$i] ?? '';
            $rowsXml .= $this->buildRowXml(
                $i + 2,
                [
                    $cat ? strtoupper(trim((string) $cat->code)) : '',
                    $cat ? trim((string) $cat->name) : '',
                    $status,
                ],
                2
            );
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<cols>'
            . '<col min="1" max="1" width="20" customWidth="1"/>'
            . '<col min="2" max="2" width="30" customWidth="1"/>'
            . '<col min="3" max="3" width="18" customWidth="1"/>'
            . '</cols>'
            . '<sheetData>' . $rowsXml . '</sheetData>'
            . '</worksheet>';
    }

    /**
     * @param  array<int, string>  $values
     */
    private function buildRowXml(int $rowNumber, array $values, int $styleId): string
    {
        $cellsXml = '';
        foreach ($values as $colIndex => $val) {
            $colLetter = $this->columnLetter($colIndex + 1);
            $escaped = htmlspecialchars((string) $val, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $cellsXml .= sprintf(
                '<c r="%s%d" s="%d" t="inlineStr"><is><t>%s</t></is></c>',
                $colLetter,
                $rowNumber,
                $styleId,
                $escaped
            );
        }

        return sprintf('<row r="%d">%s</row>', $rowNumber, $cellsXml);
    }

    private function columnLetter(int $index): string
    {
        $letter = '';
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $index = intdiv($index - $mod - 1, 26);
        }

        return $letter;
    }
}
