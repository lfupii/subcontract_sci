<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

class DailyBalanceWorkbookService
{
    private const ORDER_TEMPLATE = 'balance_order_template.xlsx';

    public function installInitialBalanceOrder(string $sourcePath): string
    {
        $currentPath = storage_path('app/state/balance_order_current.xlsx');
        $templatePath = storage_path('app/templates/'.self::ORDER_TEMPLATE);
        if (is_file($currentPath) || is_file($templatePath)) {
            throw new RuntimeException('Workbook Balance Order sudah tersedia.');
        }

        $reader = IOFactory::createReaderForFile($sourcePath);
        $sheets = $reader->listWorksheetNames($sourcePath);
        $missingSheets = array_diff(['OS', 'ST', 'FB'], $sheets);
        if ($missingSheets !== []) {
            throw new RuntimeException('Workbook dasar harus memiliki sheet OS, ST, dan FB.');
        }

        $directory = dirname($currentPath);
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Folder Balance Order aktif tidak dapat dibuat.');
        }

        $temporaryPath = $currentPath.'.'.bin2hex(random_bytes(6)).'.upload';
        if (! copy($sourcePath, $temporaryPath) || ! rename($temporaryPath, $currentPath)) {
            @unlink($temporaryPath);
            throw new RuntimeException('Workbook Balance Order awal gagal disimpan.');
        }

