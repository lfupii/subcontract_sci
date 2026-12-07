<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('vendor_production_records', function (Blueprint $table): void {
            $table->unsignedSmallInteger('line_number')->nullable()->after('component_id');
            $table->string('tooling')->nullable()->after('model');
        });

        DB::table('vendor_production_records')->select('id', 'vendor_id')->orderBy('vendor_id')->orderBy('id')->get()->groupBy('vendor_id')->each(function ($records): void {
            foreach ($records->values() as $index => $record) {
                DB::table('vendor_production_records')->where('id', $record->id)->update(['line_number' => $index + 1]);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vendor_production_records', function (Blueprint $table): void {
            $table->dropColumn(['line_number', 'tooling']);
        });
    }
};
