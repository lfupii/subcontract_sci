<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Illuminate\Support\Facades\Cache;
use Throwable;

class BalanceOrderDashboardService
{
    /** @return array{available:bool,active_psheets:int,vendor_components:array,vendors:array} */
    public function summarize(?string $vendorFilter = null): array
    {
        $path = $this->balanceOrderPath();
        if (! is_file($path)) {
            return ['available' => false, 'active_psheets' => 0, 'vendor_components' => [], 'vendors' => []];
        }

        // The Balance Order workbook can be large, and PHP's shared-hosting
        // default of 30 seconds is too short for its first summary pass.
        @set_time_limit(180);

        $cacheKey = 'balance-order-dashboard:'.hash('sha256', implode('|', [
            $path,
            (string) filemtime($path),
            (string) filesize($path),
            $vendorFilter ?? 'ALL',
        ]));

        return Cache::remember($cacheKey, now()->addMinutes(15), fn (): array => $this->readSummary($path, $vendorFilter));
    }

    /** @return array{available:bool,active_psheets:int,vendor_components:array,vendors:array} */
    private function readSummary(string $path, ?string $vendorFilter): array
    {
        ini_set('memory_limit', (string) config('imports.memory_limit', '512M'));

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly(['SUMMARY', 'OS', 'OS Add', 'ST', 'ST Add', 'FB', 'FB Add']);
        $book = $reader->load($path);

        $normalize = fn (string $value): string => mb_strtoupper(preg_replace('/\s+/', '', trim($value)) ?? '');
        $vendorCodes = ['KUMKANG' => 'KUMKANG', 'WASA' => 'WASA', 'ZHENTAI' => 'ZHENTAI'];
        $contractVendors = [];
        $vendorNames = ['KUMKANG' => 'Kumkang', 'WASA' => 'Wasa', 'ZHENTAI' => 'Zhentai'];
        if ($book->sheetNameExists('SUMMARY')) {
            $summary = $book->getSheetByName('SUMMARY');
            $activeVendor = '';
            for ($row = 3; $row <= $summary->getHighestDataRow(); $row++) {
                $vendor = trim((string) $summary->getCell("A{$row}")->getValue());
                if ($vendor !== '') {
                    $activeVendor = $vendor;
                }
                $formula = (string) $summary->getCell("E{$row}")->getValue();
                $contract = trim((string) $summary->getCell("F{$row}")->getValue());
                if ($activeVendor === '' || $contract === '') {
                    continue;
                }
                $component = null;
                foreach (['OS', 'ST', 'FB'] as $candidate) {
                    if (str_contains($formula, $candidate.'!') || str_contains($formula, "'{$candidate}'!")) {
                        $component = $candidate;
                        break;
                    }
                }
                if ($component === null) {
                    continue;
                }
                $normalizedVendor = $normalize($activeVendor);
                $vendorCode = $vendorCodes[$normalizedVendor] ?? strtoupper($activeVendor);
                $contractVendors[$component.'|'.$normalize($contract)] = $vendorCode;
                $vendorNames[$vendorCode] = $activeVendor;
            }
        }

        $components = [];
        $vendors = [];
        $psheets = [];
        foreach (['OS', 'ST', 'FB'] as $component) {
            foreach ([$component, $component.' Add'] as $sheetName) {
                if (! $book->sheetNameExists($sheetName)) {
                    continue;
                }
                $sheet = $book->getSheetByName($sheetName);
                for ($row = 5; $row <= $sheet->getHighestDataRow(); $row++) {
                    $psheet = trim((string) $sheet->getCell("B{$row}")->getValue());
                    $contract = trim((string) $sheet->getCell("AF{$row}")->getValue());
                    if ($psheet === '') {
                        continue;
                    }

                    $vendorCode = $contractVendors[$component.'|'.$normalize($contract)] ?? match ($component) {
                        'OS' => 'ZHENTAI',
                        'FB' => 'WASA',
                        default => null,
                    };
                    if ($vendorCode === null || ($vendorFilter !== null && $vendorCode !== $vendorFilter)) {
                        continue;
                    }
                    $vendorNames[$vendorCode] ??= ucfirst(strtolower($vendorCode));
                    $vendorNames[$vendorCode] = $vendorCode === 'KUMKANG' ? 'Kumkang' : $vendorNames[$vendorCode];

                    $orderPairs = 0;
                    $balancePairs = 0;
                    for ($column = Coordinate::columnIndexFromString('N'); $column <= Coordinate::columnIndexFromString('AE'); $column++) {
                        $orderPairs += $this->numericValue($sheet->getCell(Coordinate::stringFromColumnIndex($column).$row));
                    }
                    for ($column = Coordinate::columnIndexFromString('AH'); $column <= Coordinate::columnIndexFromString('AY'); $column++) {
                        $balancePairs += $this->numericValue($sheet->getCell(Coordinate::stringFromColumnIndex($column).$row));
                    }

                    $components[$vendorCode][$component] ??= ['vendor_code' => $vendorCode, 'vendor_name' => $vendorNames[$vendorCode], 'component_code' => $component, 'psheets' => 0, 'order_pairs' => 0, 'balance_pairs' => 0];
                    $components[$vendorCode][$component]['order_pairs'] += $orderPairs;
                    $components[$vendorCode][$component]['balance_pairs'] += $balancePairs;
                    $psheets[$vendorCode][$component][$normalize($psheet)] = true;

                }
            }
        }

        $vendorComponents = [];
        foreach ($components as $vendorCode => $componentRows) {
            $vendorPsheets = [];
            foreach ($componentRows as $component => &$data) {
                $data['psheets'] = count($psheets[$vendorCode][$component] ?? []);
                foreach (array_keys($psheets[$vendorCode][$component] ?? []) as $psheet) {
                    $vendorPsheets[$psheet] = true;
                }
                $vendorComponents[] = $data;
            }
            unset($data);
            $vendors[$vendorCode] = ['code' => $vendorCode, 'name' => $vendorNames[$vendorCode] ?? $vendorCode, 'active_psheets' => count($vendorPsheets)];
        }

        $book->disconnectWorksheets();
        $allPsheets = [];
        foreach ($psheets as $componentsByVendor) {
            foreach ($componentsByVendor as $psheetsByComponent) {
                foreach (array_keys($psheetsByComponent) as $psheet) {
                    $allPsheets[$psheet] = true;
                }
            }
        }

        return ['available' => true, 'active_psheets' => count($allPsheets), 'vendor_components' => $vendorComponents, 'vendors' => array_values($vendors)];
    }

    private function balanceOrderPath(): string
    {
        $path = storage_path('app/state/balance_order_current.xlsx');
        if (is_file($path)) {
            return $path;
        }

        $exports = glob(storage_path('app/exports/*.xlsx')) ?: [];
        $exports = array_values(array_filter($exports, fn (string $file) => preg_match('/^(?:\d{4} Balance Order Subcontract|Balance Order Subcontract \d{4})\.xlsx$/', basename($file))));
        usort($exports, fn (string $a, string $b) => filemtime($b) <=> filemtime($a));

        return $exports[0] ?? storage_path('app/templates/balance_order_template.xlsx');
    }

    private function numericValue($cell): float
    {
        $value = $cell->getValue();
        if (is_numeric($value)) {
            return (float) $value;
        }
        if (is_string($value) && str_starts_with($value, '=')) {
            try {
                $calculated = $cell->getCalculatedValue();

                return is_numeric($calculated) ? (float) $calculated : 0;
            } catch (Throwable) {
                return 0;
            }
        }

        return 0;
    }

}
