<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('import_batch_id')->constrained('import_batches');
            $table->string('source_sheet');
            $table->unsignedInteger('source_row');
            $table->json('metadata');
            $table->timestamps();
            $table->unique(['order_id', 'import_batch_id']);
        });
        Schema::create('order_version_sizes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_version_id')->constrained('order_versions')->cascadeOnDelete();
            $table->string('size_code');
            $table->json('header_aliases')->nullable();
            $table->unsignedInteger('original_qty')->nullable();
            $table->unsignedInteger('balance_qty')->nullable();
            $table->string('balance_state');
            $table->json('source_cells')->nullable();
            $table->timestamps();
            $table->unique(['order_version_id', 'size_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_version_sizes');
        Schema::dropIfExists('order_versions');
    }
};
