<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

class WorkbookImportService
{
    public function preview(string $path, string $kind, ?string $vendorCode, ?string $componentCode): array
    {
        ini_set('memory_limit', (string) config('imports.memory_limit', '512M'));
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly($kind === 'mps'
            ? ['SUMMARY', 'OS', 'ST', 'FB', 'OS Add', 'ST Add', 'FB Add']
            : ['PRINT', 'DOC BEFORE CONTRACT', 'Total Psheet', 'GRAMASI STD', 'PSHEET']);
        $book = $reader->load($path);

        return $kind === 'mps'
            ? $this->mps($book)
            : $this->compound($book, $vendorCode, $componentCode);
    }

    private function mps($book): array
    {
        $vendorByContract = [];
        if ($book->sheetNameExists('SUMMARY')) {
            $summary = $book->getSheetByName('SUMMARY');
            for ($r = 3; $r <= $summary->getHighestDataRow(); $r++) {
                $vendor = strtoupper(trim((string) $summary->getCell("A{$r}")->getValue()));
                $contract = trim((string) $summary->getCell("F{$r}")->getValue());
                if ($vendor && $contract && in_array($vendor, ['WASA', 'ZHENTAI', 'KUMKANG'], true)) {
                    $vendorByContract[$contract] = $vendor;
                }
            }
        }

        $componentBySheet = ['OS' => 'OS', 'ST' => 'ST', 'FB' => 'FB', 'OS Add' => 'OS', 'ST Add' => 'ST', 'FB Add' => 'FB'];
        $vendorByComponent = ['OS' => 'ZHENTAI', 'FB' => 'WASA'];
        $records = [];
        $errors = [];
        $totalRows = 0;
        foreach ($componentBySheet as $sheetName => $component) {
            if (! $book->sheetNameExists($sheetName)) {
                continue;
            }
            $sheet = $book->getSheetByName($sheetName);
            for ($r = 5; $r <= $sheet->getHighestDataRow(); $r++) {
                $psheet = trim((string) $this->value($sheet->getCell("B{$r}"))['value']);
                $metadata = [];
                foreach (['A' => 'mps_fix', 'B' => 'psheet', 'C' => 'barcode', 'D' => 'tooling', 'E' => 'style_code', 'F' => 'model', 'G' => 'style_name', 'H' => 'product_color', 'I' => 'component_color', 'J' => 'rp_week', 'K' => 'psd', 'L' => 'process', 'AF' => 'contract_ref', 'AG' => 'compound_formula'] as $col => $key) {
                    $cell = $sheet->getCell($col.$r);
                    $v = $this->value($cell);
                    $metadata[$key] = in_array($key, ['rp_week', 'psd'], true) && is_numeric($v['value'])
                        ? ExcelDate::excelToDateTimeObject((float) $v['value'])->format('Y-m-d') : $v['value'];
                    if ($v['error']) {
                        $metadata['_formula_errors'][] = $col.$r;
                    }
                }
                if (! $psheet) {
                    if ($metadata['mps_fix'] || $metadata['tooling'] || $metadata['model']) {
                        $errors[] = ['sheet' => $sheetName, 'row' => $r, 'message' => 'Data order tanpa PSHEET tidak dapat diterapkan.'];
                    }

                    continue;
                }
                $totalRows++;
                $vendor = $vendorByContract[(string) ($metadata['contract_ref'] ?? '')] ?? $vendorByComponent[$component] ?? null;
                $unresolved = ! $vendor;
                if (! $vendor && $component === 'ST') {
                    $metadata['_review'][] = 'Vendor ST tidak dapat ditentukan dari mapping kontrak SUMMARY.';
                }
                $sizes = [];
                for ($i = 0; $i < 18; $i++) {
                    $originalCol = Coordinate::stringFromColumnIndex(14 + $i); // N:AE
                    $balanceCol = Coordinate::stringFromColumnIndex(34 + $i); // AH:AY
                    $labels = [];
                    foreach ([3, 2, 4] as $headerRow) {
                        $label = trim((string) $sheet->getCell($originalCol.$headerRow)->getValue());
                        if ($label !== '' && ! in_array($label, $labels, true)) {
                            $labels[] = $label;
                        }
                    }
                    $sizeCode = $labels ? implode(' / ', $labels) : ('COL-'.$originalCol);
                    $orig = $this->value($sheet->getCell($originalCol.$r));
                    $bal = $this->value($sheet->getCell($balanceCol.$r));
                    if ($orig['value'] !== null || $bal['value'] !== null || $orig['formula'] || $bal['formula']) {
                        $state = $bal['error'] ? 'formula_unavailable' : ($bal['value'] === null || $bal['value'] === '' ? 'blank' : 'numeric');
                        $sizes[] = ['size_code' => $sizeCode, 'header_aliases' => $labels, 'original_qty' => $this->quantity($orig['value']), 'balance_qty' => $this->quantity($bal['value']), 'balance_state' => $state, 'source_original_cell' => $originalCol.$r, 'source_balance_cell' => $balanceCol.$r];
                        if ($orig['error'] || $bal['error']) {
                            $metadata['_formula_errors'][] = $originalCol.$r.'/'.$balanceCol.$r;
                        }
                    }
                }
                $records[] = ['component_code' => $component, 'vendor_code' => $vendor, 'vendor_unresolved' => $unresolved, 'source_sheet' => $sheetName, 'source_row' => $r, 'metadata' => $metadata, 'sizes' => $sizes];
            }
        }
        $identityCounts = [];
        foreach ($records as $record) {
            $m = $record['metadata'];
            $key = $record['component_code'].'|'.$record['source_sheet'].'|'.$m['psheet'];
            $identityCounts[$key] = ($identityCounts[$key] ?? 0) + 1;
        }
        foreach ($records as &$record) {
            $key = $record['component_code'].'|'.$record['source_sheet'].'|'.$record['metadata']['psheet'];
            if (str_contains($record['metadata']['psheet'], ',') || ($identityCounts[$key] ?? 0) > 1) {
                $record['metadata']['_review'][] = 'PSHEET gabungan atau duplikat; perlu pemetaan identitas sebelum apply.';
            }
        }
        unset($record);
        $reviewCount = count(array_filter($records, fn ($x) => $x['vendor_unresolved'] || ! empty($x['metadata']['_formula_errors']) || ! empty($x['metadata']['_review'])));

        return ['records' => $records, 'errors' => $errors, 'summary' => [
            'rows' => $totalRows,
            'sheets' => array_keys($componentBySheet),
            'formula_or_vendor_review' => $reviewCount,
            'review_reasons' => [
                'vendor_unresolved' => count(array_filter($records, fn ($x) => $x['vendor_unresolved'])),
                'duplicate_or_combined_psheet' => count(array_filter($records, fn ($x) => str_contains(implode(' ', $x['metadata']['_review'] ?? []), 'PSHEET gabungan'))),
                'formula_unavailable' => count(array_filter($records, fn ($x) => ! empty($x['metadata']['_formula_errors']))),
            ],
        ]];
    }

