<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('login_attempts', function (Blueprint $table) {
            $table->id();
            $table->string('email', 190);
            $table->string('ip_address', 45);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('blocked_until')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();
            $table->unique('email');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_active')->default(true);
            $table->string('role')->default('read')->change();
        });
        DB::table('users')->whereIn('role', ['planner', 'compound', 'warehouse', 'vendor'])->update(['role' => 'write']);
        DB::table('users')->where('role', 'admin')->update(['vendor_id' => null]);
    }

    public function down(): void
    {
        Schema::dropIfExists('login_attempts');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};
