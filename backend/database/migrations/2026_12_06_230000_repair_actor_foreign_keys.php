<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->ensureUserForeignKey('vendor_daily_plans', 'created_by');
        $this->ensureUserForeignKey('production_priorities', 'assigned_by');
    }

    public function down(): void
    {
        // Keep the corrected foreign keys when rolling back application code.
    }

    private function ensureUserForeignKey(string $tableName, string $columnName): void
    {
        $foreignKeys = Schema::getForeignKeys($tableName);
        $hasUserForeignKey = false;

        foreach ($foreignKeys as $foreignKey) {
            if ($foreignKey['columns'] !== [$columnName]) {
                continue;
            }

            if ($foreignKey['foreign_table'] === 'users') {
                $hasUserForeignKey = true;

                continue;
            }

            if ($foreignKey['name'] !== null) {
                Schema::table($tableName, function (Blueprint $table) use ($foreignKey): void {
                    $table->dropForeign($foreignKey['name']);
                });
            }
        }

        if (! $hasUserForeignKey) {
            Schema::table($tableName, function (Blueprint $table) use ($columnName): void {
                $table->foreign($columnName)->references('id')->on('users')->nullOnDelete();
            });
        }
    }
};
