<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CompoundMasterCatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_internal_compound_masters_can_be_created_and_listed(): void
    {
        $admin = User::factory()->create();
        DB::table('users')->where('id', $admin->id)->update(['role' => 'admin']);
        $admin->refresh();
        $formula = $this->actingAs($admin, 'sanctum')->postJson('/api/compound-masters/formulas', ['formula_code' => '143FA', 'name' => 'Formula 143'])->assertCreated()->json('id');
        $color = $this->actingAs($admin, 'sanctum')->postJson('/api/compound-masters/colors', ['name' => 'BLACK2'])->assertCreated()->json('id');
        $this->actingAs($admin, 'sanctum')->putJson('/api/compound-masters/formulas/'.$formula, ['formula_code' => '143FA-R', 'name' => 'Revised formula'])->assertOk();
        $this->actingAs($admin, 'sanctum')->putJson('/api/compound-masters/colors/'.$color, ['name' => 'BLACK 2'])->assertOk();
        $this->actingAs($admin, 'sanctum')->getJson('/api/reference')->assertOk()->assertJsonFragment(['formula_code' => '143FA-R'])->assertJsonFragment(['name' => 'BLACK 2']);
        $this->actingAs($admin, 'sanctum')->deleteJson('/api/compound-masters/formulas/'.$formula)->assertOk();
        $this->actingAs($admin, 'sanctum')->postJson('/api/compound-masters/formulas/'.$formula.'/restore')->assertOk();
        $this->actingAs($admin, 'sanctum')->getJson('/api/compound-masters/formulas')->assertOk()->assertJsonFragment(['id' => $formula, 'active' => 1]);
    }

    public function test_vendor_role_cannot_change_compound_master_catalogs(): void
    {
        $vendor = User::factory()->create();
        DB::table('users')->where('id', $vendor->id)->update(['role' => 'vendor']);
        $vendor->refresh();
        $this->actingAs($vendor, 'sanctum')->postJson('/api/compound-masters/formulas', ['formula_code' => 'VENDOR-EDIT'])->assertForbidden();
    }
}
