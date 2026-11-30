<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_models', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('normalized_name')->unique();
            $table->timestamps();
        });
        Schema::create('catalog_colors', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('normalized_name')->unique();
            $table->timestamps();
        });
        foreach (DB::table('orders')->whereNotNull('model')->distinct()->pluck('model') as $name) {
            $this->insertCatalog('product_models', $name);
        }
        foreach (DB::table('orders')->get(['product_color', 'component_color']) as $row) {
            $this->insertCatalog('catalog_colors', $row->product_color);
            $this->insertCatalog('catalog_colors', $row->component_color);
        }
        foreach (DB::table('compound_requirements')->get(['model', 'color']) as $row) {
            $this->insertCatalog('product_models', $row->model);
            $this->insertCatalog('catalog_colors', $row->color);
        }
    }

    private function insertCatalog(string $table, ?string $name): void
    {
        $name = trim((string) $name);
        if ($name === '') {
            return;
        }$now = now();
        DB::table($table)->insertOrIgnore(['name' => $name, 'normalized_name' => Str::lower($name), 'created_at' => $now, 'updated_at' => $now]);
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_colors');
        Schema::dropIfExists('product_models');
    }
};
