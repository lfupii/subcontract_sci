<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $references = DB::table('orders')->whereNotNull('contract_ref')->select('vendor_id', 'component_id', 'contract_ref')->distinct()->get();
        foreach ($references as $reference) {
            $raw = trim($reference->contract_ref);
            $parsed = $this->parse($raw);
            $code = $parsed['code'] ?? $raw;
            $query = DB::table('subcontract_contracts')->where('vendor_id', $reference->vendor_id)->where('component_id', $reference->component_id)->where('contract_code', $code);
            if ($parsed['year']) {
                $query->where('contract_year', $parsed['year']);
            }$contract = $query->first();
            if (! $contract) {
                $id = DB::table('subcontract_contracts')->insertGetId(['vendor_id' => $reference->vendor_id, 'component_id' => $reference->component_id, 'contract_code' => $code, 'contract_number' => $parsed['number'], 'contract_year' => $parsed['year'], 'source_reference' => $raw, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
                $contract = (object) ['id' => $id];
            }
            DB::table('orders')->where('vendor_id', $reference->vendor_id)->where('component_id', $reference->component_id)->where('contract_ref', $raw)->update(['contract_id' => $contract->id]);
        }
    }

    private function parse(string $value): array
    {
        if (preg_match('/^([A-Z]+)0*(\d+)(?:\s*\((\d{4})\))?/i', $value, $m)) {
            return ['code' => strtoupper($m[1]).str_pad($m[2], 3, '0', STR_PAD_LEFT), 'number' => (int) $m[2], 'year' => isset($m[3]) ? (int) $m[3] : null];
        }

        return ['code' => $value, 'number' => null, 'year' => null];
    }

    public function down(): void
    {
        // Keep imported contract references and current order links when rolling back code.
    }
};
