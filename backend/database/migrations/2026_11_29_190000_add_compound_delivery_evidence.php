<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compound_movements', function (Blueprint $table) {
            $table->string('lot_number')->nullable();
            $table->unsignedInteger('bag_count')->nullable();
            $table->decimal('additional_kg', 12, 3)->default(0);
            $table->string('evidence_path')->nullable();
            $table->text('ocr_text')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('compound_movements', function (Blueprint $table) {
            $table->dropColumn(['lot_number', 'bag_count', 'additional_kg', 'evidence_path', 'ocr_text']);
        });
    }
};