    private function compound($book, ?string $vendorCode, ?string $componentCode): array
    {
        if (! $book->sheetNameExists('PRINT')) {
            throw new \InvalidArgumentException('Sheet PRINT tidak ditemukan pada workbook ini.');
        }
        $sheet = $book->getSheetByName('PRINT');
        $doc = $book->sheetNameExists('DOC BEFORE CONTRACT') ? $book->getSheetByName('DOC BEFORE CONTRACT') : null;
        $total = $book->sheetNameExists('Total Psheet') ? $book->getSheetByName('Total Psheet') : null;
        $gramasi = $book->sheetNameExists('GRAMASI STD') ? $book->getSheetByName('GRAMASI STD') : null;
        $psheet = $book->sheetNameExists('PSHEET') ? $book->getSheetByName('PSHEET') : null;
        $records = [];
        $errors = [];
        for ($r = 3; $r <= $sheet->getHighestDataRow(); $r++) {
            $cells = [];
            $hasData = false;
            foreach (['B' => 'tooling', 'C' => 'formula', 'D' => 'model', 'E' => 'color', 'F' => 'pairs', 'G' => 'required_kg'] as $col => $key) {
                $v = $this->value($sheet->getCell($col.$r));
                $cells[$key] = $v['value'];
                $cells['_formulas'][$key] = $v['formula'];
                $hasData = $hasData || $v['value'] !== null || $v['formula'] !== null;
                if ($v['error']) {
                    $cells['_errors'][] = $col.$r;
                }
            }
            if (! $hasData) {
                continue;
            }
            // PRINT sheets can include aggregate rows (for example 总合计) whose
            // total KG/pairs are populated. They are not individual compound items.
            $toolingLabel = trim((string) ($cells['tooling'] ?? ''));
            if (preg_match('/\p{Han}/u', $toolingLabel)
                || preg_match('/\b(?:TOTAL|SUBTOTAL|GRAND\s*TOTAL)\b/i', $toolingLabel)) {
                continue;
            }
            $cells['source_row'] = $r;
            $cells['vendor_code'] = $vendorCode;
            $cells['component_code'] = $componentCode;
            if (! is_numeric($cells['pairs']) || ! is_numeric($cells['required_kg'])) {
                $cells['_review'][] = 'Pairs atau KG hilang/tidak numerik (mungkin formula tanpa cached result).';
            }
            if (! $cells['vendor_code'] || ! $cells['component_code']) {
                $cells['_review'][] = 'Pilih vendor dan component sebelum apply.';
            }
            $totalRows = [];
            $docTrace = $doc ? $this->captureRow($doc, $r, 2, 17) : [];
            foreach ($docTrace as $entry) {
                if (! empty($entry['formula']) && preg_match_all("/Total Psheet'!\\$?[A-Z]+\\$?(\\d+)/i", $entry['formula'], $matches)) {
                    foreach ($matches[1] as $match) {
                        $totalRows[] = (int) $match;
                    }
                }
            }
            $totalRows = array_values(array_unique($totalRows));
            $totalTrace = [];
            foreach ($totalRows as $sourceRow) {
                $totalTrace[] = ['sheet' => 'Total Psheet', 'row' => $sourceRow, 'cells' => $this->captureRow($total, $sourceRow, 1, 27)];
            }
            $gramasiTrace = [];
            if ($gramasi) {
                for ($g = 3; $g <= $gramasi->getHighestDataRow(); $g++) {
                    $gModel = strtoupper(trim((string) $gramasi->getCell("A{$g}")->getValue()));
                    $gTool = strtoupper(trim((string) $gramasi->getCell("B{$g}")->getValue()));
                    if (($gModel && $gModel === strtoupper((string) $cells['model'])) || ($gTool && $gTool === strtoupper((string) $cells['tooling']))) {
                        for ($offset = 0; $offset < 2 && $g + $offset <= $gramasi->getHighestDataRow(); $offset++) {
                            $gramasiTrace[] = ['sheet' => 'GRAMASI STD', 'row' => $g + $offset, 'cells' => $this->captureRow($gramasi, $g + $offset, 1, 23)];
                        }if (count($gramasiTrace) >= 15) {
                            break;
                        }
                    }
                }
            }
            $psheetTrace = [];
            if ($psheet) {
                for ($p = 5; $p <= $psheet->getHighestDataRow(); $p++) {
                    $pTool = strtoupper(trim((string) $psheet->getCell("E{$p}")->getValue()));
                    $pModel = strtoupper(trim((string) $psheet->getCell("G{$p}")->getValue()));
                    $pFormula = strtoupper(trim((string) $psheet->getCell("AH{$p}")->getValue()));
                    $pColor = strtoupper(trim((string) $psheet->getCell("J{$p}")->getValue()));
                    if ($pTool === strtoupper((string) $cells['tooling']) && $pModel === strtoupper((string) $cells['model']) && $pFormula === strtoupper((string) $cells['formula']) && $pColor === strtoupper((string) $cells['color'])) {
                        $psheetTrace[] = ['sheet' => 'PSHEET', 'row' => $p, 'cells' => $this->captureRow($psheet, $p, 1, 36)];
                    }
                }
            }
            $cells['calculation_trace'] = ['print' => ['sheet' => 'PRINT', 'row' => $r, 'cells' => $this->captureRow($sheet, $r, 1, 7)], 'doc_before_contract' => ['sheet' => 'DOC BEFORE CONTRACT', 'row' => $r, 'cells' => $docTrace], 'total_psheet' => $totalTrace, 'gramasi_std_candidates' => $gramasiTrace, 'source_psheet_rows' => $psheetTrace];
            $records[] = $cells;
        }

        return ['records' => $records, 'errors' => $errors, 'summary' => ['rows' => count($records), 'formula_or_mapping_review' => count(array_filter($records, fn ($x) => ! empty($x['_review']) || ! empty($x['_errors'])))]];
    }

    private function value($cell): array
    {
        $formula = $cell->isFormula() ? (string) $cell->getValue() : null;
        if (! $formula) {
            return ['value' => $cell->getValue(), 'formula' => null, 'error' => false];
        }
        try {
            $cached = $cell->getOldCalculatedValue();
        } catch (Throwable) {
            $cached = null;
        }

        return ['value' => $cached, 'formula' => $formula, 'error' => $cached === null || (is_string($cached) && str_starts_with($cached, '#'))];
    }

    private function captureRow($sheet, int $row, int $start, int $end): array
    {
        if (! $sheet) {
            return [];
        }$out = [];
        for ($col = $start; $col <= $end; $col++) {
            $coordinate = Coordinate::stringFromColumnIndex($col).$row;
            $v = $this->value($sheet->getCell($coordinate));
            if ($v['value'] !== null && $v['value'] !== '' || $v['formula']) {
                $out[$coordinate] = ['value' => $v['value'], 'formula' => $v['formula'], 'error' => $v['error']];
            }
        }

        return $out;
    }

    private function quantity(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value)) {
            return null;
        }

        return (int) round((float) $value);
    }
}
