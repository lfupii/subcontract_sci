<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('compound_formulas', function (Blueprint $table) {
            $table->id();
            $table->string('formula_code')->unique();
            $table->string('normalized_code')->unique();
            $table->string('name')->nullable();
            $table->boolean('active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        Schema::create('compound_colors', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('normalized_name')->unique();
            $table->boolean('active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        foreach (DB::table('orders')->whereNotNull('compound_formula')->distinct()->pluck('compound_formula')
            ->merge(DB::table('compound_requirements')->whereNotNull('formula')->distinct()->pluck('formula'))->unique() as $code) {
            $code = trim((string) $code);
            if ($code === '') {
                continue;
            }$normalized = mb_strtolower($code);
            DB::table('compound_formulas')->insertOrIgnore(['formula_code' => $code, 'normalized_code' => $normalized, 'name' => null, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach (DB::table('compound_requirements')->whereNotNull('color')->distinct()->pluck('color') as $name) {
            $name = trim((string) $name);
            if ($name === '' || $name === '0') {
                continue;
            }$normalized = mb_strtolower($name);
            DB::table('compound_colors')->insertOrIgnore(['name' => $name, 'normalized_name' => $normalized, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('compound_colors');
        Schema::dropIfExists('compound_formulas');
    }
};
