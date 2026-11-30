<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class VendorDataIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_vendor_api_only_returns_its_own_orders(): void
    {
        $vendorA = DB::table('vendors')->insertGetId(['code' => 'VEND_A', 'name' => 'Vendor A', 'created_at' => now(), 'updated_at' => now()]);
        $vendorB = DB::table('vendors')->insertGetId(['code' => 'VEND_B', 'name' => 'Vendor B', 'created_at' => now(), 'updated_at' => now()]);
        $component = DB::table('components')->insertGetId(['code' => 'ST', 'name' => 'Strap', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('vendor_components')->insert([['vendor_id' => $vendorA, 'component_id' => $component], ['vendor_id' => $vendorB, 'component_id' => $component]]);
        DB::table('subcontract_contracts')->insert([
            ['vendor_id' => $vendorA, 'component_id' => $component, 'contract_code' => 'CON-1', 'contract_number' => 1, 'contract_year' => 2026, 'source_reference' => 'CON-1', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['vendor_id' => $vendorB, 'component_id' => $component, 'contract_code' => 'CON-1', 'contract_number' => 1, 'contract_year' => 2026, 'source_reference' => 'CON-1', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $import = DB::table('import_batches')->insertGetId(['kind' => 'mps', 'status' => 'applied', 'file_name' => 'test.xlsx', 'file_hash' => str_repeat('a', 64), 'preview_data' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $orderA = $this->order($vendorA, $component, $import, 'A-PSHEET');
        $orderB = $this->order($vendorB, $component, $import, 'B-PSHEET');
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['role' => 'vendor', 'vendor_id' => $vendorA]);
        $user->refresh();

        $this->actingAs($user, 'sanctum')->getJson('/api/orders')->assertOk()->assertJsonFragment(['psheet' => 'A-PSHEET'])->assertJsonMissing(['psheet' => 'B-PSHEET']);
        $this->actingAs($user, 'sanctum')->getJson('/api/orders/'.$orderB.'/sizes')->assertNotFound();
        $this->actingAs($user, 'sanctum')->getJson('/api/dashboard')->assertOk()->assertJsonPath('kpis.orders', 1);
        $this->actingAs($user, 'sanctum')->getJson('/api/contracts')->assertOk()->assertJsonFragment(['vendor_code' => 'VEND_A'])->assertJsonMissing(['vendor_code' => 'VEND_B']);
    }

    private function order(int $vendor, int $component, int $import, string $psheet): int
    {
        return DB::table('orders')->insertGetId(['vendor_id' => $vendor, 'component_id' => $component, 'psheet' => $psheet, 'source_sheet' => 'ST', 'source_row' => 1, 'import_batch_id' => $import, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
}
