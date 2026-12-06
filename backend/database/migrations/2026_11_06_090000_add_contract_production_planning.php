<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subcontract_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained();
            $table->foreignId('component_id')->constrained();
            $table->string('contract_code');
            $table->unsignedInteger('contract_number')->nullable();
            $table->unsignedSmallInteger('contract_year')->nullable();
            $table->string('source_reference')->nullable();
            $table->string('status')->default('active');
            $table->timestamps();
            $table->unique(['vendor_id', 'contract_code']);
            $table->index(['vendor_id', 'component_id', 'status']);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('contract_id')->nullable()->after('vendor_id')->constrained('subcontract_contracts')->nullOnDelete();
        });
        Schema::table('compound_requirements', function (Blueprint $table) {
            $table->foreignId('contract_id')->nullable()->after('vendor_id')->constrained('subcontract_contracts')->nullOnDelete();
        });
        Schema::table('compound_movements', function (Blueprint $table) {
            $table->foreignId('contract_id')->nullable()->after('vendor_id')->constrained('subcontract_contracts')->nullOnDelete();
        });

        Schema::create('vendor_production_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained();
            $table->foreignId('contract_id')->nullable()->constrained('subcontract_contracts')->nullOnDelete();
            $table->foreignId('component_id')->constrained();
            $table->string('model');
            $table->string('color');
            $table->string('status')->default('Waiting');
            $table->unsignedInteger('planned_quantity')->nullable();
            $table->unsignedInteger('actual_quantity')->nullable();
            $table->date('production_start_date')->nullable();
            $table->date('expected_completion_date')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['vendor_id', 'status']);
        });
        Schema::create('vendor_production_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('production_record_id')->constrained('vendor_production_records')->cascadeOnDelete();
            $table->string('old_status')->nullable();
            $table->string('new_status');
            $table->unsignedInteger('actual_quantity')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('vendor_daily_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained();
            $table->foreignId('contract_id')->nullable()->constrained('subcontract_contracts')->nullOnDelete();
            $table->foreignId('component_id')->constrained();
            $table->string('model');
            $table->string('color');
            $table->date('plan_date');
            $table->string('plan_type')->default('tomorrow');
            $table->unsignedInteger('planned_quantity')->nullable();
            $table->string('priority')->default('Normal');
            $table->string('status')->default('Planned');
            $table->text('activity')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['vendor_id', 'plan_date', 'plan_type']);
        });
        Schema::create('production_priorities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained('vendor_daily_plans')->cascadeOnDelete();
            $table->string('original_priority');
            $table->string('assigned_priority');
            $table->text('reason');
            $table->text('vendor_response')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // The supplied KKI workbook identifies the vendor's contract as KK013.
        $vendorId = DB::table('vendors')->where('code', 'KUMKANG')->value('id');
        $componentId = DB::table('components')->where('code', 'ST')->value('id');
        if ($vendorId && $componentId) {
            $contractId = DB::table('subcontract_contracts')->insertOrIgnore([
                'vendor_id' => $vendorId, 'component_id' => $componentId, 'contract_code' => 'KK013',
                'contract_number' => 13, 'contract_year' => 2026, 'source_reference' => 'KK013',
                'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $contract = DB::table('subcontract_contracts')->where('vendor_id', $vendorId)->where('contract_code', 'KK013')->first();
            if ($contract) {
                DB::table('compound_requirements')->whereIn('import_batch_id', function ($query) {
                    $query->select('id')->from('import_batches')->where('file_name', 'like', 'KK013%');
                })->update(['contract_id' => $contract->id]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('production_priorities');
        Schema::dropIfExists('vendor_daily_plans');
        Schema::dropIfExists('vendor_production_history');
        Schema::dropIfExists('vendor_production_records');
        Schema::table('compound_movements', fn (Blueprint $table) => $table->dropConstrainedForeignId('contract_id'));
        Schema::table('compound_requirements', fn (Blueprint $table) => $table->dropConstrainedForeignId('contract_id'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropConstrainedForeignId('contract_id'));
        Schema::dropIfExists('subcontract_contracts');
    }
};