        return basename($currentPath);
    }

    /**
     * @return array{filename:string,matched_rows:int,unmatched_rows:int,ambiguous_rows:int,updated_size_cells:int}
     */
    public function generate(string $sourcePath, string $outputDirectory): array
    {
        ini_set('memory_limit', (string) config('imports.memory_limit', '512M'));

        $orderPath = $this->currentBalanceOrderPath();
        if (! is_file($orderPath)) {
            throw new RuntimeException('Template Balance Order tidak ditemukan.');
        }

        $sourceRows = $this->indexDailyBalanceRows($sourcePath);
        $reader = IOFactory::createReaderForFile($orderPath);
        $orderBook = $reader->load($orderPath);
        $sizeColumns = $this->matchSizeColumns($orderBook, $sourceRows['_size_columns']);
        unset($sourceRows['_size_columns']);
        $stats = ['matched_rows' => 0, 'unmatched_rows' => 0, 'ambiguous_rows' => 0, 'updated_size_cells' => 0];

        foreach (['OS', 'ST', 'FB'] as $component) {
            if (! $orderBook->sheetNameExists($component)) {
                throw new RuntimeException("Sheet {$component} tidak ditemukan pada template Balance Order.");
            }

            $sheet = $orderBook->getSheetByName($component);
            $lastRow = $sheet->getHighestDataRow();
            for ($row = 5; $row <= $lastRow; $row++) {
                for ($columnIndex = Coordinate::columnIndexFromString('AH'); $columnIndex <= Coordinate::columnIndexFromString('AY'); $columnIndex++) {
                    $targetColumn = Coordinate::stringFromColumnIndex($columnIndex);
                    $cell = $sheet->getCell($targetColumn.$row);
                    $formula = (string) $cell->getValue();
                    if ($cell->isFormula() && str_contains($formula, '[')) {
                        $sheet->setCellValue($targetColumn.$row, null);
                    }
                }

                $barcode = $this->normalizeLot((string) $sheet->getCell("C{$row}")->getValue());
                if ($barcode === '') {
                    continue;
                }

                $candidates = $sourceRows[$barcode] ?? [];
                $candidates = array_values(array_filter(
                    $candidates,
                    fn (array $candidate) => $candidate['component'] === $component
                ));

                if (count($candidates) === 0) {
                    $stats['unmatched_rows']++;

                    continue;
                }
                if (count($candidates) > 1) {
                    $stats['ambiguous_rows']++;

                    continue;
                }

                $record = $candidates[0];
                $stats['matched_rows']++;
                foreach ($sizeColumns[$component] as $targetColumn => $sourceColumn) {
                    $value = $record['balances'][$sourceColumn] ?? null;
                    $sheet->setCellValue($targetColumn.$row, $value);
                    $stats['updated_size_cells']++;
                }

                if ($sheet->getCell("AZ{$row}")->isFormula()) {
                    $sheet->setCellValue("AZ{$row}", '=SUM(AH'.$row.':AY'.$row.')');
                } else {
                    $total = 0;
                    for ($columnIndex = Coordinate::columnIndexFromString('AH'); $columnIndex <= Coordinate::columnIndexFromString('AY'); $columnIndex++) {
                        $value = $sheet->getCell(Coordinate::stringFromColumnIndex($columnIndex).$row)->getValue();
                        if (is_numeric($value)) {
                            $total += (float) $value;
                        }
                    }
                    $sheet->setCellValue("AZ{$row}", $total);
                }
            }
        }

        $orderBook->getCalculationEngine()->disableCalculationCache();
        $filename = 'Balance Order Subcontract '.now()->format('md').'.xlsx';
        if (! is_dir($outputDirectory) && ! mkdir($outputDirectory, 0775, true) && ! is_dir($outputDirectory)) {
            throw new RuntimeException('Folder hasil Balance Order tidak dapat dibuat.');
        }

        $writer = new Xlsx($orderBook);
        $writer->setPreCalculateFormulas(false);
        $writer->save($outputDirectory.'/'.$filename);
        $orderBook->disconnectWorksheets();
        $this->rememberCurrentBalanceOrder($outputDirectory.'/'.$filename);

        return ['filename' => $filename] + $stats;
    }

    /**
     * @return array{filename:string,added_rows:int,skipped_duplicates:int,summary_rows:int}
     */
    public function appendContractRows(string $sourcePath, string $outputDirectory, string $component, string $vendorCode, string $mode = 'new'): array
    {
        ini_set('memory_limit', (string) config('imports.memory_limit', '512M'));

        $orderPath = $this->currentBalanceOrderPath();
        if (! is_file($orderPath)) {
            throw new RuntimeException('Template Balance Order tidak ditemukan.');
        }

        $reader = IOFactory::createReaderForFile($sourcePath);
        $availableSheets = $reader->listWorksheetNames($sourcePath);
        $sourceSheet = in_array($component, $availableSheets, true)
            ? $component
            : (in_array('PSHEET', $availableSheets, true) ? 'PSHEET' : null);
        if ($sourceSheet === null) {
            throw new RuntimeException("File kontrak harus memiliki sheet {$component} atau sheet PSHEET.");
        }
        $isPsheetFormat = $sourceSheet === 'PSHEET';
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly([$sourceSheet]);
        $uploadBook = $reader->load($sourcePath);
        $uploadSheet = $uploadBook->getSheetByName($sourceSheet);
        $newRows = [];
        $uploadLastRow = $uploadSheet->getHighestDataRow();
        for ($row = 5; $row <= $uploadLastRow; $row++) {
            $values = array_fill(1, Coordinate::columnIndexFromString('BF'), null);
            $barcode = '';
            $psheet = '';
            $quantityFormula = false;
            if ($isPsheetFormat) {
                $psheet = trim((string) $uploadSheet->getCell("C{$row}")->getValue());
                $barcode = $this->normalizeLot((string) $uploadSheet->getCell("D{$row}")->getValue());
                $contractReference = trim((string) $uploadSheet->getCell("AG{$row}")->getValue());
                $sourceToTarget = ['A' => 'B', 'B' => 'C', 'C' => 'D', 'D' => 'E', 'E' => 'F', 'F' => 'G', 'G' => 'H', 'H' => 'I', 'I' => 'J', 'J' => 'K', 'K' => 'L', 'L' => 'M'];
                foreach ($sourceToTarget as $targetColumn => $sourceColumn) {
                    $values[Coordinate::columnIndexFromString($targetColumn)] = $uploadSheet->getCell($sourceColumn.$row)->getValue();
                }
                for ($offset = 0; $offset < Coordinate::columnIndexFromString('AF') - Coordinate::columnIndexFromString('O') + 1; $offset++) {
                    $sourceColumn = Coordinate::stringFromColumnIndex(Coordinate::columnIndexFromString('O') + $offset);
                    $targetColumn = Coordinate::stringFromColumnIndex(Coordinate::columnIndexFromString('N') + $offset);
                    $values[Coordinate::columnIndexFromString($targetColumn)] = $uploadSheet->getCell($sourceColumn.$row)->getValue();
                }
                $values[Coordinate::columnIndexFromString('AF')] = $contractReference;
                $values[Coordinate::columnIndexFromString('AG')] = $uploadSheet->getCell("AH{$row}")->getValue();
                $quantityFormula = true;
            } else {
                $barcode = $this->normalizeLot((string) $uploadSheet->getCell("C{$row}")->getValue());
                $psheet = trim((string) $uploadSheet->getCell("B{$row}")->getValue());
                $contractReference = trim((string) $uploadSheet->getCell("AF{$row}")->getValue());
                for ($column = 1; $column <= Coordinate::columnIndexFromString('BF'); $column++) {
                    $cell = $uploadSheet->getCell(Coordinate::stringFromColumnIndex($column).$row);
                    $values[$column] = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                }
            }

            $tooling = trim((string) $values[Coordinate::columnIndexFromString('D')]);
            $color = trim((string) $values[Coordinate::columnIndexFromString('I')]);
            $identity = $barcode !== ''
                ? 'BARCODE:'.$barcode
                : ($psheet !== '' ? 'PSHEET:'.$this->normalizeLot($psheet).'|TOOL:'.$this->normalizeLot($tooling).'|COLOR:'.$this->normalizeLot($color) : '');
            if ($identity === '') {
                continue;
            }
            if ($contractReference === '') {
                throw new RuntimeException('Kontrak kerja pada kolom '.($isPsheetFormat ? 'AG' : 'AF')." kosong di baris {$row}.");
            }

            $newRows[] = ['identity' => $identity, 'barcode' => $barcode, 'psheet' => $psheet, 'contract' => $contractReference, 'values' => $values, 'quantity_formula' => $quantityFormula];
        }
        $uploadBook->disconnectWorksheets();
        if (! $newRows) {
            throw new RuntimeException('Tidak ada baris order dengan PSHEET atau Barcode pada file kontrak baru.');
        }

        $orderReader = IOFactory::createReaderForFile($orderPath);
        $orderBook = $orderReader->load($orderPath);
        if (! $orderBook->sheetNameExists($component)) {
            throw new RuntimeException("Sheet {$component} tidak ditemukan pada Balance Order.");
        }
        $targetSheet = $orderBook->getSheetByName($component);
        $lastRow = $targetSheet->getHighestDataRow();
        $lastDataRow = 4;
        $existing = [];
        $existingPsheetRows = [];
        for ($row = 5; $row <= $lastRow; $row++) {
            $barcode = $this->normalizeLot((string) $targetSheet->getCell("C{$row}")->getValue());
            $psheet = trim((string) $targetSheet->getCell("B{$row}")->getValue());
            if ($barcode === '' && $psheet === '') {
                continue;
            }
            $lastDataRow = $row;
            $contract = mb_strtoupper(trim((string) $targetSheet->getCell("AF{$row}")->getValue()));
            $tooling = trim((string) $targetSheet->getCell("D{$row}")->getValue());
            $color = trim((string) $targetSheet->getCell("I{$row}")->getValue());
            $identity = $barcode !== ''
                ? 'BARCODE:'.$barcode
                : 'PSHEET:'.$this->normalizeLot($psheet).'|TOOL:'.$this->normalizeLot($tooling).'|COLOR:'.$this->normalizeLot($color);
            $existing[$identity.'|'.$contract] = true;
            if ($psheet !== '') {
                $existingPsheetRows[$this->normalizeLot($psheet)][] = [
                    'row' => $row,
                    'tooling' => $this->normalizeLot($tooling),
                    'style_code' => $this->normalizeLot((string) $targetSheet->getCell("E{$row}")->getValue()),
                    'model' => $this->normalizeLot((string) $targetSheet->getCell("F{$row}")->getValue()),
                    'part_color' => $this->normalizeLot((string) $targetSheet->getCell("H{$row}")->getValue()),
                    'color' => $this->normalizeLot($color),
                    'rp_week' => $this->normalizeLot((string) $targetSheet->getCell("J{$row}")->getValue()),
                    'psd' => $this->normalizeLot((string) $targetSheet->getCell("K{$row}")->getValue()),
                ];
            }
        }

        $summaryData = [];
        $addedRows = 0;
        $updatedRows = 0;
        $skippedDuplicates = 0;
        $updatedTargetRows = [];
        $styleRow = max(5, $lastDataRow);
        foreach ($newRows as $newRow) {
            $duplicateKey = $newRow['identity'].'|'.mb_strtoupper($newRow['contract']);
            if ($mode === 'update') {
                $psheetKey = $this->normalizeLot($newRow['psheet']);
                $candidates = $psheetKey !== '' ? ($existingPsheetRows[$psheetKey] ?? []) : [];
                if ($psheetKey === '' || ! $candidates) {
                    $skippedDuplicates++;

                    continue;
                }
                $candidates = array_values(array_filter($candidates, fn (array $candidate) => ! isset($updatedTargetRows[$candidate['row']])));
                if (! $candidates) {
                    $skippedDuplicates++;

                    continue;
                }
                $keys = ['D' => 'tooling', 'E' => 'style_code', 'F' => 'model', 'H' => 'part_color', 'I' => 'color'];
                $matched = array_values(array_filter($candidates, function (array $candidate) use ($keys, $newRow): bool {
                    foreach ($keys as $column => $key) {
                        $value = $this->normalizeLot((string) $newRow['values'][Coordinate::columnIndexFromString($column)]);
                        if ($value !== $candidate[$key]) {
                            return false;
                        }
                    }

                    return true;
                }));
                if (! $matched && count($candidates) === 1) {
                    $matched = $candidates;
                }
                if (count($matched) > 1) {
                    $rpWeek = $this->normalizeLot((string) $newRow['values'][Coordinate::columnIndexFromString('J')]);
                    $psd = $this->normalizeLot((string) $newRow['values'][Coordinate::columnIndexFromString('K')]);
                    $datedMatches = array_values(array_filter($matched, fn (array $candidate) => $candidate['rp_week'] === $rpWeek && $candidate['psd'] === $psd));
                    if ($datedMatches) {
                        $matched = $datedMatches;
                    }
                }
                if (! $matched) {
                    throw new RuntimeException("PSHEET {$newRow['psheet']} ditemukan, tetapi tool, model, atau warna tidak cocok dengan baris yang ada.");
                }

                $targetRow = $matched[0]['row'];
                $updatedTargetRows[$targetRow] = true;
                for ($column = 1; $column <= Coordinate::columnIndexFromString('AG'); $column++) {
                    $targetSheet->setCellValue(Coordinate::stringFromColumnIndex($column).$targetRow, $newRow['values'][$column]);
                }
                if ($newRow['quantity_formula']) {
                    $targetSheet->setCellValue("M{$targetRow}", '=SUM(N'.$targetRow.':AE'.$targetRow.')');
                    foreach (['J', 'K'] as $dateColumn) {
                        $format = $targetSheet->getStyle($dateColumn.'6')->getNumberFormat()->getFormatCode();
                        $targetSheet->getStyle($dateColumn.$targetRow)->getNumberFormat()->setFormatCode($format);
                    }
                }
                $targetSheet->setCellValue("AZ{$targetRow}", '=SUM(AH'.$targetRow.':AY'.$targetRow.')');
                $updatedRows++;
                $this->collectSummaryRow($targetSheet, $targetRow, $summaryData);

                continue;
            }

            if (isset($existing[$duplicateKey])) {
                $skippedDuplicates++;

                continue;
            }

            $targetRow = $lastDataRow + 1;
            if ($lastDataRow >= 5) {
                $targetSheet->duplicateStyle($targetSheet->getStyle("A{$styleRow}:BF{$styleRow}"), "A{$targetRow}:BF{$targetRow}");
                $height = $targetSheet->getRowDimension($styleRow)->getRowHeight();
                if ($height !== -1) {
                    $targetSheet->getRowDimension($targetRow)->setRowHeight($height);
                }
            }

            for ($column = 1; $column <= Coordinate::columnIndexFromString('BF'); $column++) {
                $targetSheet->setCellValue(Coordinate::stringFromColumnIndex($column).$targetRow, $newRow['values'][$column]);
            }
            for ($offset = 0; $offset < 18; $offset++) {
                $orderSizeColumn = Coordinate::stringFromColumnIndex(Coordinate::columnIndexFromString('N') + $offset);
                $balanceColumn = Coordinate::stringFromColumnIndex(Coordinate::columnIndexFromString('AH') + $offset);
                $targetSheet->setCellValue($balanceColumn.$targetRow, '='.$orderSizeColumn.$targetRow);
            }
            if ($newRow['quantity_formula']) {
                $targetSheet->setCellValue("M{$targetRow}", '=SUM(N'.$targetRow.':AE'.$targetRow.')');
                foreach (['J', 'K'] as $dateColumn) {
                    $format = $targetSheet->getStyle($dateColumn.'6')->getNumberFormat()->getFormatCode();
                    $targetSheet->getStyle($dateColumn.$targetRow)->getNumberFormat()->setFormatCode($format);
                }
            }
            $targetSheet->setCellValue("AZ{$targetRow}", '=SUM(AH'.$targetRow.':AY'.$targetRow.')');
            if ($targetSheet->getCell("BF{$targetRow}")->getValue() === null) {
                $targetSheet->setCellValue("BF{$targetRow}", '=TODAY()');
            }

            $existing[$duplicateKey] = true;
            $lastDataRow = $targetRow;
            $addedRows++;
            $this->collectSummaryRow($targetSheet, $targetRow, $summaryData);
        }

        if ($addedRows === 0 && $updatedRows === 0) {
            if ($mode === 'update') {
                throw new RuntimeException('Tidak ada PSHEET pada file yang cocok dengan baris yang sudah ada di sheet '.$component.'.');
            }
            throw new RuntimeException('Semua PSHEET/Barcode dan kontrak pada file ini sudah ada di sheet '.$component.'.');
        }

        $summaryRows = $this->appendSummaryRows($orderBook, $component, $vendorCode, array_values($summaryData));
        $orderBook->getCalculationEngine()->disableCalculationCache();
        $filename = 'Balance Order Subcontract '.now()->format('md').'.xlsx';
        if (! is_dir($outputDirectory) && ! mkdir($outputDirectory, 0775, true) && ! is_dir($outputDirectory)) {
            throw new RuntimeException('Folder hasil Balance Order tidak dapat dibuat.');
        }

        $writer = new Xlsx($orderBook);
        $writer->setPreCalculateFormulas(false);
        $writer->save($outputDirectory.'/'.$filename);
        $orderBook->disconnectWorksheets();
        $this->rememberCurrentBalanceOrder($outputDirectory.'/'.$filename);

        return ['filename' => $filename, 'added_rows' => $addedRows, 'updated_rows' => $updatedRows, 'skipped_duplicates' => $skippedDuplicates, 'summary_rows' => $summaryRows];
    }

    /** @param array<string, array{tooling:string,model:string,color:string,contract:string}> $summaryData */
    private function collectSummaryRow($sheet, int $row, array &$summaryData): void
    {
        $tooling = trim((string) $sheet->getCell("D{$row}")->getValue());
        $model = trim((string) $sheet->getCell("F{$row}")->getValue());
        $color = trim((string) $sheet->getCell("I{$row}")->getValue());
        $contract = trim((string) $sheet->getCell("AF{$row}")->getValue());
        if ($tooling === '' || $color === '' || $contract === '') {
            return;
        }
        $key = implode('|', [mb_strtoupper($tooling), mb_strtoupper($model), mb_strtoupper($color), mb_strtoupper($contract)]);
        $summaryData[$key] = ['tooling' => $tooling, 'model' => $model, 'color' => $color, 'contract' => $contract];
    }

    /**
     * @param  list<array{tooling:string,model:string,color:string,contract:string}>  $newGroups
     */
    private function appendSummaryRows(Spreadsheet $orderBook, string $component, string $vendorCode, array $newGroups): int
    {
        if (! $newGroups) {
            return 0;
        }

        if (! $orderBook->sheetNameExists('SUMMARY')) {
            throw new RuntimeException('Sheet SUMMARY tidak ditemukan pada Balance Order.');
        }

        $summary = $orderBook->getSheetByName('SUMMARY');
        $lastRow = $summary->getHighestDataRow();
        $vendorName = $vendorCode === 'KUMKANG' ? 'KUM KANG' : $vendorCode;
        $currentVendor = '';
        $existingGroups = [];
        $groupRows = [];
        $groupTotals = [];
        $lastDetailGroup = null;
        $componentStyleRow = null;
        $vendorStyleRow = null;
        $totalStyleRow = null;

        for ($row = 3; $row <= $lastRow; $row++) {
            $vendor = trim((string) $summary->getCell("A{$row}")->getValue());
            if ($vendor !== '') {
                $currentVendor = $vendor;
            }

            $tooling = trim((string) $summary->getCell("B{$row}")->getValue());
            if ($totalStyleRow === null && str_contains(mb_strtoupper($tooling), 'TOTAL')) {
                $totalStyleRow = $row;
            }

            $rowComponent = $this->componentForSummaryFormula((string) $summary->getCell("E{$row}")->getValue());
            if ($rowComponent !== null) {
                if ($rowComponent === $component && $componentStyleRow === null) {
                    $componentStyleRow = $row;
                }
                if ($rowComponent === $component && mb_strtoupper($currentVendor) === mb_strtoupper($vendorName) && $vendorStyleRow === null) {
                    $vendorStyleRow = $row;
                }

                $model = trim((string) $summary->getCell("C{$row}")->getValue());
                $toolKey = $this->summaryToolGroupKey($rowComponent, $currentVendor, $tooling, $model);
                $groupRows[$toolKey][] = $row;
                $lastDetailGroup = $toolKey;

                $color = trim((string) $summary->getCell("D{$row}")->getValue());
                $contract = trim((string) $summary->getCell("F{$row}")->getValue());
                if ($tooling !== '' && $color !== '' && $contract !== '') {
                    $key = $this->summaryGroupKey($rowComponent, $currentVendor, $tooling, $model, $color, $contract);
                    $existingGroups[$key] = true;
                }
            } elseif ($lastDetailGroup !== null && str_contains(mb_strtoupper($tooling), 'TOTAL')) {
                $groupTotals[$lastDetailGroup] = $row;
                $lastDetailGroup = null;
            }
        }

        if ($componentStyleRow === null) {
            throw new RuntimeException("Tidak ditemukan baris format Summary untuk component {$component}.");
        }
        $vendorStyleRow ??= $componentStyleRow;
        $totalStyleRow ??= $componentStyleRow;

        $componentSheet = "'{$component}'";
        $addSheet = "'{$component} Add'";
        $newByTooling = [];
        foreach ($newGroups as $group) {
            $key = $this->summaryGroupKey($component, $vendorName, $group['tooling'], $group['model'], $group['color'], $group['contract']);
            if (isset($existingGroups[$key])) {
                continue;
            }

            $toolKey = $this->summaryToolGroupKey($component, $vendorName, $group['tooling'], $group['model']);
            $newByTooling[$toolKey]['tooling'] = $group['tooling'];
            $newByTooling[$toolKey]['model'] = $group['model'];
            $newByTooling[$toolKey]['groups'][] = $group;
            $existingGroups[$key] = true;
        }

        if (! $newByTooling) {
            return 0;
        }

        $insertPlans = [];
        $newToolGroups = [];
        foreach ($newByTooling as $toolKey => $toolGroup) {
            if (isset($groupRows[$toolKey], $groupTotals[$toolKey])) {
                $insertPlans[] = [
                    'kind' => 'existing',
                    'at' => $groupTotals[$toolKey],
                    'tool_key' => $toolKey,
                    'style_row' => $groupRows[$toolKey][0],
                    'groups' => $toolGroup['groups'],
                ];
            } else {
                $newToolGroups[$toolKey] = $toolGroup;
            }
        }

        if ($newToolGroups) {
            $vendorLastRow = null;
            foreach ($groupRows as $toolKey => $rows) {
                $parts = explode('|', $toolKey);
                if (mb_strtoupper($parts[1] ?? '') === mb_strtoupper(preg_replace('/\s+/', '', $vendorName) ?? '')) {
                    $vendorLastRow = max($vendorLastRow ?? 0, $groupTotals[$toolKey] ?? max($rows));
                }
            }
            $insertPlans[] = [
                'kind' => 'new_tools',
                'at' => $vendorLastRow !== null ? $vendorLastRow + 1 : $lastRow + 1,
                'groups_by_tooling' => $newToolGroups,
            ];
        }

        usort($insertPlans, fn (array $a, array $b) => $b['at'] <=> $a['at']);
        $rowsAdded = 0;
        foreach ($insertPlans as $plan) {
            if ($plan['kind'] === 'existing') {
                $totalRowBefore = $plan['at'];
                $detailRowsBefore = $groupRows[$plan['tool_key']];
                $firstDetailRow = min($detailRowsBefore);
                $newDetailCount = count($plan['groups']);
                $vendorMerge = $this->summaryVendorMergeForRows($summary, $firstDetailRow, $totalRowBefore);
                if ($vendorMerge !== null) {
                    $summary->unmergeCells($vendorMerge);
                }
                $summary->insertNewRowBefore($totalRowBefore, $newDetailCount);
                for ($index = 0; $index < $newDetailCount; $index++) {
                    $this->writeSummaryDetailRow($summary, $totalRowBefore + $index, $plan['style_row'], $vendorName, $componentSheet, $addSheet, $plan['groups'][$index], false);
                }
                $newTotalRow = $totalRowBefore + $newDetailCount;
                $summary->setCellValue("G{$newTotalRow}", "=SUM(G{$firstDetailRow}:G".($newTotalRow - 1).')');
                if ($vendorMerge !== null) {
                    [$vendorStart] = explode(':', $vendorMerge);
                    [$vendorColumn, $vendorStartRow] = Coordinate::coordinateFromString($vendorStart);
                    $summary->mergeCells($vendorColumn.$vendorStartRow.':'.$vendorColumn.$newTotalRow);
                }
                $rowsAdded += $newDetailCount;

                continue;
            }

            $blockRows = 0;
            foreach ($plan['groups_by_tooling'] as $toolGroup) {
                $blockRows += count($toolGroup['groups']) + 1;
            }
            $summary->insertNewRowBefore($plan['at'], $blockRows);
            $cursor = $plan['at'];
            foreach ($plan['groups_by_tooling'] as $toolGroup) {
                $firstDetailRow = $cursor;
                foreach ($toolGroup['groups'] as $group) {
                    $this->writeSummaryDetailRow($summary, $cursor, $vendorStyleRow, $vendorName, $componentSheet, $addSheet, $group, $cursor === $firstDetailRow);
                    $cursor++;
                    $rowsAdded++;
                }
                $totalRow = $cursor++;
                $this->writeSummaryTotalRow($summary, $totalRow, $totalStyleRow, $firstDetailRow, $totalRow - 1);
                $summary->mergeCells("A{$firstDetailRow}:A{$totalRow}");
            }
        }

        return $rowsAdded;
    }

    private function summaryToolGroupKey(string $component, string $vendor, string $tooling, string $model): string
    {
        return implode('|', array_map(fn (string $value) => mb_strtoupper(preg_replace('/\s+/', '', trim($value)) ?? ''), [$component, $vendor, $tooling, $model]));
    }

    private function summaryVendorMergeForRows($summary, int $firstRow, int $lastRow): ?string
    {
        foreach ($summary->getMergeCells() as $range) {
            if (! str_starts_with($range, 'A')) {
                continue;
            }
            [$start, $end] = explode(':', $range);
            [$startColumn, $startRow] = Coordinate::coordinateFromString($start);
            [$endColumn, $endRow] = Coordinate::coordinateFromString($end);
            if ($startColumn === 'A' && $endColumn === 'A' && $startRow <= $firstRow && $endRow >= $lastRow) {
                return $range;
            }
        }

        return null;
    }

    /** @param array{tooling:string,model:string,color:string,contract:string} $group */
    private function writeSummaryDetailRow($summary, int $row, int $styleRow, string $vendorName, string $componentSheet, string $addSheet, array $group, bool $writeVendor): void
    {
        $summary->duplicateStyle($summary->getStyle("A{$styleRow}:G{$styleRow}"), "A{$row}:G{$row}");
        $summary->getStyle("B{$row}:G{$row}")->getFont()->setSize(11);
        $height = $summary->getRowDimension($styleRow)->getRowHeight();
        if ($height !== -1) {
            $summary->getRowDimension($row)->setRowHeight($height);
        }
        if ($writeVendor) {
            $summary->setCellValue("A{$row}", $vendorName);
        }
        $summary->setCellValue("B{$row}", $group['tooling']);
        $summary->setCellValue("C{$row}", $group['model']);
        $summary->setCellValue("D{$row}", $group['color']);
        $summary->setCellValue("F{$row}", $group['contract']);
        $summary->setCellValue("E{$row}", "=SUMIFS({$componentSheet}!\$M:\$M,{$componentSheet}!\$D:\$D,\$B{$row},{$componentSheet}!\$F:\$F,\$C{$row},{$componentSheet}!\$I:\$I,\$D{$row},{$componentSheet}!\$AF:\$AF,\$F{$row})+SUMIFS({$addSheet}!\$M:\$M,{$addSheet}!\$D:\$D,\$B{$row},{$addSheet}!\$F:\$F,\$C{$row},{$addSheet}!\$I:\$I,\$D{$row},{$addSheet}!\$AF:\$AF,\$F{$row})");
        $summary->setCellValue("G{$row}", "=SUMIFS({$componentSheet}!\$AZ:\$AZ,{$componentSheet}!\$D:\$D,\$B{$row},{$componentSheet}!\$F:\$F,\$C{$row},{$componentSheet}!\$I:\$I,\$D{$row},{$componentSheet}!\$AF:\$AF,\$F{$row})+SUMIFS({$addSheet}!\$AZ:\$AZ,{$addSheet}!\$D:\$D,\$B{$row},{$addSheet}!\$F:\$F,\$C{$row},{$addSheet}!\$I:\$I,\$D{$row},{$addSheet}!\$AF:\$AF,\$F{$row})");
    }

    private function writeSummaryTotalRow($summary, int $row, int $styleRow, int $firstDetailRow, int $lastDetailRow): void
    {
        $summary->duplicateStyle($summary->getStyle("B{$styleRow}:G{$styleRow}"), "B{$row}:G{$row}");
        $summary->getStyle("B{$row}:G{$row}")->getFont()->setSize(11);
        $height = $summary->getRowDimension($styleRow)->getRowHeight();
        if ($height !== -1) {
            $summary->getRowDimension($row)->setRowHeight($height);
        }
        $summary->setCellValue("B{$row}", 'TOTAL 數量');
        $summary->setCellValue("G{$row}", "=SUM(G{$firstDetailRow}:G{$lastDetailRow})");
    }

    private function componentForSummaryFormula(string $formula): ?string
    {
        foreach (['OS', 'ST', 'FB'] as $component) {
            if (str_contains($formula, $component.'!') || str_contains($formula, "'{$component}'!")) {
                return $component;
            }
        }

        return null;
    }

    private function summaryGroupKey(string $component, string $vendor, string $tooling, string $model, string $color, string $contract): string
    {
        return implode('|', array_map(fn (string $value) => mb_strtoupper(preg_replace('/\s+/', '', trim($value)) ?? ''), [$component, $vendor, $tooling, $model, $color, $contract]));
    }

    private function currentBalanceOrderPath(): string
    {
        $currentPath = storage_path('app/state/balance_order_current.xlsx');

        return is_file($currentPath) ? $currentPath : storage_path('app/templates/'.self::ORDER_TEMPLATE);
    }

    private function rememberCurrentBalanceOrder(string $path): void
    {
        $currentPath = storage_path('app/state/balance_order_current.xlsx');
        $directory = dirname($currentPath);
        if (! is_dir($directory) && ! mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Folder Balance Order aktif tidak dapat dibuat.');
        }
        if (! copy($path, $currentPath)) {
            throw new RuntimeException('Balance Order terbaru tidak dapat disimpan sebagai workbook aktif.');
        }
    }

    /**
     * @return array<string, array<int, array{component:string,balances:array<string,mixed>}>>
     */
    private function indexDailyBalanceRows(string $path): array
    {
        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly(['Unbalance Report ', 'Unbalance Report']);
        $book = $reader->load($path);
        $report = null;
        foreach ($book->getWorksheetIterator() as $sheet) {
            if (trim($sheet->getTitle()) === 'Unbalance Report') {
                $report = $sheet;
                break;
            }
        }
        if (! $report) {
            throw new RuntimeException('Sheet Unbalance Report tidak ditemukan pada workbook Daily Balance.');
        }

        $sizeColumns = [];
        for ($column = Coordinate::columnIndexFromString('Q'); $column <= Coordinate::columnIndexFromString('AH'); $column++) {
            $letter = Coordinate::stringFromColumnIndex($column);
            $sizeColumns[$letter] = $this->headerTokens($report, $letter, [3, 4, 5]);
        }

        $rows = [];
        $lastRow = $report->getHighestDataRow();
        for ($row = 6; $row <= $lastRow; $row++) {
            $lot = $this->normalizeLot((string) $report->getCell("D{$row}")->getValue());
            if ($lot === '') {
                continue;
            }

            $balances = [];
            foreach (array_keys($sizeColumns) as $column) {
                $cell = $report->getCell($column.$row);
                $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                $balances[$column] = is_numeric($value) ? (float) $value : 0;
            }
            $rows[$lot][] = [
                'component' => $this->componentForStatus((string) $report->getCell("C{$row}")->getValue()),
                'balances' => $balances,
            ];
        }

        $book->disconnectWorksheets();
        $rows['_size_columns'] = $sizeColumns;

        return $rows;
    }

    /**
     * @param  array<string, array<int, string>>  $sourceSizeColumns
     * @return array<string, string>
     */
    private function matchSizeColumns(Spreadsheet $orderBook, array $sourceSizeColumns): array
    {
        $matched = [];
        foreach (['OS', 'ST', 'FB'] as $component) {
            $sheet = $orderBook->getSheetByName($component);
            for ($column = Coordinate::columnIndexFromString('AH'); $column <= Coordinate::columnIndexFromString('AY'); $column++) {
                $targetLetter = Coordinate::stringFromColumnIndex($column);
                $targetTokens = $this->headerTokens($sheet, $targetLetter, [2, 3, 4]);
                $sizeTokens = array_values(array_filter($targetTokens, fn (string $token) => str_starts_with($token, 'M')));
                $preferredTokens = $sizeTokens ?: $targetTokens;
                $sourceCandidates = [];

                foreach ($sourceSizeColumns as $sourceLetter => $tokens) {
                    if (array_intersect($preferredTokens, $tokens)) {
                        $sourceCandidates[$sourceLetter] = true;
                    }
                }

                if (count($sourceCandidates) === 1) {
                    $matched[$component][$targetLetter] = array_key_first($sourceCandidates);
                }
            }
        }

        return $matched;
    }

    /**
     * @param  list<int>  $rows
     * @return list<string>
     */
    private function headerTokens($sheet, string $column, array $rows): array
    {
        $tokens = [];
        foreach ($rows as $row) {
            $value = mb_strtoupper((string) $sheet->getCell($column.$row)->getValue());
            if (preg_match_all('/(?:M\d+|W\d+|J\d+|C\d+)/', $value, $matches)) {
                foreach ($matches[0] as $match) {
                    $tokens[] = $match;
                }
            }
        }

        return array_values(array_unique($tokens));
    }

    private function normalizeLot(string $lot): string
    {
        return mb_strtoupper(preg_replace('/\s+/', '', trim($lot)) ?? '');
    }

    private function componentForStatus(string $status): ?string
    {
        $status = preg_replace('/[^a-z]/', '', mb_strtolower(trim($status))) ?? '';

        return match (true) {
            str_contains($status, 'pulltab') => 'ST',
            str_contains($status, 'outsole') => 'OS',
            str_contains($status, 'sockliner'), str_contains($status, 'footbed') => 'FB',
            default => null,
        };
    }
}
