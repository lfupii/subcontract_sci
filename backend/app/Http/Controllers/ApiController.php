<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\BalanceOrderDashboardService;
use App\Services\DailyBalanceWorkbookService;
use App\Services\WorkbookImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

class ApiController extends Controller
{
    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        $email = mb_strtolower(trim($data['email']));
        $ipAddress = (string) $request->ip();
        $attempt = DB::table('login_attempts')->where('email', $email)->first();
        if ($attempt?->locked_at) {
            return response()->json(['message' => 'Percobaan login mencapai 6 kali. Gunakan lupa password dan hubungi admin untuk membuka akun.', 'locked' => true], 423);
        }

        if ($attempt?->blocked_until && Carbon::parse($attempt->blocked_until)->isFuture()) {
            $seconds = Carbon::parse($attempt->blocked_until)->diffInSeconds(now());

            return response()->json(['message' => "Terlalu banyak percobaan. Coba lagi dalam {$seconds} detik.", 'retry_after' => $seconds], 429);
        }

        $user = User::whereRaw('LOWER(email) = ?', [$email])->first();
        $passwordIsValid = $user ? Hash::check($data['password'], $user->password) : Hash::check($data['password'], '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
        if (! $user || ! $passwordIsValid) {
            $attempts = (int) ($attempt?->attempts ?? 0) + 1;
            $blockedUntil = $attempts === 3 ? now()->addMinute() : ($attempts === 5 ? now()->addMinutes(3) : null);
            $lockedAt = $attempts >= 6 ? now() : null;
            DB::table('login_attempts')->updateOrInsert(
                ['email' => $email],
                ['ip_address' => $ipAddress, 'attempts' => $attempts, 'blocked_until' => $blockedUntil, 'locked_at' => $lockedAt, 'updated_at' => now(), 'created_at' => $attempt?->created_at ?? now()],
            );

            if ($lockedAt) {
                return response()->json(['message' => 'Percobaan login mencapai 6 kali. Gunakan lupa password dan hubungi admin untuk membuka akun.', 'locked' => true], 423);
            }
            if ($blockedUntil) {
                $seconds = $blockedUntil->diffInSeconds(now());

                return response()->json(['message' => "Email atau password salah. Login dijeda {$seconds} detik.", 'retry_after' => $seconds], 429);
            }

            return response()->json(['message' => 'Email atau password salah.', 'attempts_remaining' => $attempts < 3 ? 3 - $attempts : 5 - $attempts], 422);
        }

        DB::table('login_attempts')->where('email', $email)->delete();
        if (! $user->is_active) {
            return response()->json(['message' => 'Akun menunggu persetujuan admin sebelum dapat mengakses data.'], 403);
        }
        if ($user->role === 'vendor' && $user->vendor_id === null) {
            return response()->json(['message' => 'Akun vendor belum ditautkan ke master vendor. Hubungi admin.'], 403);
        }

        return response()->json(['token' => $user->createToken('browser-session')->plainTextToken, 'user' => ['name' => $user->name, 'email' => $user->email, 'role' => $user->role]]);
    }

    public function signup(Request $request)
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate(['name' => 'required|string|max:150', 'email' => 'required|email|max:190|unique:users,email', 'password' => 'required|string|min:10|max:100|confirmed']);
        $user = User::create(['name' => trim($data['name']), 'email' => mb_strtolower(trim($data['email'])), 'password' => $data['password']]);
        $user->forceFill(['role' => 'read', 'is_active' => false])->save();
        DB::table('login_attempts')->where('email', $user->email)->delete();

