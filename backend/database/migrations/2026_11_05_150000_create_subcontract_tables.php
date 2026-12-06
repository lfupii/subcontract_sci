<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendors', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('components', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('role')->default('read')->after('password');
            $table->foreignId('vendor_id')->nullable()->constrained('vendors')->nullOnDelete();
        });

        Schema::create('vendor_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('component_id')->constrained()->cascadeOnDelete();
            $table->unique(['vendor_id', 'component_id']);
        });
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->string('kind');
            $table->string('status')->default('preview');
            $table->string('file_name');
            $table->string('file_hash', 64);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->json('preview_data');
            $table->json('summary')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained();
            $table->foreignId('component_id')->constrained();
            $table->string('psheet')->index();
            $table->string('source_sheet');
            $table->unsignedInteger('source_row');
            $table->string('barcode')->nullable();
            $table->string('tooling')->nullable();
            $table->string('style_code')->nullable();
            $table->string('model')->nullable();
            $table->string('style_name')->nullable();
            $table->string('product_color')->nullable();
            $table->string('component_color')->nullable();
            $table->string('rp_week')->nullable();
            $table->string('psd')->nullable();
            $table->string('process')->nullable();
            $table->string('compound_formula')->nullable();
            $table->string('contract_ref')->nullable();
            $table->foreignId('import_batch_id')->constrained('import_batches');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['component_id', 'psheet', 'source_sheet'], 'orders_business_source_unique');
        });
        Schema::create('order_sizes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('size_code');
            $table->json('header_aliases')->nullable();
            $table->unsignedInteger('original_qty')->nullable();
            $table->unsignedInteger('balance_qty')->nullable();
            $table->string('balance_state')->default('numeric');
            $table->unique(['order_id', 'size_code']);
            $table->timestamps();
        });
        Schema::create('compound_requirements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_batch_id')->constrained('import_batches');
            $table->foreignId('vendor_id')->constrained();
            $table->foreignId('component_id')->constrained();
            $table->string('tooling')->nullable();
            $table->string('formula')->nullable();
            $table->string('model')->nullable();
            $table->string('color')->nullable();
            $table->unsignedInteger('pairs')->nullable();
            $table->decimal('required_kg', 12, 3)->nullable();
            $table->unsignedInteger('source_row');
            $table->json('calculation_trace')->nullable();
            $table->timestamps();
        });
        Schema::create('compound_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained();
            $table->foreignId('component_id')->constrained();
            $table->foreignId('compound_requirement_id')->nullable()->constrained('compound_requirements')->nullOnDelete();
            $table->string('movement_type');
            $table->string('tooling')->nullable();
            $table->string('formula')->nullable();
            $table->string('model')->nullable();
            $table->string('color')->nullable();
            $table->decimal('quantity_kg', 12, 3);
            $table->date('movement_date');
            $table->string('reference')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('compound_movements');
        Schema::dropIfExists('compound_requirements');
        Schema::dropIfExists('order_sizes');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('import_batches');
        Schema::dropIfExists('vendor_components');
        Schema::dropIfExists('components');
        Schema::dropIfExists('vendors');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vendor_id');
            $table->dropColumn('role');
        });
    }
};