        return response()->json(['message' => 'Pendaftaran berhasil. Tunggu persetujuan admin sebelum masuk dan melihat data.'], 201);
    }

    public function logout(Request $request)
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['ok' => true]);
    }

    public function dashboard(Request $request, BalanceOrderDashboardService $balanceDashboard)
    {
        $isVendor = $request->user()?->vendor_id !== null;
        if (! $this->canOperate($request) && ! $isVendor) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }$vendorId = $isVendor ? $request->user()->vendor_id : null;
        if ($isVendor && ! $vendorId) {
            return response()->json(['message' => 'Akun vendor belum ditautkan ke master vendor.'], 403);
        }
        $orderQuery = DB::table('orders')->where('active', true);
        if ($vendorId) {
            $orderQuery->where('vendor_id', $vendorId);
        }$orders = (clone $orderQuery)->count();
        $psheets = (clone $orderQuery)->distinct('psheet')->count('psheet');
        $models = (clone $orderQuery)->whereNotNull('model')->distinct('model')->count('model');
        $colors = (clone $orderQuery)->whereNotNull('component_color')->distinct('component_color')->count('component_color');
        $quantities = DB::table('order_sizes')->join('orders', 'orders.id', '=', 'order_sizes.order_id')->where('orders.active', true)->when($vendorId, fn ($q) => $q->where('orders.vendor_id', $vendorId))->selectRaw('SUM(order_sizes.original_qty) as total_pairs, SUM(order_sizes.balance_qty) as balance_pairs')->first();
        $balances = (int) ($quantities->balance_pairs ?? 0);
        $requirements = (float) DB::table('compound_requirements')->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))->sum('required_kg');
        $movements = DB::table('compound_movements')->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))->selectRaw("SUM(CASE WHEN movement_type='dispatch' THEN quantity_kg ELSE 0 END) as dispatched, SUM(CASE WHEN movement_type='receipt' THEN quantity_kg ELSE 0 END) as received, SUM(CASE WHEN movement_type='return' THEN quantity_kg ELSE 0 END) as returned")->first();
        $deadlineOrders = (clone $orderQuery)->whereNotNull('psd')->get(['id', 'psd']);
        $balanceByOrder = DB::table('order_sizes')->join('orders', 'orders.id', '=', 'order_sizes.order_id')->where('orders.active', true)->when($vendorId, fn ($q) => $q->where('orders.vendor_id', $vendorId))->select('orders.id', DB::raw('SUM(order_sizes.balance_qty) as balance'))->groupBy('orders.id')->get()->keyBy('id');
        $urgent = 0;
        $overdue = 0;
        foreach ($deadlineOrders as $o) {
            $bucket = $this->deadlineBucket($o->psd, (int) ($balanceByOrder->get($o->id)->balance ?? 0));
            if ($bucket === 'Overdue') {
                $overdue++;
            }if (in_array($bucket, ['Due today', 'Due tomorrow', 'Due within 3 days', 'Due within 7 days'], true)) {
                $urgent++;
            }
        }
        $vendors = DB::table('vendors')->when($vendorId, fn ($q) => $q->where('id', $vendorId))->orderBy('name')->get();
        $vendorPsheets = DB::table('orders')->join('vendors', 'vendors.id', '=', 'orders.vendor_id')->where('orders.active', true)->when($vendorId, fn ($q) => $q->where('orders.vendor_id', $vendorId))->select('vendors.code')->selectRaw('COUNT(DISTINCT orders.psheet) as active_psheets')->groupBy('vendors.code')->get()->keyBy('code');
        $vendors->each(function ($vendor) use ($vendorPsheets) {
            $vendor->active_psheets = (int) ($vendorPsheets->get($vendor->code)->active_psheets ?? 0);
        });
        $netReceived = (float) ($movements->received ?? 0) - (float) ($movements->returned ?? 0);
        $activeVendors = DB::table('orders')->where('active', true)->when($vendorId, fn ($q) => $q->where('vendor_id', $vendorId))->distinct('vendor_id')->count('vendor_id');
        $balanceByVendorComponent = DB::table('order_sizes')
            ->join('orders', 'orders.id', '=', 'order_sizes.order_id')
            ->join('vendors', 'vendors.id', '=', 'orders.vendor_id')
            ->join('components', 'components.id', '=', 'orders.component_id')
            ->where('orders.active', true)
            ->when($vendorId, fn ($q) => $q->where('orders.vendor_id', $vendorId))
            ->select('vendors.code as vendor_code', 'vendors.name as vendor_name', 'components.code as component_code')
            ->selectRaw('COUNT(DISTINCT orders.psheet) as psheets, SUM(order_sizes.original_qty) as order_pairs, SUM(order_sizes.balance_qty) as balance_pairs')
            ->groupBy('vendors.code', 'vendors.name', 'components.code')
            ->orderBy('vendors.name')->orderBy('components.code')->get();
        $balanceSnapshot = $balanceDashboard->summarize($vendorId ? DB::table('vendors')->where('id', $vendorId)->value('code') : null);
        if ($balanceSnapshot['available']) {
            $balanceByVendorComponent = collect($balanceSnapshot['vendor_components']);
            $psheets = $balanceSnapshot['active_psheets'];
            $quantities->total_pairs = (int) $balanceByVendorComponent->sum('order_pairs');
            $quantities->balance_pairs = (int) $balanceByVendorComponent->sum('balance_pairs');
            $balances = (int) $quantities->balance_pairs;
            $snapshotVendors = collect($balanceSnapshot['vendors'])->keyBy('code');
            $vendors->each(function ($vendor) use ($snapshotVendors) {
                $vendor->active_psheets = (int) data_get($snapshotVendors->get($vendor->code), 'active_psheets', 0);
            });
        }

        return response()->json(['kpis' => ['psheets' => $psheets, 'orders' => $orders, 'models' => $models, 'colors' => $colors, 'total_pairs' => (int) ($quantities->total_pairs ?? 0), 'balance_pairs' => $balances, 'required_kg' => $requirements, 'dispatched_kg' => (float) ($movements->dispatched ?? 0), 'received_kg' => (float) ($movements->received ?? 0), 'returned_kg' => (float) ($movements->returned ?? 0), 'net_received_kg' => $netReceived, 'compound_outstanding_kg' => $requirements - $netReceived, 'urgent_psd' => $urgent, 'overdue' => $overdue, 'active_vendors' => $activeVendors], 'vendors' => $vendors, 'components' => DB::table('components')->whereIn('id', DB::table('vendor_components')->whereIn('vendor_id', $vendors->pluck('id'))->select('component_id'))->orderBy('code')->get(), 'balance_by_vendor_component' => $balanceByVendorComponent, 'balance_order_available' => $balanceSnapshot['available'], 'recent_imports' => $isVendor ? [] : DB::table('import_batches')->select('id', 'kind', 'status', 'file_name', 'summary', 'created_at', 'approved_at')->orderByDesc('id')->limit(5)->get()]);
    }

    public function balanceContractDetails(Request $request)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $isVendor = $request->user()?->vendor_id !== null;
        $vendorId = $isVendor ? $request->user()->vendor_id : null;
        if ($isVendor && ! $vendorId) {
            return response()->json(['message' => 'Akun vendor belum ditautkan ke master vendor.'], 403);
        }
        $vendorCode = $request->query('vendor_code');
        if ($vendorId) {
            $vendorCode = DB::table('vendors')->where('id', $vendorId)->value('code');
        }

        $path = storage_path('app/state/balance_order_current.xlsx');
        if (! is_file($path)) {
            $exports = glob(storage_path('app/exports/*.xlsx')) ?: [];
            $exports = array_values(array_filter($exports, fn (string $file) => preg_match('/^(?:\d{4} Balance Order Subcontract|Balance Order Subcontract \d{4})\.xlsx$/', basename($file))));
            usort($exports, fn (string $a, string $b) => filemtime($b) <=> filemtime($a));
            $path = $exports[0] ?? storage_path('app/templates/balance_order_template.xlsx');
        }
        if (! is_file($path)) {
            return response()->json(['contracts' => []]);
        }

        $reader = IOFactory::createReaderForFile($path);
        $reader->setReadDataOnly(true);
        $reader->setLoadSheetsOnly(['SUMMARY', 'OS', 'OS Add', 'ST', 'ST Add', 'FB', 'FB Add']);
        $book = $reader->load($path);
        if (! $book->sheetNameExists('SUMMARY')) {
            $book->disconnectWorksheets();

            return response()->json(['contracts' => []]);
        }

        $normalize = fn (string $value): string => mb_strtoupper(preg_replace('/\s+/', '', trim($value)) ?? '');
        $balanceIndex = [];
        foreach (['OS', 'ST', 'FB'] as $component) {
            foreach ([$component, $component.' Add'] as $sheetName) {
                if (! $book->sheetNameExists($sheetName)) {
                    continue;
                }
                $sheet = $book->getSheetByName($sheetName);
                for ($row = 5; $row <= $sheet->getHighestDataRow(); $row++) {
                    $tooling = trim((string) $sheet->getCell("D{$row}")->getValue());
                    $model = trim((string) $sheet->getCell("F{$row}")->getValue());
                    $color = trim((string) $sheet->getCell("I{$row}")->getValue());
                    $contract = trim((string) $sheet->getCell("AF{$row}")->getValue());
                    if ($tooling === '' || $contract === '') {
                        continue;
                    }
                    $key = implode('|', array_map($normalize, [$component, $tooling, $model, $color, $contract]));
                    $pairs = 0;
                    for ($column = Coordinate::columnIndexFromString('AH'); $column <= Coordinate::columnIndexFromString('AY'); $column++) {
                        $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($column).$row);
                        $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                        if (is_numeric($value)) {
                            $pairs += (float) $value;
                        }
                    }
                    $balanceIndex[$key] = ($balanceIndex[$key] ?? 0) + $pairs;
                }
            }
        }

        $vendorLookup = DB::table('vendors')->get(['code', 'name'])->mapWithKeys(fn ($vendor) => [$normalize($vendor->name) => ['code' => $vendor->code, 'name' => $vendor->name]])->all();
        $summary = $book->getSheetByName('SUMMARY');
        $activeVendor = '';
        $contracts = [];
        for ($row = 3; $row <= $summary->getHighestDataRow(); $row++) {
            $vendorCell = trim((string) $summary->getCell("A{$row}")->getValue());
            if ($vendorCell !== '') {
                $activeVendor = $vendorCell;
            }
            $tooling = trim((string) $summary->getCell("B{$row}")->getValue());
            $model = trim((string) $summary->getCell("C{$row}")->getValue());
            $color = trim((string) $summary->getCell("D{$row}")->getValue());
            $formula = (string) $summary->getCell("E{$row}")->getValue();
            $contract = trim((string) $summary->getCell("F{$row}")->getValue());
            if ($tooling === '' || str_contains(mb_strtoupper($tooling), 'TOTAL') || $contract === '') {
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
            $vendor = $vendorLookup[$normalize($activeVendor)] ?? ['code' => strtoupper(str_replace(' ', '', $activeVendor)), 'name' => $activeVendor];
            if ($vendorCode && $vendor['code'] !== $vendorCode) {
                continue;
            }
            $balanceKey = implode('|', array_map($normalize, [$component, $tooling, $model, $color, $contract]));
            $balance = (float) ($balanceIndex[$balanceKey] ?? 0);
            $contractKey = implode('|', [$vendor['code'], $component, $normalize($contract)]);
            if (! isset($contracts[$contractKey])) {
                $contracts[$contractKey] = ['vendor_code' => $vendor['code'], 'vendor_name' => $vendor['name'], 'component_code' => $component, 'contract' => $contract, 'balance_pairs' => 0, 'details' => []];
            }
            $contracts[$contractKey]['balance_pairs'] += $balance;
            $contracts[$contractKey]['details'][] = ['tooling' => $tooling, 'model' => $model, 'color' => $color, 'balance_pairs' => $balance];
        }
        $book->disconnectWorksheets();

        return response()->json(['contracts' => array_values($contracts)]);
    }

    public function orders(Request $request)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        $query = DB::table('orders')->join('vendors', 'vendors.id', '=', 'orders.vendor_id')->join('components', 'components.id', '=', 'orders.component_id')->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'orders.contract_id')->select('orders.*', 'vendors.name as vendor', 'components.code as component', 'subcontract_contracts.contract_code');
        if ($request->user()->vendor_id !== null) {
            if (! $request->user()->vendor_id) {
                return response()->json(['message' => 'Akun vendor belum ditautkan ke master vendor.'], 403);
            }$query->where('orders.vendor_id', $request->user()->vendor_id);
        }
        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $s = '%'.$request->search.'%';
                $q->where('psheet', 'like', $s)->orWhere('model', 'like', $s)->orWhere('component_color', 'like', $s)->orWhere('tooling', 'like', $s);
            });
        }

        return response()->json($query->orderByDesc('orders.updated_at')->paginate(30));
    }

    public function orderSizes(Request $request, int $id)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        $order = DB::table('orders')->where('id', $id)->when($request->user()->vendor_id !== null, fn ($q) => $q->where('vendor_id', $request->user()->vendor_id))->first();
        if (! $order) {
            abort(404);
        }

        return response()->json(DB::table('order_sizes')->where('order_id', $id)->orderBy('id')->get()->map(function ($size) {
            $size->header_aliases = json_decode($size->header_aliases, true) ?? [];

            return $size;
        }));
    }

    public function orderVersions(Request $request, int $id)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        $order = DB::table('orders')->where('id', $id)->when($request->user()->vendor_id !== null, fn ($q) => $q->where('vendor_id', $request->user()->vendor_id))->first();
        if (! $order) {
            abort(404);
        }

        return response()->json(DB::table('order_versions')->where('order_id', $id)->orderByDesc('id')->get()->map(function ($version) {
            $version->metadata = json_decode($version->metadata, true);
            $version->sizes = DB::table('order_version_sizes')->where('order_version_id', $version->id)->orderBy('id')->get()->map(function ($size) {
                $size->header_aliases = json_decode($size->header_aliases, true) ?? [];
                $size->source_cells = json_decode($size->source_cells, true) ?? [];

                return $size;
            });

            return $version;
        }));
    }

    public function upload(Request $request, WorkbookImportService $parser)
    {
        if (! $this->canOperate($request)) {
            return response()->json(['message' => 'Role tidak memiliki izin import.'], 403);
        }
        $data = $request->validate(['file' => 'required|file|mimes:xlsx,xlsm|max:20480', 'kind' => 'required|in:mps,compound', 'vendor_code' => 'nullable|string', 'component_code' => 'nullable|string']);
        $file = $request->file('file');
        try {
            $parsed = $parser->preview($file->getRealPath(), $data['kind'], $data['vendor_code'] ?? null, $data['component_code'] ?? null);
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['file' => ['Workbook tidak dapat dibaca: '.$e->getMessage()]]);
        }
        $path = $file->store('imports', 'local');
        $parsed['stored_file'] = $path;
        $batch = DB::table('import_batches')->insertGetId(['kind' => $data['kind'], 'status' => 'preview', 'file_name' => $file->getClientOriginalName(), 'file_hash' => hash_file('sha256', $file->getRealPath()), 'user_id' => $request->user()->id, 'preview_data' => json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'summary' => json_encode($parsed['summary']), 'created_at' => now(), 'updated_at' => now()]);
        if ($data['kind'] === 'mps') {
            $parsed['comparison'] = $this->compareMps($parsed['records']);
        }

        return response()->json(['batch_id' => $batch, 'kind' => $data['kind'], 'file_name' => $file->getClientOriginalName(), 'preview' => $parsed]);
    }

    public function installBalanceOrderTemplate(Request $request, DailyBalanceWorkbookService $generator)
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['message' => 'Hanya admin dapat memasang workbook Balance Order awal.'], 403);
        }

        $data = $request->validate(['file' => 'required|file|mimes:xlsx,xlsm|max:20480']);
        try {
            $filename = $generator->installInitialBalanceOrder($data['file']->getRealPath());
        } catch (Throwable $exception) {
            throw ValidationException::withMessages(['file' => ['Workbook Balance Order awal gagal dipasang: '.$exception->getMessage()]]);
        }

        return response()->json(['ok' => true, 'filename' => $filename, 'message' => 'Workbook Balance Order awal sudah aktif.']);
    }

    public function generateDailyBalance(Request $request, DailyBalanceWorkbookService $generator)
    {
        if (! $this->canOperate($request)) {
            return response()->json(['message' => 'Role tidak memiliki izin memperbarui Balance Order.'], 403);
        }

        $data = $request->validate(['file' => 'required|file|mimes:xlsx,xlsm|max:20480']);
        try {
            $result = $generator->generate($data['file']->getRealPath(), storage_path('app/exports'));
        } catch (Throwable $exception) {
            throw ValidationException::withMessages(['file' => ['Balance Order gagal diperbarui: '.$exception->getMessage()]]);
        }

        return response()->json($result + ['download_url' => '/mps-balance/download/'.rawurlencode($result['filename'])]);
    }

    public function appendBalanceContracts(Request $request, DailyBalanceWorkbookService $generator)
    {
        if (! $this->canOperate($request)) {
            return response()->json(['message' => 'Role tidak memiliki izin menambahkan kontrak Balance Order.'], 403);
        }

        $data = $request->validate([
            'file' => 'required|file|mimes:xlsx,xlsm|max:20480',
            'component_code' => 'required|in:OS,ST,FB',
            'vendor_code' => 'required|exists:vendors,code',
            'mode' => 'nullable|in:new,update',
        ]);
        $vendorId = DB::table('vendors')->where('code', $data['vendor_code'])->value('id');
        $componentId = DB::table('components')->where('code', $data['component_code'])->value('id');
        if (! DB::table('vendor_components')->where('vendor_id', $vendorId)->where('component_id', $componentId)->exists()) {
            return response()->json(['message' => 'Vendor tidak menangani component yang dipilih.'], 422);
        }

        try {
            $result = $generator->appendContractRows($data['file']->getRealPath(), storage_path('app/exports'), $data['component_code'], $data['vendor_code'], $data['mode'] ?? 'new');
        } catch (Throwable $exception) {
            throw ValidationException::withMessages(['file' => ['Proses PSHEET gagal: '.$exception->getMessage()]]);
        }

        return response()->json($result + ['download_url' => '/mps-balance/download/'.rawurlencode($result['filename'])]);
    }

    public function downloadLatestBalanceOrder(Request $request)
    {
        if (! $this->canOperate($request)) {
            return response()->json(['message' => 'Role tidak memiliki izin mengunduh Balance Order.'], 403);
        }

        $activePath = storage_path('app/state/balance_order_current.xlsx');
        $exports = glob(storage_path('app/exports/*.xlsx')) ?: [];
        $exports = array_values(array_filter($exports, fn (string $path) => preg_match('/^(?:\d{4} Balance Order Subcontract|Balance Order Subcontract \d{4})\.xlsx$/', basename($path))));
        usort($exports, fn (string $a, string $b) => filemtime($b) <=> filemtime($a));
        $latestExport = $exports[0] ?? null;
        $path = is_file($activePath) ? $activePath : $latestExport;

        if ($path === null || ! is_file($path)) {
            return response()->json(['message' => 'Belum ada file Balance Order yang pernah diproses.'], 404);
        }

        $filename = $latestExport !== null ? basename($latestExport) : 'Balance Order Subcontract '.now()->format('md').'.xlsx';
        if (preg_match('/^(\d{4}) Balance Order Subcontract\.xlsx$/', $filename, $matches)) {
            $filename = 'Balance Order Subcontract '.$matches[1].'.xlsx';
        }

        return response()->download($path, $filename);
    }

    public function downloadDailyBalance(Request $request, string $filename)
    {
        if (! $this->canOperate($request)) {
            return response()->json(['message' => 'Role tidak memiliki izin mengunduh Balance Order.'], 403);
        }

        if (! preg_match('/^(?:\d{4} Balance Order Subcontract|Balance Order Subcontract \d{4})\.xlsx$/', $filename)) {
            abort(404);
        }

        $path = storage_path('app/exports/'.$filename);
        if (! is_file($path)) {
            abort(404);
        }

        return response()->download($path, $filename);
    }

    public function imports(Request $request)
    {
        if (! $this->canOperate($request)) {
            return response()->json(['message' => 'Akses hanya untuk pengguna internal pada fase awal.'], 403);
        }

        return response()->json(DB::table('import_batches')->select('id', 'kind', 'status', 'file_name', 'summary', 'created_at', 'approved_at')->orderByDesc('id')->paginate(20));
    }

    public function requirements(Request $request)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        $q = DB::table('compound_requirements')->join('vendors', 'vendors.id', '=', 'compound_requirements.vendor_id')->join('components', 'components.id', '=', 'compound_requirements.component_id')->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'compound_requirements.contract_id')->select('compound_requirements.*', 'vendors.name as vendor', 'vendors.code as vendor_code', 'components.code as component', 'subcontract_contracts.contract_code')
            ->selectSub(function ($sub) {
                $sub->from('compound_movements')->selectRaw("COALESCE(SUM(CASE WHEN movement_type='dispatch' THEN quantity_kg WHEN movement_type='return' THEN -quantity_kg ELSE 0 END),0)")->whereColumn('compound_movements.compound_requirement_id', 'compound_requirements.id');
            }, 'sent_kg');
        if ($request->user()->vendor_id !== null) {
            $q->where('compound_requirements.vendor_id', $request->user()->vendor_id);
        }
        if ($request->filled('vendor_code') && $request->user()->vendor_id === null) {
            $q->where('vendors.code', $request->string('vendor_code')->toString());
        }
        $q->whereRaw('COALESCE(compound_requirements.required_kg, 0) > (SELECT COALESCE(SUM(CASE WHEN cm.movement_type = \'dispatch\' THEN cm.quantity_kg WHEN cm.movement_type = \'return\' THEN -cm.quantity_kg ELSE 0 END), 0) FROM compound_movements cm WHERE cm.compound_requirement_id = compound_requirements.id)');

        $perPage = (int) $request->query('per_page', 10);
        if (! in_array($perPage, [10, 15, 20, 30, 50], true)) {
            $perPage = 10;
        }

        return response()->json($q->orderBy('vendors.name')->orderBy('subcontract_contracts.contract_code')->orderBy('compound_requirements.model')->orderBy('compound_requirements.color')->paginate($perPage));
    }

    public function compoundOcr(Request $request)
    {
        if (! $this->canOperate($request)) {
            return response()->json(['message' => 'Role tidak memiliki izin memindai compound.'], 403);
        }
        $data = $request->validate(['photo' => 'required|file|image|mimes:jpg,jpeg,png,webp|max:12288']);
        if (PHP_OS_FAMILY !== 'Darwin' || ! is_executable('/usr/bin/swiftc')) {
            return response()->json(['message' => 'OCR lokal memerlukan macOS Vision dan Swift. Foto tetap dapat disimpan, lalu detail bisa diisi manual.'], 501);
        }
        $path = $data['photo']->getRealPath();
        $binary = storage_path('app/compound_ocr');
        if (! is_executable($binary)) {
            $compile = '/usr/bin/swiftc -O -o '.escapeshellarg($binary).' '.escapeshellarg(base_path('scripts/compound_ocr.swift')).' 2>&1';
            exec($compile, $compileOutput, $compileStatus);
            if ($compileStatus !== 0) {
                return response()->json(['message' => 'OCR lokal gagal disiapkan. Foto tetap dapat disimpan, lalu detail bisa diisi manual.', 'detail' => implode("\n", $compileOutput)], 501);
            }
            @chmod($binary, 0755);
        }
        $command = escapeshellarg($binary).' '.escapeshellarg($path).' 2>&1';
        exec($command, $output, $status);
        if ($status !== 0) {
            return response()->json(['message' => 'Gagal membaca teks pada foto. Silakan isi lot number secara manual.', 'ocr_text' => implode("\n", $output)], 422);
        }
        $parsed = json_decode(implode("\n", $output), true);
        $text = is_array($parsed) ? (string) ($parsed['text'] ?? '') : '';
        preg_match('/\\b(?:PROD\\s*NO\\.?|LOT(?:\\s*NO\\.?)?|BATCH)\\s*[:#-]?\\s*([A-Z0-9][A-Z0-9-]{3,})\\b/i', $text, $lot);

        return response()->json(['ocr_text' => $text, 'lot_number' => $lot[1] ?? '', 'lines' => $parsed['lines'] ?? []]);
    }

    public function recordCompoundDelivery(Request $request)
    {
        if (! $this->canOperate($request)) {
            return response()->json(['message' => 'Role tidak memiliki izin mencatat pengiriman compound.'], 403);
        }
        $d = $request->validate([
            'requirement_id' => 'required|integer|exists:compound_requirements,id',
            'bag_count' => 'required|integer|min:0|max:99999',
            'additional_kg' => 'nullable|numeric|min:0|max:999999',
            'lot_number' => 'nullable|string|max:120',
            'model' => 'nullable|string|max:200',
            'color' => 'nullable|string|max:200',
            'movement_date' => 'required|date',
            'notes' => 'nullable|string|max:2000',
            'ocr_text' => 'nullable|string|max:10000',
            'photo' => 'required|file|image|mimes:jpg,jpeg,png,webp|max:12288',
        ]);
        $requirement = DB::table('compound_requirements')->join('vendors', 'vendors.id', '=', 'compound_requirements.vendor_id')->join('components', 'components.id', '=', 'compound_requirements.component_id')->where('compound_requirements.id', $d['requirement_id'])->select('compound_requirements.*', 'vendors.code as vendor_code')->first();
        if (! $requirement) {
            return response()->json(['message' => 'Baris kebutuhan compound tidak ditemukan.'], 404);
        }
        if ($request->user()->vendor_id !== null && (int) $request->user()->vendor_id !== (int) $requirement->vendor_id) {
            return response()->json(['message' => 'Akun vendor hanya dapat mencatat pengiriman untuk kebutuhannya sendiri.'], 403);
        }
        $bags = (int) $d['bag_count'];
        $extra = (float) ($d['additional_kg'] ?? 0);
        $kg = $bags * 25 + $extra;
        if ($kg <= 0) {
            throw ValidationException::withMessages(['bag_count' => 'Isi jumlah karung atau kg tambahan lebih dari 0.']);
        }
        $sent = (float) DB::table('compound_movements')->where('compound_requirement_id', $requirement->id)->selectRaw("COALESCE(SUM(CASE WHEN movement_type='dispatch' THEN quantity_kg WHEN movement_type='return' THEN -quantity_kg ELSE 0 END),0) as amount")->value('amount');
        $remaining = max(0, (float) $requirement->required_kg - $sent);
        if ($kg > $remaining + 0.0001) {
            throw ValidationException::withMessages(['bag_count' => 'Jumlah kirim melebihi sisa kebutuhan '.number_format($remaining, 3).' kg.']);
        }
        $photoPath = $d['photo']->store('compound-evidence', 'local');
        try {
            $id = DB::transaction(function () use ($d, $requirement, $bags, $extra, $kg, $photoPath, $request) {
                $id = DB::table('compound_movements')->insertGetId([
                    'vendor_id' => $requirement->vendor_id,
                    'component_id' => $requirement->component_id,
                    'compound_requirement_id' => $requirement->id,
                    'contract_id' => $requirement->contract_id,
                    'movement_type' => 'dispatch',
                    'tooling' => $requirement->tooling,
                    'formula' => $requirement->formula,
                    'model' => $d['model'] ?? $requirement->model,
                    'color' => $d['color'] ?? $requirement->color,
                    'quantity_kg' => $kg,
                    'movement_date' => $d['movement_date'],
                    'reference' => $d['lot_number'] ?? null,
                    'lot_number' => $d['lot_number'] ?? null,
                    'bag_count' => $bags,
                    'additional_kg' => $extra,
                    'evidence_path' => $photoPath,
                    'ocr_text' => $d['ocr_text'] ?? null,
                    'notes' => $d['notes'] ?? null,
                    'user_id' => $request->user()->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'compound.delivery_recorded', 'entity_type' => 'compound_movement', 'entity_id' => $id, 'details' => json_encode(['requirement_id' => $requirement->id, 'kg' => $kg, 'lot_number' => $d['lot_number'] ?? null]), 'created_at' => now(), 'updated_at' => now()]);

                return $id;
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($photoPath);
            throw $e;
        }

        return response()->json(['ok' => true, 'movement_id' => $id, 'quantity_kg' => $kg], 201);
    }

    public function compoundEvidence(Request $request, int $id)
    {
        $movement = DB::table('compound_movements')->where('id', $id)->first();
        if (! $movement || ! $movement->evidence_path || ! Storage::disk('local')->exists($movement->evidence_path)) {
            abort(404);
        }
        if ($request->user()->vendor_id !== null && $request->user()->vendor_id !== $movement->vendor_id) {
            abort(403);
        }

        return response()->file(Storage::disk('local')->path($movement->evidence_path));
    }

    public function exportCompoundPlan(Request $request)
    {
        if (! $this->canOperate($request)) {
            return response()->json(['message' => 'Role tidak memiliki izin ekspor compound.'], 403);
        }
        $status = $request->query('status', 'pending');
        abort_unless(in_array($status, ['pending', 'sent'], true), 422);
        $vendorCode = strtoupper(trim((string) $request->query('vendor', 'ALL')));
        $vendor = null;
        if ($vendorCode !== 'ALL') {
            $vendor = DB::table('vendors')->where('code', $vendorCode)->first();
            abort_unless($vendor, 422, 'Vendor ekspor tidak dikenal.');
        }
        $query = DB::table('compound_requirements')->join('vendors', 'vendors.id', '=', 'compound_requirements.vendor_id')->join('components', 'components.id', '=', 'compound_requirements.component_id')->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'compound_requirements.contract_id')->select('vendors.name as vendor', 'components.code as component', 'subcontract_contracts.contract_code', 'compound_requirements.tooling', 'compound_requirements.formula', 'compound_requirements.model', 'compound_requirements.color', 'compound_requirements.pairs', 'compound_requirements.required_kg', 'compound_requirements.source_row', 'compound_requirements.id')->when($vendor, fn ($q) => $q->where('vendors.id', $vendor->id));
        $rows = $query->orderBy('vendors.name')->orderBy('subcontract_contracts.contract_code')->orderBy('compound_requirements.model')->get();
        $movementRows = DB::table('compound_movements')
            ->whereNotNull('compound_requirement_id')
            ->whereIn('movement_type', ['dispatch', 'return'])
            ->selectRaw("compound_requirement_id, movement_date, SUM(CASE WHEN movement_type='dispatch' THEN quantity_kg ELSE -quantity_kg END) as net_kg")
            ->groupBy('compound_requirement_id', 'movement_date')
            ->orderBy('movement_date')
            ->get();
        $movementByRequirement = [];
        $sentByRequirement = [];
        foreach ($movementRows as $movement) {
            $requirementId = (int) $movement->compound_requirement_id;
            $date = (string) $movement->movement_date;
            $netKg = (float) $movement->net_kg;
            $movementByRequirement[$requirementId][$date] = $netKg;
            $sentByRequirement[$requirementId] = ($sentByRequirement[$requirementId] ?? 0) + $netKg;
        }
        $includedRows = [];
        $dateSet = [];
        foreach ($rows as $row) {
            $sent = (float) ($sentByRequirement[(int) $row->id] ?? 0);
            $remaining = max(0, (float) $row->required_kg - $sent);
            if (($status === 'pending' && $remaining <= 0) || ($status === 'sent' && $sent <= 0)) {
                continue;
            }
            $includedRows[] = $row;
            foreach (array_keys($movementByRequirement[(int) $row->id] ?? []) as $date) {
                $dateSet[$date] = true;
            }
        }
        $movementDates = array_keys($dateSet);
        sort($movementDates);
        $lotsByRequirement = [];
        foreach (DB::table('compound_movements')->whereNotNull('compound_requirement_id')->whereNotNull('lot_number')->where('lot_number', '<>', '')->distinct()->get(['compound_requirement_id', 'lot_number']) as $lot) {
            $lotsByRequirement[(int) $lot->compound_requirement_id][] = $lot->lot_number;
        }
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle($vendorCode === 'ALL' ? 'ALL VENDORS' : $vendorCode);
        $headers = ['TOOLING', 'FORMULA MATERIAL', 'MODEL NAME', 'COLOR', 'QTY (PRS)', 'NEED ACT (KG)', 'OUT WH (KG)', 'BALANCE (KG)', 'CONTRACT', 'LOT NUMBER', 'STATUS MTL', 'VENDOR', 'COMPONENT', 'PRINT ROW'];
        $firstDateColumn = count($headers) + 1;
        foreach ($movementDates as $i => $date) {
            $column = Coordinate::stringFromColumnIndex($firstDateColumn + $i);
            $headers[] = \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(new \DateTimeImmutable($date));
            $sheet->setCellValue($column.'2', (int) (new \DateTimeImmutable($date))->format('W'));
        }
        $lastColumn = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->mergeCells("A1:{$lastColumn}1");
        $sheet->setCellValue('A1', 'PT SHOETOWN FOOTWEAR INDUSTRIAL');
        $sheet->mergeCells('A2:N2');
        $sheet->setCellValue('A2', 'COMPOUND TRACKING · '.($status === 'sent' ? 'SUDAH DIKIRIM' : 'BELUM DIKIRIM').' · '.($vendor->name ?? 'ALL VENDORS'));
        $sheet->fromArray($headers, null, 'A3');
        $line = 4;
        foreach ($includedRows as $row) {
            $sent = (float) ($sentByRequirement[(int) $row->id] ?? 0);
            $remaining = max(0, (float) $row->required_kg - $sent);
            $lots = array_values(array_unique($lotsByRequirement[(int) $row->id] ?? []));
            $values = [$row->tooling, $row->formula, $row->model, $row->color, $row->pairs, $row->required_kg, $sent, $remaining, $row->contract_code, implode(', ', $lots), $remaining > 0 ? 'PENDING' : 'SENT', $row->vendor, $row->component, $row->source_row];
            foreach ($movementDates as $date) {
                $values[] = $movementByRequirement[(int) $row->id][$date] ?? null;
            }
            $sheet->fromArray($values, null, 'A'.$line);
            $line++;
        }
        $lastDataRow = max(3, $line - 1);
        $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '17365D']],
            'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getStyle('A2:N2')->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => '1F3864']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D9E2F3']],
            'alignment' => ['vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
        ]);
        if ($movementDates !== []) {
            $sheet->getStyle(Coordinate::stringFromColumnIndex($firstDateColumn).'2:'.$lastColumn.'2')->applyFromArray([
                'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => '1F3864']],
                'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => 'D9E2F3']],
                'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER],
            ]);
        }
        $sheet->getStyle("A3:{$lastColumn}3")->applyFromArray([
            'font' => ['bold' => true, 'size' => 9, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID, 'startColor' => ['rgb' => '4472C4']],
            'alignment' => ['horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER, 'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sheet->getStyle("A3:{$lastColumn}{$lastDataRow}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN, 'color' => ['rgb' => 'A6A6A6']]],
        ]);
        if ($lastDataRow >= 4) {
            $sheet->getStyle("E4:E{$lastDataRow}")->getNumberFormat()->setFormatCode('#,##0;[Red]-#,##0;"–"');
            $sheet->getStyle("F4:H{$lastDataRow}")->getNumberFormat()->setFormatCode('#,##0.000;[Red]-#,##0.000;"–"');
            if ($movementDates !== []) {
                $sheet->getStyle(Coordinate::stringFromColumnIndex($firstDateColumn).'4:'.$lastColumn.$lastDataRow)->getNumberFormat()->setFormatCode('#,##0.000;[Red]-#,##0.000;"–"');
            }
            for ($rowNumber = 4; $rowNumber <= $lastDataRow; $rowNumber++) {
                if ($rowNumber % 2 === 0) {
                    $sheet->getStyle("A{$rowNumber}:{$lastColumn}{$rowNumber}")->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB('F3F6FA');
                }
            }
            $sheet->getStyle("H4:H{$lastDataRow}")->getFont()->setBold(true);
            $sheet->getStyle("K4:K{$lastDataRow}")->getFont()->getColor()->setRGB('C65911');
        }
        $widths = [14, 17, 27, 22, 12, 15, 15, 15, 16, 22, 15, 17, 12, 10];
        foreach ($widths as $index => $width) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index + 1))->setWidth($width);
        }
        foreach ($movementDates as $i => $_date) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($firstDateColumn + $i))->setWidth(8);
        }
        foreach (range(1, $lastDataRow) as $rowNumber) {
            $sheet->getRowDimension($rowNumber)->setRowHeight($rowNumber === 1 ? 28 : ($rowNumber === 3 ? 38 : 21));
        }
        if ($movementDates !== []) {
            $sheet->getStyle("O3:{$lastColumn}3")->getNumberFormat()->setFormatCode('dd/mm');
        }
        $sheet->setAutoFilter("A3:{$lastColumn}{$lastDataRow}");
        $sheet->freezePane('O4');
        $sheet->setShowGridlines(false);
        $sheet->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(1, 3);
        $sheet->getPageMargins()->setTop(0.35)->setBottom(0.35)->setLeft(0.25)->setRight(0.25);
        $filename = 'Compound_'.$vendorCode.'_'.($status === 'sent' ? 'Sudah_Dikirim' : 'Belum_Dikirim').'_'.now()->format('Ymd_His').'.xlsx';
        $path = tempnam(sys_get_temp_dir(), 'compound-plan-');
        if ($path === false) {
            return response()->json(['message' => 'Hosting gagal menyiapkan file sementara untuk ekspor.'], 500);
        }
        try {
            (new Xlsx($book))->save($path);
        } catch (Throwable $exception) {
            @unlink($path);
            report($exception);

            return response()->json(['message' => 'Hosting gagal membuat file Excel. Periksa PHP Zip dan izin folder sementara.'], 500);
        }

        return response()->download($path, $filename)->deleteFileAfterSend(true);
    }

    public function reference(Request $request)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        $vendorId = $request->user()->vendor_id !== null ? $request->user()->vendor_id : null;
        if ($request->user()->vendor_id !== null && ! $vendorId) {
            return response()->json(['message' => 'Akun vendor belum ditautkan ke master vendor.'], 403);
        }
        $vc = DB::table('vendor_components')->join('vendors', 'vendors.id', '=', 'vendor_components.vendor_id')->join('components', 'components.id', '=', 'vendor_components.component_id')->select('vendors.code as vendor_code', 'vendors.name as vendor', 'components.code as component_code', 'components.name as component')->when($vendorId, fn ($q) => $q->where('vendor_components.vendor_id', $vendorId))->orderBy('vendors.code')->orderBy('components.code')->get();
        $models = $vendorId ? DB::table('orders')->where('vendor_id', $vendorId)->whereNotNull('model')->distinct()->orderBy('model')->pluck('model')->values()->map(fn ($name, $i) => ['id' => $i, 'name' => $name]) : DB::table('product_models')->orderBy('name')->get();
        $colors = $vendorId ? DB::table('orders')->where('vendor_id', $vendorId)->whereNotNull('component_color')->distinct()->orderBy('component_color')->pluck('component_color')->values()->map(fn ($name, $i) => ['id' => $i, 'name' => $name]) : DB::table('catalog_colors')->orderBy('name')->get();
        $components = DB::table('components')->when($vendorId, fn ($q) => $q->whereIn('id', DB::table('vendor_components')->where('vendor_id', $vendorId)->select('component_id')))->orderBy('code')->get();

        return response()->json(['vendors' => DB::table('vendors')->when($vendorId, fn ($q) => $q->where('id', $vendorId))->orderBy('name')->get(), 'components' => $components, 'vendor_components' => $vc, 'models' => $models, 'colors' => $colors, 'compound_formulas' => DB::table('compound_formulas')->where('active', true)->orderBy('formula_code')->get(), 'compound_colors' => DB::table('compound_colors')->where('active', true)->orderBy('name')->get()]);
    }

    public function compoundMasters(Request $request, string $type)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        $table = match ($type) {
            'formulas' => 'compound_formulas','colors' => 'compound_colors',default => null
        };
        if (! $table) {
            return response()->json(['message' => 'Jenis master tidak dikenal.'], 404);
        }
        $query = DB::table($table)->orderBy('active', 'desc')->orderBy($type === 'formulas' ? 'formula_code' : 'name');
        if ($request->user()->vendor_id !== null) {
            $query->where('active', true);
        }

        return response()->json($query->get());
    }

    public function createCompoundMaster(Request $request, string $type)
    {
        if (! in_array($request->user()?->role, ['admin', 'write', 'compound'], true)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        if ($type === 'formulas') {
            $d = $request->validate(['formula_code' => 'required|string|max:100', 'name' => 'nullable|string|max:150', 'notes' => 'nullable|string|max:1000']);
            $code = trim($d['formula_code']);
            $normalized = mb_strtolower($code);
            $existing = DB::table('compound_formulas')->where('normalized_code', $normalized)->first();
            if ($existing && $existing->active) {
                return response()->json(['message' => 'Formula tersebut sudah ada.'], 422);
            }
            if ($existing) {
                if ($request->user()?->role !== 'admin') {
                    return response()->json(['message' => 'Hanya admin dapat mengaktifkan kembali master compound yang diarsipkan.'], 403);
                }
                DB::table('compound_formulas')->where('id', $existing->id)->update(['formula_code' => $code, 'name' => $d['name'] ?? null, 'notes' => $d['notes'] ?? null, 'active' => true, 'updated_at' => now()]);
                $id = $existing->id;
            } else {
                $id = DB::table('compound_formulas')->insertGetId(['formula_code' => $code, 'normalized_code' => $normalized, 'name' => $d['name'] ?? null, 'notes' => $d['notes'] ?? null, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            $entity = 'compound_formula';
            $value = $code;
        } elseif ($type === 'colors') {
            $d = $request->validate(['name' => 'required|string|max:150', 'notes' => 'nullable|string|max:1000']);
            $name = trim($d['name']);
            $normalized = mb_strtolower($name);
            $existing = DB::table('compound_colors')->where('normalized_name', $normalized)->first();
            if ($existing && $existing->active) {
                return response()->json(['message' => 'Warna compound tersebut sudah ada.'], 422);
            }
            if ($existing) {
                if ($request->user()?->role !== 'admin') {
                    return response()->json(['message' => 'Hanya admin dapat mengaktifkan kembali master compound yang diarsipkan.'], 403);
                }
                DB::table('compound_colors')->where('id', $existing->id)->update(['name' => $name, 'notes' => $d['notes'] ?? null, 'active' => true, 'updated_at' => now()]);
                $id = $existing->id;
            } else {
                $id = DB::table('compound_colors')->insertGetId(['name' => $name, 'normalized_name' => $normalized, 'notes' => $d['notes'] ?? null, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            $entity = 'compound_color';
            $value = $name;
        } else {
            return response()->json(['message' => 'Jenis master tidak dikenal.'], 404);
        }
        DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'compound_master.created', 'entity_type' => $entity, 'entity_id' => $id, 'details' => json_encode(['value' => $value]), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true, 'id' => $id], 201);
    }

    public function updateCompoundMaster(Request $request, string $type, int $id)
    {
        if (! in_array($request->user()?->role, ['admin', 'compound'], true)) {
            return response()->json(['message' => 'Hanya admin/Compound Division dapat mengelola master compound.'], 403);
        }
        if ($type === 'formulas') {
            $item = DB::table('compound_formulas')->where('id', $id)->first();
            if (! $item) {
                abort(404);
            }
            $d = $request->validate(['formula_code' => 'required|string|max:100', 'name' => 'nullable|string|max:150', 'notes' => 'nullable|string|max:1000']);
            $code = trim($d['formula_code']);
            $normalized = mb_strtolower($code);
            if (DB::table('compound_formulas')->where('normalized_code', $normalized)->where('id', '!=', $id)->exists()) {
                return response()->json(['message' => 'Kode formula sudah dipakai.'], 422);
            }
            DB::table('compound_formulas')->where('id', $id)->update(['formula_code' => $code, 'normalized_code' => $normalized, 'name' => $d['name'] ?? null, 'notes' => $d['notes'] ?? null, 'updated_at' => now()]);
            $entity = 'compound_formula';
            $value = $code;
        } elseif ($type === 'colors') {
            $item = DB::table('compound_colors')->where('id', $id)->first();
            if (! $item) {
                abort(404);
            }
            $d = $request->validate(['name' => 'required|string|max:150', 'notes' => 'nullable|string|max:1000']);
            $name = trim($d['name']);
            $normalized = mb_strtolower($name);
            if (DB::table('compound_colors')->where('normalized_name', $normalized)->where('id', '!=', $id)->exists()) {
                return response()->json(['message' => 'Nama warna sudah dipakai.'], 422);
            }
            DB::table('compound_colors')->where('id', $id)->update(['name' => $name, 'normalized_name' => $normalized, 'notes' => $d['notes'] ?? null, 'updated_at' => now()]);
            $entity = 'compound_color';
            $value = $name;
        } else {
            return response()->json(['message' => 'Jenis master tidak dikenal.'], 404);
        }
        DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'compound_master.updated', 'entity_type' => $entity, 'entity_id' => $id, 'details' => json_encode(['value' => $value]), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function restoreCompoundMaster(Request $request, string $type, int $id)
    {
        if (! in_array($request->user()?->role, ['admin', 'compound'], true)) {
            return response()->json(['message' => 'Hanya admin/Compound Division dapat mengelola master compound.'], 403);
        }
        $table = match ($type) {
            'formulas' => 'compound_formulas','colors' => 'compound_colors',default => null
        };
        if (! $table) {
            return response()->json(['message' => 'Jenis master tidak dikenal.'], 404);
        }
        $item = DB::table($table)->where('id', $id)->first();
        if (! $item) {
            abort(404);
        }DB::table($table)->where('id', $id)->update(['active' => true, 'updated_at' => now()]);
        DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'compound_master.restored', 'entity_type' => $type === 'formulas' ? 'compound_formula' : 'compound_color', 'entity_id' => $id, 'details' => json_encode(['value' => $type === 'formulas' ? $item->formula_code : $item->name]), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function archiveCompoundMaster(Request $request, string $type, int $id)
    {
        if (! in_array($request->user()?->role, ['admin', 'compound'], true)) {
            return response()->json(['message' => 'Hanya admin/Compound Division dapat mengelola master compound.'], 403);
        }
        $table = match ($type) {
            'formulas' => 'compound_formulas','colors' => 'compound_colors',default => null
        };
        if (! $table) {
            return response()->json(['message' => 'Jenis master tidak dikenal.'], 404);
        }
        $item = DB::table($table)->where('id', $id)->first();
        if (! $item) {
            abort(404);
        }DB::table($table)->where('id', $id)->update(['active' => false, 'updated_at' => now()]);
        DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'compound_master.archived', 'entity_type' => $type === 'formulas' ? 'compound_formula' : 'compound_color', 'entity_id' => $id, 'details' => json_encode(['value' => $type === 'formulas' ? $item->formula_code : $item->name]), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function applyImport(Request $request, int $id)
    {
        if (! $this->canOperate($request)) {
            return response()->json(['message' => 'Role tidak memiliki izin apply import.'], 403);
        }
        $batch = DB::table('import_batches')->where('id', $id)->first();
        if (! $batch || $batch->status !== 'preview') {
            return response()->json(['message' => 'Batch tidak ditemukan atau sudah diproses.'], 404);
        }
        $data = json_decode($batch->preview_data, true);
        $records = $data['records'] ?? [];
        $review = array_filter($records, fn ($r) => ! empty($r['vendor_unresolved']) || ! empty($r['metadata']['_formula_errors']) || ! empty($r['metadata']['_review']) || ! empty($r['_review']) || ! empty($r['_errors']));
        $ready = array_values(array_filter($records, fn ($r) => empty($r['vendor_unresolved']) && empty($r['metadata']['_formula_errors']) && empty($r['metadata']['_review']) && empty($r['_review']) && empty($r['_errors'])));
        if (! count($ready)) {
            return response()->json(['message' => 'Tidak ada baris yang aman untuk diterapkan. Baris yang perlu ditinjau tetap tersimpan dalam preview.', 'review_rows' => count($review)], 422);
        }
        DB::transaction(function () use ($batch, $data, $ready, $request, $review) {
            if ($batch->kind === 'mps') {
                foreach ($ready as $record) {
                    $vendorId = DB::table('vendors')->where('code', $record['vendor_code'])->value('id');
                    $componentId = DB::table('components')->where('code', $record['component_code'])->value('id');
                    if (! $vendorId || ! $componentId) {
                        throw new \RuntimeException('Master vendor/component tidak ditemukan.');
                    }
                    $m = $record['metadata'];
                    $this->rememberCatalog('product_models', $m['model'] ?? null);
                    $this->rememberCatalog('catalog_colors', $m['product_color'] ?? null);
                    $this->rememberCatalog('catalog_colors', $m['component_color'] ?? null);
                    $this->rememberCompoundFormula($m['compound_formula'] ?? null);
                    $contractId = $this->matchContract($vendorId, $componentId, $m['contract_ref'] ?? null);
                    $values = ['vendor_id' => $vendorId, 'contract_id' => $contractId, 'component_id' => $componentId, 'psheet' => $m['psheet'], 'source_sheet' => $record['source_sheet'], 'source_row' => $record['source_row'], 'barcode' => $m['barcode'], 'tooling' => $m['tooling'], 'style_code' => $m['style_code'], 'model' => $m['model'], 'style_name' => $m['style_name'], 'product_color' => $m['product_color'], 'component_color' => $m['component_color'], 'rp_week' => $m['rp_week'], 'psd' => $m['psd'], 'process' => $m['process'], 'compound_formula' => $m['compound_formula'], 'contract_ref' => $m['contract_ref'], 'import_batch_id' => $batch->id, 'active' => true, 'updated_at' => now()];
                    $order = DB::table('orders')->where('component_id', $componentId)->where('psheet', $m['psheet'])->where('source_sheet', $record['source_sheet'])->first();
                    if ($order) {
                        DB::table('orders')->where('id', $order->id)->update($values);
                    } else {
                        $values['created_at'] = now();
                    }
                    $orderId = $order?->id ?? DB::table('orders')->insertGetId($values);
                    $versionId = DB::table('order_versions')->insertGetId(['order_id' => $orderId, 'import_batch_id' => $batch->id, 'source_sheet' => $record['source_sheet'], 'source_row' => $record['source_row'], 'metadata' => json_encode($m, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 'created_at' => now(), 'updated_at' => now()]);
                    foreach ($record['sizes'] as $size) {
                        DB::table('order_version_sizes')->insert(['order_version_id' => $versionId, 'size_code' => $size['size_code'], 'header_aliases' => json_encode($size['header_aliases']), 'original_qty' => $size['original_qty'], 'balance_qty' => $size['balance_qty'], 'balance_state' => $size['balance_state'], 'source_cells' => json_encode(['original' => $size['source_original_cell'], 'balance' => $size['source_balance_cell']]), 'created_at' => now(), 'updated_at' => now()]);
                    }
                    DB::table('order_sizes')->where('order_id', $orderId)->delete();
                    foreach ($record['sizes'] as $size) {
                        DB::table('order_sizes')->insert(['order_id' => $orderId, 'size_code' => $size['size_code'], 'header_aliases' => json_encode($size['header_aliases']), 'original_qty' => $size['original_qty'], 'balance_qty' => $size['balance_qty'], 'balance_state' => $size['balance_state'], 'created_at' => now(), 'updated_at' => now()]);
                    }
                }
            } else {
                foreach ($ready as $record) {
                    $vendorId = DB::table('vendors')->where('code', $record['vendor_code'])->value('id');
                    $componentId = DB::table('components')->where('code', $record['component_code'])->value('id');
                    $this->rememberCatalog('product_models', $record['model'] ?? null);
                    $this->rememberCatalog('catalog_colors', $record['color'] ?? null);
                    $contractId = $this->contractFromWorkbook($batch->file_name, $vendorId, $componentId);
                    $this->rememberCompoundFormula($record['formula'] ?? null);
                    $this->rememberCompoundColor($record['color'] ?? null);
                    $identity = DB::table('compound_requirements')->where('vendor_id', $vendorId)->where('component_id', $componentId)->where('tooling', $record['tooling'])->where('formula', $record['formula'])->where('model', $record['model'])->where('color', $record['color']);
                    $contractId ? $identity->where('contract_id', $contractId) : $identity->whereNull('contract_id');
                    $existingRequirement = $identity->first();
                    $requirementValues = ['import_batch_id' => $batch->id, 'vendor_id' => $vendorId, 'contract_id' => $contractId, 'component_id' => $componentId, 'tooling' => $record['tooling'], 'formula' => $record['formula'], 'model' => $record['model'], 'color' => $record['color'], 'pairs' => $record['pairs'], 'required_kg' => $record['required_kg'], 'source_row' => $record['source_row'], 'calculation_trace' => json_encode($record['calculation_trace'] ?? ['source' => 'PRINT', 'formulas' => $record['_formulas'] ?? []]), 'updated_at' => now()];
                    if ($existingRequirement) {
                        DB::table('compound_requirements')->where('id', $existingRequirement->id)->update($requirementValues);
                    } else {
                        $requirementValues['created_at'] = now();
                        DB::table('compound_requirements')->insert($requirementValues);
                    }
                }
            }
            DB::table('import_batches')->where('id', $batch->id)->update(['status' => count($review) ? 'applied_with_review' : 'applied', 'summary' => json_encode(($data['summary'] ?? []) + ['imported_rows' => count($ready), 'held_for_review' => count($review)]), 'approved_at' => now(), 'updated_at' => now()]);
            DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'import.applied', 'entity_type' => 'import_batch', 'entity_id' => $batch->id, 'details' => json_encode(['kind' => $batch->kind, 'imported_rows' => count($ready), 'held_for_review' => count($review)]), 'created_at' => now(), 'updated_at' => now()]);
        });

        return response()->json(['ok' => true, 'status' => count($review) ? 'applied_with_review' : 'applied', 'rows' => count($ready), 'held_for_review' => count($review)]);
    }

    private function compareMps(array $records): array
    {
        $out = ['new' => 0, 'modified' => 0, 'unchanged' => 0, 'changed_rp_week' => 0, 'changed_psd' => 0, 'original_qty_changed' => 0, 'balance_increased' => 0, 'balance_decreased' => 0, 'newly_fulfilled_sizes' => 0, 'removed_or_missing' => 0];
        $incoming = [];
        foreach ($records as $record) {
            $componentId = DB::table('components')->where('code', $record['component_code'])->value('id');
            $m = $record['metadata'];
            $old = DB::table('orders')->where('component_id', $componentId)->where('psheet', $m['psheet'])->where('source_sheet', $record['source_sheet'])->first();
            if (! $old) {
                $out['new']++;

                continue;
            }
            $incoming[$record['component_code'].'|'.$record['source_sheet'].'|'.$m['psheet']] = true;
            if ($old->rp_week !== $m['rp_week']) {
                $out['changed_rp_week']++;
            }if ($old->psd !== $m['psd']) {
                $out['changed_psd']++;
            }
            $oldSizes = DB::table('order_sizes')->where('order_id', $old->id)->get()->keyBy('size_code');
            $sizeChanged = false;
            foreach ($record['sizes'] as $size) {
                $prev = $oldSizes->get($size['size_code']);
                if (! $prev) {
                    continue;
                }if ($prev->original_qty !== $size['original_qty']) {
                    $out['original_qty_changed']++;
                    $sizeChanged = true;
                }$a = $prev->balance_qty;
                $b = $size['balance_qty'];
                if ($a !== null && $b !== null && $b > $a) {
                    $out['balance_increased']++;
                    $sizeChanged = true;
                }if ($a !== null && $b !== null && $b < $a) {
                    $out['balance_decreased']++;
                    $sizeChanged = true;
                }if ($a !== null && $a > 0 && ($b === null || $b === 0)) {
                    $out['newly_fulfilled_sizes']++;
                }
            }
            $same = $old->model === $m['model'] && $old->component_color === $m['component_color'] && $old->rp_week === $m['rp_week'] && $old->psd === $m['psd'] && ! $sizeChanged;
            $out[$same ? 'unchanged' : 'modified']++;
        }
        $sheets = ['OS', 'ST', 'FB', 'OS Add', 'ST Add', 'FB Add'];
        foreach (DB::table('orders')->join('components', 'components.id', '=', 'orders.component_id')->whereIn('source_sheet', $sheets)->select('components.code as component', 'orders.source_sheet', 'orders.psheet')->get() as $old) {
            if (! isset($incoming[$old->component.'|'.$old->source_sheet.'|'.$old->psheet])) {
                $out['removed_or_missing']++;
            }
        }

        return $out;
    }

    public function movements(Request $request)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }$vendorId = $request->user()->vendor_id !== null ? $request->user()->vendor_id : null;
        if ($request->user()->vendor_id !== null && ! $vendorId) {
            return response()->json(['message' => 'Akun vendor belum ditautkan ke master vendor.'], 403);
        }
        if ($request->user()->vendor_id === null && $request->filled('vendor_code')) {
            $vendorId = DB::table('vendors')->where('code', $request->string('vendor_code')->toString())->value('id');
            if (! $vendorId) {
                return response()->json(['message' => 'Vendor tidak ditemukan.'], 422);
            }
        }
        $rows = DB::table('compound_movements')->join('vendors', 'vendors.id', '=', 'compound_movements.vendor_id')->join('components', 'components.id', '=', 'compound_movements.component_id')->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'compound_movements.contract_id')->select('compound_movements.*', 'vendors.name as vendor', 'components.code as component', 'subcontract_contracts.contract_code')->when($vendorId, fn ($q) => $q->where('compound_movements.vendor_id', $vendorId))->orderByDesc('movement_date')->orderByDesc('id')->paginate(30);
        $summary = DB::table('compound_movements')->join('vendors', 'vendors.id', '=', 'compound_movements.vendor_id')->join('components', 'components.id', '=', 'compound_movements.component_id')->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'compound_movements.contract_id')->selectRaw("vendors.name as vendor, components.code as component, subcontract_contracts.contract_code as contract, tooling, formula, model, color, SUM(CASE WHEN movement_type='dispatch' THEN quantity_kg ELSE 0 END) as dispatched_kg, SUM(CASE WHEN movement_type='receipt' THEN quantity_kg ELSE 0 END) as received_kg, SUM(CASE WHEN movement_type='return' THEN quantity_kg ELSE 0 END) as returned_kg")->when($vendorId, fn ($q) => $q->where('compound_movements.vendor_id', $vendorId))->groupBy('vendors.name', 'components.code', 'subcontract_contracts.contract_code', 'tooling', 'formula', 'model', 'color')->get();

        return response()->json(['movements' => $rows, 'balances' => $summary]);
    }

    public function recordMovement(Request $request)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Role tidak memiliki izin mencatat pergerakan.'], 403);
        }
        $d = $request->validate(['vendor_code' => 'required|exists:vendors,code', 'component_code' => 'required|exists:components,code', 'contract_id' => 'nullable|integer|exists:subcontract_contracts,id', 'movement_type' => 'required|in:dispatch,receipt,return', 'tooling' => 'nullable|string|max:100', 'formula' => 'nullable|string|max:100', 'model' => 'nullable|string|max:200', 'color' => 'nullable|string|max:200', 'quantity_kg' => 'required|numeric|gt:0|max:999999', 'movement_date' => 'required|date', 'reference' => 'nullable|string|max:150', 'notes' => 'nullable|string|max:2000']);
        $vendor = DB::table('vendors')->where('code', $d['vendor_code'])->value('id');
        $component = DB::table('components')->where('code', $d['component_code'])->value('id');
        unset($d['vendor_code'],$d['component_code']);
        if ($request->user()->vendor_id !== null && ($request->user()->vendor_id !== $vendor || $d['movement_type'] !== 'return')) {
            return response()->json(['message' => 'Akun vendor hanya dapat mencatat pengembalian compound miliknya.'], 403);
        }
        if (! DB::table('vendor_components')->where('vendor_id', $vendor)->where('component_id', $component)->exists()) {
            return response()->json(['message' => 'Vendor tidak menangani component yang dipilih.'], 422);
        }
        if (! empty($d['contract_id']) && ! DB::table('subcontract_contracts')->where('id', $d['contract_id'])->where('vendor_id', $vendor)->where('component_id', $component)->exists()) {
            return response()->json(['message' => 'Kontrak tidak cocok dengan vendor/component.'], 422);
        }
        if (! empty($d['formula']) && ! DB::table('compound_formulas')->where('normalized_code', mb_strtolower(trim($d['formula'])))->where('active', true)->exists()) {
            return response()->json(['message' => 'Formula belum ada di master data compound.'], 422);
        }
        if (! empty($d['color']) && ! DB::table('compound_colors')->where('normalized_name', mb_strtolower(trim($d['color'])))->where('active', true)->exists()) {
            return response()->json(['message' => 'Warna belum ada di master data compound.'], 422);
        }
        $id = DB::transaction(function () use ($d, $vendor, $component, $request) {
            if ($d['movement_type'] !== 'dispatch') {
                $base = DB::table('compound_movements')->where('vendor_id', $vendor)->where('component_id', $component)->where('contract_id', $d['contract_id'] ?? null)->where('tooling', $d['tooling'] ?? null)->where('formula', $d['formula'] ?? null)->where('model', $d['model'] ?? null)->where('color', $d['color'] ?? null);
                $totals = (clone $base)->selectRaw("SUM(CASE WHEN movement_type='dispatch' THEN quantity_kg ELSE 0 END) as dispatched, SUM(CASE WHEN movement_type='receipt' THEN quantity_kg ELSE 0 END) as received, SUM(CASE WHEN movement_type='return' THEN quantity_kg ELSE 0 END) as returned")->first();
                $capacity = $d['movement_type'] === 'receipt' ? (float) $totals->dispatched - (float) $totals->received : (float) $totals->received - (float) $totals->returned;
                if ((float) $d['quantity_kg'] > $capacity + 0.0001) {
                    throw ValidationException::withMessages(['quantity_kg' => 'Kuantitas melebihi saldo yang sudah dikirim/diterima untuk compound ini.']);
                }
            }
            $id = DB::table('compound_movements')->insertGetId($d + ['vendor_id' => $vendor, 'component_id' => $component, 'user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'compound.movement_recorded', 'entity_type' => 'compound_movement', 'entity_id' => $id, 'details' => json_encode(['movement_type' => $d['movement_type'], 'quantity_kg' => $d['quantity_kg'], 'vendor_id' => $vendor, 'component_id' => $component]), 'created_at' => now(), 'updated_at' => now()]);

            return $id;
        });

        return response()->json(['ok' => true, 'movement_id' => $id], 201);
    }

    public function updateCompoundMovement(Request $request, int $id)
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['message' => 'Hanya admin dapat mengubah transaksi pengiriman compound.'], 403);
        }

        $movement = DB::table('compound_movements')->where('id', $id)->where('movement_type', 'dispatch')->first();
        if (! $movement) {
            return response()->json(['message' => 'Transaksi pengiriman tidak ditemukan.'], 404);
        }

        $data = $request->validate([
            'movement_date' => 'required|date',
            'tooling' => 'nullable|string|max:100',
            'formula' => 'nullable|string|max:100',
            'model' => 'nullable|string|max:200',
            'color' => 'nullable|string|max:200',
            'quantity_kg' => 'required|numeric|gt:0|max:999999',
            'bag_count' => 'nullable|integer|min:0|max:99999',
            'additional_kg' => 'nullable|numeric|min:0|max:999999',
            'lot_number' => 'nullable|string|max:120',
            'notes' => 'nullable|string|max:2000',
        ]);

        if (($data['formula'] ?? null) !== $movement->formula && ! empty($data['formula']) && ! DB::table('compound_formulas')->where('normalized_code', mb_strtolower(trim($data['formula'])))->where('active', true)->exists()) {
            throw ValidationException::withMessages(['formula' => 'Formula belum ada di master data compound.']);
        }
        if (($data['color'] ?? null) !== $movement->color && ! empty($data['color']) && ! DB::table('compound_colors')->where('normalized_name', mb_strtolower(trim($data['color'])))->where('active', true)->exists()) {
            throw ValidationException::withMessages(['color' => 'Warna belum ada di master data compound.']);
        }

        $quantity = (float) $data['quantity_kg'];
        $bagCount = array_key_exists('bag_count', $data) ? $data['bag_count'] : $movement->bag_count;
        $additionalKg = (float) ($data['additional_kg'] ?? $movement->additional_kg ?? 0);
        if ($bagCount !== null) {
            $quantity = ((int) $bagCount * 25) + $additionalKg;
        }
        if ($quantity <= 0) {
            throw ValidationException::withMessages(['quantity_kg' => 'Jumlah pengiriman harus lebih dari 0 kg.']);
        }

        $identity = [
            'tooling' => $data['tooling'] ?? null,
            'formula' => $data['formula'] ?? null,
            'model' => $data['model'] ?? null,
            'color' => $data['color'] ?? null,
        ];
        $identityChanged = false;
        foreach ($identity as $column => $value) {
            if (($movement->{$column} ?? null) !== $value) {
                $identityChanged = true;
                break;
            }
        }

        $requirementId = $movement->compound_requirement_id;
        if ($identityChanged) {
            $requirementQuery = DB::table('compound_requirements')
                ->where('vendor_id', $movement->vendor_id)
                ->where('component_id', $movement->component_id)
                ->where('contract_id', $movement->contract_id);
            foreach ($identity as $column => $value) {
                $requirementQuery->where($column, $value);
            }
            $requirementId = $requirementQuery->value('id');
            if ($movement->compound_requirement_id !== null && $requirementId === null) {
                throw ValidationException::withMessages(['model' => 'Perubahan tooling/formula/model/warna harus cocok dengan baris kebutuhan compound.']);
            }
        }

        if ($requirementId !== null) {
            $requirement = DB::table('compound_requirements')->where('id', $requirementId)->first();
            $sentByOtherMovements = (float) DB::table('compound_movements')
                ->where('compound_requirement_id', $requirementId)
                ->where('id', '!=', $id)
                ->selectRaw("COALESCE(SUM(CASE WHEN movement_type='dispatch' THEN quantity_kg WHEN movement_type='return' THEN -quantity_kg ELSE 0 END), 0) as amount")
                ->value('amount');
            $remainingForThisMovement = max(0, (float) $requirement->required_kg - $sentByOtherMovements);
            if ($quantity > $remainingForThisMovement + 0.0001) {
                throw ValidationException::withMessages(['quantity_kg' => 'Jumlah pengiriman melebihi sisa kebutuhan '.number_format($remainingForThisMovement, 3).' kg.']);
            }
        }

        DB::transaction(function () use ($data, $identity, $movement, $id, $requirementId, $quantity, $bagCount, $additionalKg, $request): void {
            DB::table('compound_movements')->where('id', $id)->update([
                ...$identity,
                'compound_requirement_id' => $requirementId,
                'quantity_kg' => $quantity,
                'movement_date' => $data['movement_date'],
                'bag_count' => $bagCount,
                'additional_kg' => $additionalKg,
                'reference' => $data['lot_number'] ?? null,
                'lot_number' => $data['lot_number'] ?? null,
                'notes' => $data['notes'] ?? null,
                'updated_at' => now(),
            ]);
            DB::table('audit_logs')->insert([
                'user_id' => $request->user()->id,
                'action' => 'compound.delivery_updated',
                'entity_type' => 'compound_movement',
                'entity_id' => $id,
                'details' => json_encode(['before' => ['quantity_kg' => $movement->quantity_kg, 'movement_date' => $movement->movement_date], 'after' => ['quantity_kg' => $quantity, 'movement_date' => $data['movement_date']]]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json(['ok' => true, 'quantity_kg' => $quantity]);
    }

    public function deleteCompoundMovement(Request $request, int $id)
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['message' => 'Hanya admin dapat menghapus transaksi pengiriman compound.'], 403);
        }

        $movement = DB::table('compound_movements')->where('id', $id)->where('movement_type', 'dispatch')->first();
        if (! $movement) {
            return response()->json(['message' => 'Transaksi pengiriman tidak ditemukan.'], 404);
        }

        DB::transaction(function () use ($movement, $id, $request): void {
            DB::table('audit_logs')->insert([
                'user_id' => $request->user()->id,
                'action' => 'compound.delivery_deleted',
                'entity_type' => 'compound_movement',
                'entity_id' => $id,
                'details' => json_encode(['quantity_kg' => $movement->quantity_kg, 'movement_date' => $movement->movement_date, 'lot_number' => $movement->lot_number]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('compound_movements')->where('id', $id)->delete();
        });

        if ($movement->evidence_path) {
            Storage::disk('local')->delete($movement->evidence_path);
        }

        return response()->json(['ok' => true]);
    }

    public function contracts(Request $request)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }if ($request->user()->vendor_id !== null && ! $request->user()->vendor_id) {
            return response()->json(['message' => 'Akun vendor belum ditautkan ke master vendor.'], 403);
        }
        $q = DB::table('subcontract_contracts')->join('vendors', 'vendors.id', '=', 'subcontract_contracts.vendor_id')->join('components', 'components.id', '=', 'subcontract_contracts.component_id')->select('subcontract_contracts.*', 'vendors.code as vendor_code', 'vendors.name as vendor', 'components.code as component');
        if ($request->user()->vendor_id !== null) {
            $q->where('subcontract_contracts.vendor_id', $request->user()->vendor_id);
        }

        return response()->json($q->orderBy('vendors.name')->orderByDesc('contract_number')->get());
    }

    public function createContract(Request $request)
    {
        if (! in_array($request->user()?->role, ['admin', 'write'], true)) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        $d = $request->validate(['vendor_code' => 'required|exists:vendors,code', 'component_code' => 'required|exists:components,code', 'contract_code' => 'required|string|max:60', 'contract_number' => 'nullable|integer|min:1', 'contract_year' => 'nullable|integer|min:2000|max:2100', 'source_reference' => 'nullable|string|max:120']);
        $vendor = DB::table('vendors')->where('code', $d['vendor_code'])->value('id');
        $component = DB::table('components')->where('code', $d['component_code'])->value('id');
        if (! DB::table('vendor_components')->where('vendor_id', $vendor)->where('component_id', $component)->exists()) {
            return response()->json(['message' => 'Vendor tidak memiliki komponen tersebut.'], 422);
        }
        if (DB::table('subcontract_contracts')->where('vendor_id', $vendor)->where('contract_code', trim($d['contract_code']))->exists()) {
            return response()->json(['message' => 'Kode kontrak sudah digunakan oleh vendor ini.'], 422);
        }
        $id = DB::table('subcontract_contracts')->insertGetId(['vendor_id' => $vendor, 'component_id' => $component, 'contract_code' => trim($d['contract_code']), 'contract_number' => $d['contract_number'] ?? null, 'contract_year' => $d['contract_year'] ?? null, 'source_reference' => $d['source_reference'] ?? $d['contract_code'], 'created_at' => now(), 'updated_at' => now()]);
        DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'contract.created', 'entity_type' => 'subcontract_contract', 'entity_id' => $id, 'details' => json_encode(['contract_code' => $d['contract_code'], 'vendor_id' => $vendor, 'component_id' => $component]), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(DB::table('subcontract_contracts')->find($id), 201);
    }

    public function updateContract(Request $request, int $id)
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['message' => 'Hanya admin dapat mengubah master kontrak.'], 403);
        }
        $contract = DB::table('subcontract_contracts')->find($id);
        if (! $contract) {
            return response()->json(['message' => 'Kontrak tidak ditemukan.'], 404);
        }
        $d = $request->validate(['vendor_code' => 'required|exists:vendors,code', 'component_code' => 'required|exists:components,code', 'contract_code' => 'required|string|max:60', 'contract_number' => 'nullable|integer|min:1', 'contract_year' => 'nullable|integer|min:2000|max:2100', 'source_reference' => 'nullable|string|max:120']);
        $vendor = DB::table('vendors')->where('code', $d['vendor_code'])->value('id');
        $component = DB::table('components')->where('code', $d['component_code'])->value('id');
        if (! DB::table('vendor_components')->where('vendor_id', $vendor)->where('component_id', $component)->exists()) {
            return response()->json(['message' => 'Vendor tidak memiliki komponen tersebut.'], 422);
        }
        if (DB::table('subcontract_contracts')->where('vendor_id', $vendor)->where('contract_code', trim($d['contract_code']))->where('id', '!=', $id)->exists()) {
            return response()->json(['message' => 'Kode kontrak sudah digunakan oleh vendor ini.'], 422);
        }
        DB::table('subcontract_contracts')->where('id', $id)->update(['vendor_id' => $vendor, 'component_id' => $component, 'contract_code' => trim($d['contract_code']), 'contract_number' => $d['contract_number'] ?? null, 'contract_year' => $d['contract_year'] ?? null, 'source_reference' => $d['source_reference'] ?? null, 'updated_at' => now()]);
        DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'contract.updated', 'entity_type' => 'subcontract_contract', 'entity_id' => $id, 'details' => json_encode(['contract_code' => $d['contract_code'], 'vendor_id' => $vendor, 'component_id' => $component]), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(DB::table('subcontract_contracts')->find($id));
    }

    public function users(Request $request)
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['message' => 'Hanya admin dapat mengelola akun.'], 403);
        }

        return response()->json(DB::table('users')->leftJoin('vendors', 'vendors.id', '=', 'users.vendor_id')->select('users.id', 'users.name', 'users.email', 'users.role', 'users.is_active', 'users.vendor_id', 'vendors.code as vendor_code', 'vendors.name as vendor')->orderBy('users.name')->get());
    }

    public function createUser(Request $request)
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['message' => 'Hanya admin dapat membuat akun.'], 403);
        }
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        $d = $request->validate(['name' => 'required|string|max:150', 'email' => 'required|email|max:190|unique:users,email', 'password' => 'required|string|min:10|max:100', 'role' => 'required|in:admin,write,read,vendor', 'vendor_id' => 'required_if:role,vendor|nullable|integer|exists:vendors,id']);
        $vendorId = $d['role'] === 'vendor' ? (int) $d['vendor_id'] : null;
        $id = DB::table('users')->insertGetId(['name' => $d['name'], 'email' => mb_strtolower(trim($d['email'])), 'password' => Hash::make($d['password']), 'role' => $d['role'], 'vendor_id' => $vendorId, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'user.created', 'entity_type' => 'user', 'entity_id' => $id, 'details' => json_encode(['email' => $d['email'], 'role' => $d['role'], 'vendor_id' => $vendorId]), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true, 'id' => $id], 201);
    }

    public function updateUserRole(Request $request, int $id)
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['message' => 'Hanya admin dapat mengubah peran akun.'], 403);
        }
        $data = $request->validate(['role' => 'required|in:admin,write,read,vendor', 'vendor_id' => 'required_if:role,vendor|nullable|integer|exists:vendors,id']);
        $target = User::findOrFail($id);
        if ($target->role === 'admin' && $data['role'] !== 'admin' && User::where('role', 'admin')->count() <= 1) {
            return response()->json(['message' => 'Admin terakhir tidak dapat diturunkan perannya.'], 422);
        }
        $vendorId = $data['role'] === 'vendor' ? (int) $data['vendor_id'] : null;
        $target->forceFill(['role' => $data['role'], 'is_active' => true, 'vendor_id' => $vendorId])->save();
        DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'user.role_updated', 'entity_type' => 'user', 'entity_id' => $id, 'details' => json_encode(['role' => $data['role'], 'vendor_id' => $vendorId]), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function resetUserPassword(Request $request, int $id)
    {
        if ($request->user()?->role !== 'admin') {
            return response()->json(['message' => 'Hanya admin dapat mengatur ulang kata sandi.'], 403);
        }
        $data = $request->validate(['password' => 'required|string|min:10|max:100']);
        $target = User::findOrFail($id);
        $target->forceFill(['password' => Hash::make($data['password'])])->save();
        $target->tokens()->delete();
        DB::table('login_attempts')->where('email', mb_strtolower($target->email))->delete();
        DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'user.password_reset', 'entity_type' => 'user', 'entity_id' => $id, 'details' => json_encode(['unlocked' => true]), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true, 'message' => 'Kata sandi diatur ulang dan akun dibuka.']);
    }

    public function production(Request $request)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        $q = DB::table('vendor_production_records')->join('vendors', 'vendors.id', '=', 'vendor_production_records.vendor_id')->join('components', 'components.id', '=', 'vendor_production_records.component_id')->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'vendor_production_records.contract_id')->select('vendor_production_records.*', 'vendors.code as vendor_code', 'vendors.name as vendor', 'components.code as component', 'subcontract_contracts.contract_code');
        if ($request->user()->vendor_id !== null) {
            $q->where('vendor_production_records.vendor_id', $request->user()->vendor_id);
        }

        return response()->json(['data' => $q->orderBy('vendor_production_records.line_number')->get()]);
    }

    public function productionOptions(Request $request)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }

        $options = DB::table('compound_movements')
            ->join('vendors', 'vendors.id', '=', 'compound_movements.vendor_id')
            ->join('components', 'components.id', '=', 'compound_movements.component_id')
            ->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'compound_movements.contract_id')
            ->where('compound_movements.movement_type', 'dispatch')
            ->select('vendors.code as vendor_code', 'components.code as component_code', 'compound_movements.contract_id', 'subcontract_contracts.contract_code', 'compound_movements.tooling', 'compound_movements.model', 'compound_movements.color')
            ->when($request->user()->vendor_id !== null, fn ($query) => $query->where('compound_movements.vendor_id', $request->user()->vendor_id))
            ->distinct()
            ->orderBy('vendors.code')->orderBy('components.code')->orderBy('subcontract_contracts.contract_code')->orderBy('compound_movements.tooling')->orderBy('compound_movements.color')
            ->get();

        return response()->json($options);
    }

    public function saveProduction(Request $request)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        $d = $request->validate(['id' => 'nullable|integer|exists:vendor_production_records,id', 'line_number' => 'required|integer|min:1|max:999', 'vendor_code' => 'required|exists:vendors,code', 'component_code' => 'required|exists:components,code', 'contract_id' => 'nullable|integer|exists:subcontract_contracts,id', 'model' => 'required|string|max:200', 'tooling' => 'nullable|string|max:100', 'color' => 'required|string|max:200', 'status' => 'required|in:Waiting,Preparing,Production,Completed,Hold', 'planned_quantity' => 'nullable|integer|min:0', 'actual_quantity' => 'nullable|integer|min:0', 'production_start_date' => 'nullable|date', 'expected_completion_date' => 'nullable|date', 'notes' => 'nullable|string|max:2000']);
        $vendor = DB::table('vendors')->where('code', $d['vendor_code'])->value('id');
        $component = DB::table('components')->where('code', $d['component_code'])->value('id');
        if ($request->user()->vendor_id !== null && $request->user()->vendor_id !== $vendor) {
            return response()->json(['message' => 'Akun vendor hanya dapat mengubah data miliknya.'], 403);
        }
        if (! DB::table('vendor_components')->where('vendor_id', $vendor)->where('component_id', $component)->exists()) {
            return response()->json(['message' => 'Vendor tidak menangani component yang dipilih.'], 422);
        }
        if (! empty($d['contract_id']) && ! DB::table('subcontract_contracts')->where('id', $d['contract_id'])->where('vendor_id', $vendor)->where('component_id', $component)->exists()) {
            return response()->json(['message' => 'Kontrak tidak cocok dengan vendor/component.'], 422);
        }
        $sentCompound = DB::table('compound_movements')->where('vendor_id', $vendor)->where('component_id', $component)->where('contract_id', $d['contract_id'] ?? null)->where('movement_type', 'dispatch')->where('model', $d['model'])->where('color', $d['color'])->where('tooling', $d['tooling'] ?? null)->exists();
        if (! $sentCompound) {
            return response()->json(['message' => 'Tooling, model, dan warna harus berasal dari compound yang sudah dikirim untuk vendor, component, dan KK ini.'], 422);
        }
        $old = empty($d['id']) ? null : DB::table('vendor_production_records')->where('id', $d['id'])->first();
        if ($old && $old->vendor_id !== $vendor) {
            return response()->json(['message' => 'Vendor pada production line tidak dapat diubah.'], 422);
        }
        if (! $old && DB::table('vendor_production_records')->where('vendor_id', $vendor)->where('line_number', $d['line_number'])->exists()) {
            return response()->json(['message' => 'Line tersebut sudah ada. Perbarui record line yang sudah tersedia.'], 422);
        }
        $payload = ['vendor_id' => $vendor, 'component_id' => $component, 'line_number' => $d['line_number'], 'contract_id' => $d['contract_id'] ?? null, 'model' => $d['model'], 'tooling' => $d['tooling'] ?? null, 'color' => $d['color'], 'status' => $d['status'], 'planned_quantity' => $d['planned_quantity'] ?? null, 'actual_quantity' => $d['actual_quantity'] ?? null, 'production_start_date' => $d['production_start_date'] ?? null, 'expected_completion_date' => $d['expected_completion_date'] ?? null, 'notes' => $d['notes'] ?? null, 'updated_by' => $request->user()->id, 'updated_at' => now()];
        $id = DB::transaction(function () use ($payload, $old, $request) {
            if ($old) {
                DB::table('vendor_production_records')->where('id', $old->id)->update($payload);
            } else {
                $payload['created_at'] = now();
                $id = DB::table('vendor_production_records')->insertGetId($payload);
                $old = (object) ['id' => $id, 'status' => null];
            }
            DB::table('vendor_production_history')->insert(['production_record_id' => $old->id, 'old_status' => $old->status, 'new_status' => $payload['status'], 'actual_quantity' => $payload['actual_quantity'], 'notes' => $payload['notes'], 'user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'production.updated', 'entity_type' => 'vendor_production_record', 'entity_id' => $old->id, 'details' => json_encode(['old_status' => $old->status, 'new_status' => $payload['status']]), 'created_at' => now(), 'updated_at' => now()]);

            return $old->id;
        });

        return response()->json(['ok' => true, 'id' => $id], $old ? 200 : 201);
    }

    public function productionPlans(Request $request)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        $q = DB::table('vendor_daily_plans')->join('vendors', 'vendors.id', '=', 'vendor_daily_plans.vendor_id')->join('components', 'components.id', '=', 'vendor_daily_plans.component_id')->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'vendor_daily_plans.contract_id')->leftJoin('production_priorities', 'production_priorities.plan_id', '=', 'vendor_daily_plans.id')->select('vendor_daily_plans.*', 'vendors.code as vendor_code', 'vendors.name as vendor', 'components.code as component', 'subcontract_contracts.contract_code', 'production_priorities.original_priority', 'production_priorities.assigned_priority', 'production_priorities.reason as priority_reason', 'production_priorities.vendor_response')->orderBy('plan_date')->orderByDesc('priority');
        if ($request->user()->vendor_id !== null) {
            $q->where('vendor_daily_plans.vendor_id', $request->user()->vendor_id);
        }if ($request->filled('from')) {
            $q->whereDate('plan_date', '>=', $request->query('from'));
        }if ($request->filled('to')) {
            $q->whereDate('plan_date', '<=', $request->query('to'));
        }

        return response()->json($q->paginate(50));
    }

    public function saveProductionPlan(Request $request)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        $d = $request->validate(['vendor_code' => 'required|exists:vendors,code', 'component_code' => 'required|exists:components,code', 'contract_id' => 'nullable|integer|exists:subcontract_contracts,id', 'model' => 'required|string|max:200', 'color' => 'required|string|max:200', 'plan_date' => 'required|date', 'plan_type' => 'required|in:today,tomorrow', 'planned_quantity' => 'nullable|integer|min:0', 'priority' => 'required|in:Critical,High,Normal,Low', 'status' => 'required|in:Planned,In progress,Done,Hold', 'activity' => 'nullable|string|max:1000', 'notes' => 'nullable|string|max:2000']);
        $vendor = DB::table('vendors')->where('code', $d['vendor_code'])->value('id');
        $component = DB::table('components')->where('code', $d['component_code'])->value('id');
        if ($request->user()->vendor_id !== null && $request->user()->vendor_id !== $vendor) {
            return response()->json(['message' => 'Akun vendor hanya dapat mengubah data miliknya.'], 403);
        }
        if (! DB::table('vendor_components')->where('vendor_id', $vendor)->where('component_id', $component)->exists()) {
            return response()->json(['message' => 'Vendor tidak menangani component yang dipilih.'], 422);
        }
        if (! empty($d['contract_id']) && ! DB::table('subcontract_contracts')->where('id', $d['contract_id'])->where('vendor_id', $vendor)->where('component_id', $component)->exists()) {
            return response()->json(['message' => 'Kontrak tidak cocok dengan vendor/component.'], 422);
        }
        $id = DB::table('vendor_daily_plans')->insertGetId(['vendor_id' => $vendor, 'component_id' => $component, 'contract_id' => $d['contract_id'] ?? null, 'model' => $d['model'], 'color' => $d['color'], 'plan_date' => $d['plan_date'], 'plan_type' => $d['plan_type'], 'planned_quantity' => $d['planned_quantity'] ?? null, 'priority' => $request->user()->vendor_id !== null ? 'Normal' : $d['priority'], 'status' => $d['status'], 'activity' => $d['activity'] ?? null, 'notes' => $d['notes'] ?? null, 'created_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true, 'id' => $id], 201);
    }

    public function assignPriority(Request $request, int $id)
    {
        if (! in_array($request->user()?->role, ['admin', 'planner'], true)) {
            return response()->json(['message' => 'Hanya IP Planner atau admin dapat mengubah prioritas.'], 403);
        }
        $d = $request->validate(['priority' => 'required|in:Critical,High,Normal,Low', 'reason' => 'required|string|max:2000']);
        $plan = DB::table('vendor_daily_plans')->find($id);
        if (! $plan) {
            abort(404);
        }
        DB::table('production_priorities')->insert(['plan_id' => $id, 'original_priority' => $plan->priority, 'assigned_priority' => $d['priority'], 'reason' => $d['reason'], 'assigned_by' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('audit_logs')->insert(['user_id' => $request->user()->id, 'action' => 'production.priority_assigned', 'entity_type' => 'vendor_daily_plan', 'entity_id' => $id, 'details' => json_encode($d), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function respondPriority(Request $request, int $id)
    {
        $d = $request->validate(['response' => 'required|string|max:2000']);
        $plan = DB::table('vendor_daily_plans')->find($id);
        if (! $plan) {
            abort(404);
        }
        if (! in_array($request->user()->role, ['admin', 'planner', 'compound', 'warehouse', 'vendor'], true)) {
            return response()->json(['message' => 'Akun tidak memiliki izin memberi respons.'], 403);
        }
        if ($request->user()->vendor_id !== null && $request->user()->vendor_id !== $plan->vendor_id) {
            return response()->json(['message' => 'Data vendor lain tidak dapat diakses.'], 403);
        }if ($request->user()->vendor_id !== null && ! $request->user()->vendor_id) {
            return response()->json(['message' => 'Akun vendor belum ditautkan ke master vendor.'], 403);
        }
        $priority = DB::table('production_priorities')->where('plan_id', $id)->latest('id')->first();
        if (! $priority) {
            return response()->json(['message' => 'Belum ada intervensi prioritas.'], 404);
        }
        DB::table('production_priorities')->where('id', $priority->id)->update(['vendor_response' => $d['response'], 'responded_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true]);
    }

    public function planning(Request $request)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        $requirementTotals = DB::table('compound_requirements')->whereNotNull('contract_id')->select('contract_id', 'vendor_id', 'component_id', 'model', 'color', DB::raw('SUM(required_kg) as required_kg'))->groupBy('contract_id', 'vendor_id', 'component_id', 'model', 'color')->get()->keyBy(fn ($x) => $x->contract_id.'|'.$x->vendor_id.'|'.$x->component_id.'|'.$x->model.'|'.$x->color);
        $movementTotals = DB::table('compound_movements')->whereNotNull('contract_id')->select('contract_id', 'vendor_id', 'component_id', 'model', 'color', DB::raw("SUM(CASE WHEN movement_type='dispatch' THEN quantity_kg ELSE 0 END) as dispatched"), DB::raw("SUM(CASE WHEN movement_type='receipt' THEN quantity_kg ELSE 0 END) as received"), DB::raw("SUM(CASE WHEN movement_type='return' THEN quantity_kg ELSE 0 END) as returned"))->groupBy('contract_id', 'vendor_id', 'component_id', 'model', 'color')->get()->keyBy(fn ($x) => $x->contract_id.'|'.$x->vendor_id.'|'.$x->component_id.'|'.$x->model.'|'.$x->color);
        $orderQuantities = DB::table('order_sizes')->select('order_id', DB::raw('SUM(original_qty) as original_pairs'), DB::raw('SUM(balance_qty) as balance_pairs'))->groupBy('order_id')->get()->keyBy('order_id');
        $rows = DB::table('orders')->join('vendors', 'vendors.id', '=', 'orders.vendor_id')->join('components', 'components.id', '=', 'orders.component_id')->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'orders.contract_id')->where('orders.active', true)->when($request->user()->vendor_id !== null, fn ($q) => $q->where('orders.vendor_id', $request->user()->vendor_id))->select('orders.id', 'orders.vendor_id', 'orders.component_id', 'orders.contract_id', 'orders.psheet', 'orders.model', 'orders.component_color as color', 'orders.product_color', 'orders.rp_week', 'orders.psd', 'orders.contract_ref', 'subcontract_contracts.contract_code', 'vendors.code as vendor_code', 'vendors.name as vendor', 'components.code as component')->get()->map(function ($o) use ($requirementTotals, $movementTotals, $orderQuantities) {
            $qty = $orderQuantities->get($o->id);
            $o->original_pairs = (int) ($qty->original_pairs ?? 0);
            $o->balance_pairs = (int) ($qty->balance_pairs ?? 0);
            $o->status = $o->balance_pairs > 0 ? 'Outstanding' : 'No balance';
            $o->psd_bucket = $this->deadlineBucket($o->psd, $o->balance_pairs);
            $key = $o->contract_id.'|'.$o->vendor_id.'|'.$o->component_id.'|'.$o->model.'|'.$o->color;
            $required = $requirementTotals->get($key);
            $moves = $movementTotals->get($key);
            $net = $moves ? (float) $moves->received - (float) $moves->returned : 0;
            $o->compound_required_kg = $required ? (float) $required->required_kg : null;
            $o->compound_received_net_kg = $net;
            $o->compound_dispatched_kg = $moves ? (float) $moves->dispatched : 0;
            $o->compound_readiness = ! $o->contract_id ? 'Contract unmapped' : (! $required ? 'No PRINT contract match' : ($net >= (float) $required->required_kg ? 'Received to requirement' : ($moves && $moves->dispatched > 0 ? 'In transit / partial' : 'Not received')));

            return $o;
        });
        $plans = DB::table('vendor_daily_plans')->join('vendors', 'vendors.id', '=', 'vendor_daily_plans.vendor_id')->select('vendor_daily_plans.*', 'vendors.code as vendor_code', 'vendors.name as vendor')->whereDate('plan_date', '>=', now()->toDateString())->when($request->user()->vendor_id !== null, fn ($q) => $q->where('vendor_daily_plans.vendor_id', $request->user()->vendor_id))->orderBy('plan_date')->get();

        return response()->json(['orders' => $rows, 'plans' => $plans, 'alerts' => ['overdue' => $rows->where('psd_bucket', 'Overdue')->count(), 'due_today' => $rows->where('psd_bucket', 'Due today')->count(), 'due_7_days' => $rows->whereIn('psd_bucket', ['Due tomorrow', 'Due within 3 days', 'Due within 7 days'])->count(), 'without_contract' => $rows->whereNull('contract_code')->count()]]);
    }

    public function exportReport(Request $request, string $type)
    {
        if (! $this->canOperate($request) && $request->user()?->vendor_id === null) {
            return response()->json(['message' => 'Akses ditolak.'], 403);
        }
        $format = $request->query('format', 'csv');
        if (! in_array($format, ['csv', 'xlsx'], true)) {
            return response()->json(['message' => 'Format harus csv atau xlsx.'], 422);
        }
        $mime = $format === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=UTF-8';
        $filename = 'subcontract-'.$type.'-'.now()->format('Ymd-His').'.'.$format;

        return response()->streamDownload(function () use ($type, $format) {
            $out = $format === 'csv' ? fopen('php://output', 'w') : null;
            if ($out) {
                fwrite($out, "\xEF\xBB\xBF");
            }$spreadsheet = $format === 'xlsx' ? new Spreadsheet : null;
            $sheet = $spreadsheet?->getActiveSheet();
            if ($sheet) {
                $sheet->setTitle(substr($type, 0, 31));
            }$rowNumber = 1;
            $queries = ['orders' => DB::table('orders')->join('vendors', 'vendors.id', '=', 'orders.vendor_id')->join('components', 'components.id', '=', 'orders.component_id')->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'orders.contract_id')->select('orders.psheet', 'vendors.name as vendor', 'components.code as component', 'subcontract_contracts.contract_code', 'orders.model', 'orders.component_color', 'orders.rp_week', 'orders.psd', 'orders.contract_ref')->where('orders.active', true),
                'requirements' => DB::table('compound_requirements')->join('vendors', 'vendors.id', '=', 'compound_requirements.vendor_id')->join('components', 'components.id', '=', 'compound_requirements.component_id')->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'compound_requirements.contract_id')->select('vendors.name as vendor', 'components.code as component', 'subcontract_contracts.contract_code', 'compound_requirements.tooling', 'compound_requirements.formula', 'compound_requirements.model', 'compound_requirements.color', 'compound_requirements.pairs', 'compound_requirements.required_kg', 'compound_requirements.source_row'),
                'movements' => DB::table('compound_movements')->join('vendors', 'vendors.id', '=', 'compound_movements.vendor_id')->join('components', 'components.id', '=', 'compound_movements.component_id')->select('movement_date', 'vendors.name as vendor', 'components.code as component', 'movement_type', 'tooling', 'formula', 'model', 'color', 'quantity_kg', 'reference', 'notes'),
                'production' => DB::table('vendor_production_records')->join('vendors', 'vendors.id', '=', 'vendor_production_records.vendor_id')->select('vendors.name as vendor', 'model', 'color', 'status', 'planned_quantity', 'actual_quantity', 'production_start_date', 'expected_completion_date', 'notes'),
                'plans' => DB::table('vendor_daily_plans')->join('vendors', 'vendors.id', '=', 'vendor_daily_plans.vendor_id')->select('vendors.name as vendor', 'plan_date', 'plan_type', 'model', 'color', 'planned_quantity', 'priority', 'status', 'activity', 'notes'),
                'rp-week' => DB::table('orders')->join('vendors', 'vendors.id', '=', 'orders.vendor_id')->join('components', 'components.id', '=', 'orders.component_id')->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'orders.contract_id')->join('order_sizes', 'order_sizes.order_id', '=', 'orders.id')->select('vendors.name as vendor', 'components.code as component', 'subcontract_contracts.contract_code', 'orders.psheet', 'orders.model', 'orders.component_color as color', 'orders.rp_week', DB::raw('SUM(order_sizes.original_qty) as original_pairs'), DB::raw('SUM(order_sizes.balance_qty) as balance_pairs'))->where('orders.active', true)->groupBy('vendors.name', 'components.code', 'subcontract_contracts.contract_code', 'orders.psheet', 'orders.model', 'orders.component_color', 'orders.rp_week'),
                'psd' => DB::table('orders')->join('vendors', 'vendors.id', '=', 'orders.vendor_id')->join('components', 'components.id', '=', 'orders.component_id')->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'orders.contract_id')->join('order_sizes', 'order_sizes.order_id', '=', 'orders.id')->select('vendors.name as vendor', 'components.code as component', 'subcontract_contracts.contract_code', 'orders.psheet', 'orders.model', 'orders.component_color as color', 'orders.rp_week', 'orders.psd', DB::raw('SUM(order_sizes.balance_qty) as balance_pairs'))->where('orders.active', true)->groupBy('vendors.name', 'components.code', 'subcontract_contracts.contract_code', 'orders.psheet', 'orders.model', 'orders.component_color', 'orders.rp_week', 'orders.psd'),
                'outstanding' => DB::table('orders')->join('vendors', 'vendors.id', '=', 'orders.vendor_id')->join('components', 'components.id', '=', 'orders.component_id')->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'orders.contract_id')->join('order_sizes', 'order_sizes.order_id', '=', 'orders.id')->select('vendors.name as vendor', 'components.code as component', 'subcontract_contracts.contract_code', 'orders.psheet', 'orders.model', 'orders.component_color as color', DB::raw('SUM(order_sizes.balance_qty) as balance_pairs'))->where('orders.active', true)->groupBy('vendors.name', 'components.code', 'subcontract_contracts.contract_code', 'orders.psheet', 'orders.model', 'orders.component_color')->havingRaw('SUM(order_sizes.balance_qty) > 0'),
                'balances-by-size' => DB::table('order_sizes')->join('orders', 'orders.id', '=', 'order_sizes.order_id')->join('vendors', 'vendors.id', '=', 'orders.vendor_id')->join('components', 'components.id', '=', 'orders.component_id')->leftJoin('subcontract_contracts', 'subcontract_contracts.id', '=', 'orders.contract_id')->select('vendors.name as vendor', 'components.code as component', 'subcontract_contracts.contract_code', 'orders.psheet', 'orders.model', 'orders.component_color as color', 'order_sizes.size_code', 'order_sizes.original_qty', 'order_sizes.balance_qty', 'order_sizes.balance_state')->where('orders.active', true),
                'returns' => DB::table('compound_movements')->join('vendors', 'vendors.id', '=', 'compound_movements.vendor_id')->join('components', 'components.id', '=', 'compound_movements.component_id')->select('movement_date', 'vendors.name as vendor', 'components.code as component', 'movement_type', 'tooling', 'formula', 'model', 'color', 'quantity_kg', 'reference', 'notes')->where('movement_type', 'return'),
                'imports' => DB::table('import_batches')->select('kind', 'file_name', 'status', 'summary', 'created_at', 'approved_at', 'user_id'),
                'priority-history' => DB::table('production_priorities')->join('vendor_daily_plans', 'vendor_daily_plans.id', '=', 'production_priorities.plan_id')->join('vendors', 'vendors.id', '=', 'vendor_daily_plans.vendor_id')->select('vendors.name as vendor', 'vendor_daily_plans.plan_date', 'vendor_daily_plans.model', 'vendor_daily_plans.color', 'production_priorities.original_priority', 'production_priorities.assigned_priority', 'production_priorities.reason', 'production_priorities.vendor_response', 'production_priorities.responded_at', 'production_priorities.created_at')];
            if (! isset($queries[$type])) {
                if ($format === 'csv') {
                    fputcsv($out, ['Unknown report']);
                } else {
                    $sheet->setCellValueExplicit('A1', 'Unknown report', DataType::TYPE_STRING);
                }if ($out) {
                    fclose($out);
                } else {
                    (new Xlsx($spreadsheet))->save('php://output');
                }

                return;
            }$query = $queries[$type];
            $user = request()->user();
            if ($user?->vendor_id !== null) {
                if ($type === 'imports') {
                    if ($format === 'csv') {
                        fputcsv($out, ['No data']);
                    } else {
                        $sheet->setCellValueExplicit('A1', 'No data', DataType::TYPE_STRING);
                    }if ($out) {
                        fclose($out);
                    } else {
                        (new Xlsx($spreadsheet))->save('php://output');
                    }

                    return;
                }$query->where('vendors.id', $user->vendor_id);
            } elseif (request()->filled('vendor') && in_array($type, ['orders', 'requirements', 'movements', 'production', 'plans', 'rp-week', 'psd', 'outstanding', 'balances-by-size', 'returns', 'priority-history'], true)) {
                $query->where('vendors.code', request('vendor'));
            }
            $dateColumn = match ($type) {
                'orders','rp-week','outstanding','balances-by-size' => 'orders.created_at','requirements' => 'compound_requirements.created_at','movements','returns' => 'compound_movements.movement_date','production' => 'vendor_production_records.created_at','plans' => 'vendor_daily_plans.plan_date','psd' => 'orders.psd','priority-history' => 'production_priorities.created_at',default => 'created_at'
            };
            if (request()->filled('from')) {
                $query->whereDate($dateColumn, '>=', request('from'));
            }if (request()->filled('to')) {
                $query->whereDate($dateColumn, '<=', request('to'));
            }
            $first = true;
            $query->orderBy($type === 'imports' ? 'created_at' : 'vendor')->chunk(500, function ($rows) use ($out, &$first, $format, $sheet, &$rowNumber) {
                foreach ($rows as $row) {
                    $values = (array) $row;
                    if ($first) {
                        if ($format === 'csv') {
                            fputcsv($out, array_keys($values));
                        } else {
                            foreach (array_keys($values) as $column => $value) {
                                $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($column + 1).$rowNumber, (string) $value, DataType::TYPE_STRING);
                            }$rowNumber++;
                        }$first = false;
                    }if ($format === 'csv') {
                        fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+@\\-]/', $v) ? "'".$v : $v, array_values($values)));
                    } else {
                        foreach (array_values($values) as $column => $value) {
                            $text = is_null($value) ? '' : (is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE));
                            if (preg_match('/^[=+@\\-]/', $text)) {
                                $text = "'".$text;
                            }$sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($column + 1).$rowNumber, $text, DataType::TYPE_STRING);
                        }$rowNumber++;
                    }
                }
            });
            if ($first) {
                if ($format === 'csv') {
                    fputcsv($out, ['No data']);
                } else {
                    $sheet->setCellValueExplicit('A1', 'No data', DataType::TYPE_STRING);
                }
            }if ($out) {
                fclose($out);
            } else {
                (new Xlsx($spreadsheet))->save('php://output');
            }
        }, $filename, ['Content-Type' => $mime]);
    }

    private function matchContract(int $vendorId, int $componentId, ?string $reference): ?int
    {
        $reference = trim((string) $reference);
        if ($reference === '') {
            return null;
        }
        $parsed = $this->parseContractReference($reference);
        $existing = DB::table('subcontract_contracts')->where('vendor_id', $vendorId)->where('component_id', $componentId)->where(function ($q) use ($reference, $parsed) {
            $q->where('contract_code', $reference)->orWhere('source_reference', $reference);
            if ($parsed['code']) {
                $q->orWhere(function ($sub) use ($parsed) {
                    $sub->where('contract_code', $parsed['code']);
                    if ($parsed['year']) {
                        $sub->where('contract_year', $parsed['year']);
                    }
                });
            }
        })->value('id');
        if ($existing) {
            return $existing;
        }$code = $parsed['code'] ?? $reference;
        $found = DB::table('subcontract_contracts')->where('vendor_id', $vendorId)->where('component_id', $componentId)->where('contract_code', $code)->first();
        if ($found) {
            return $found->id;
        }

        return DB::table('subcontract_contracts')->insertGetId(['vendor_id' => $vendorId, 'component_id' => $componentId, 'contract_code' => $code, 'contract_number' => $parsed['number'], 'contract_year' => $parsed['year'], 'source_reference' => $reference, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function parseContractReference(string $value): array
    {
        if (preg_match('/^([A-Z]+)0*(\d+)(?:\s*\((\d{4})\))?/i', $value, $m)) {
            return ['code' => strtoupper($m[1]).str_pad($m[2], 3, '0', STR_PAD_LEFT), 'number' => (int) $m[2], 'year' => isset($m[3]) ? (int) $m[3] : null];
        }

        return ['code' => null, 'number' => null, 'year' => null];
    }

    private function contractFromWorkbook(string $filename, int $vendorId, int $componentId): ?int
    {
        if (! preg_match('/^([A-Z]{2,})0*(\d+)/i', $filename, $m)) {
            return null;
        }$candidate = strtoupper($m[1]).str_pad($m[2], 3, '0', STR_PAD_LEFT);
        $contract = DB::table('subcontract_contracts')->where('vendor_id', $vendorId)->where('component_id', $componentId)->where('contract_code', $candidate)->value('id');
        if ($contract) {
            return $contract;
        }
        $year = preg_match('/\((20\d{2})\)/', $filename, $yearMatch) ? (int) $yearMatch[1] : (int) now()->format('Y');
        $number = (int) $m[2];
        $now = now();

        return DB::table('subcontract_contracts')->insertGetId(['vendor_id' => $vendorId, 'component_id' => $componentId, 'contract_code' => $candidate, 'contract_number' => $number, 'contract_year' => $year, 'source_reference' => $candidate, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    }

    private function deadlineBucket(?string $value, int $balance): string
    {
        if ($balance < 1) {
            return 'Completed';
        }if (! $value) {
            return 'Unknown date';
        }
        try {
            $date = Carbon::parse($value)->startOfDay();
        } catch (Throwable) {
            return 'Unparsed date';
        }
        $days = (int) now()->startOfDay()->diffInDays($date, false);

        return $days < 0 ? 'Overdue' : ($days === 0 ? 'Due today' : ($days === 1 ? 'Due tomorrow' : ($days <= 3 ? 'Due within 3 days' : ($days <= 7 ? 'Due within 7 days' : 'Upcoming'))));
    }

    private function canOperate(Request $request): bool
    {
        return in_array($request->user()?->role, ['admin', 'write', 'read', 'planner', 'compound', 'warehouse', 'vendor'], true);
    }

    private function rememberCatalog(string $table, ?string $value): void
    {
        $name = trim((string) $value);
        if ($name === '') {
            return;
        }$normalized = mb_strtolower($name);
        DB::table($table)->updateOrInsert(['normalized_name' => $normalized], ['name' => $name, 'updated_at' => now(), 'created_at' => now()]);
    }

    private function rememberCompoundFormula(?string $value): void
    {
        $code = trim((string) $value);
        if ($code === '' || $code === '0') {
            return;
        }$normalized = mb_strtolower($code);
        DB::table('compound_formulas')->updateOrInsert(['normalized_code' => $normalized], ['formula_code' => $code, 'active' => true, 'updated_at' => now(), 'created_at' => now()]);
    }

    private function rememberCompoundColor(?string $value): void
    {
        $name = trim((string) $value);
        if ($name === '' || $name === '0') {
            return;
        }$normalized = mb_strtolower($name);
        DB::table('compound_colors')->updateOrInsert(['normalized_name' => $normalized], ['name' => $name, 'active' => true, 'updated_at' => now(), 'created_at' => now()]);
    }
}
