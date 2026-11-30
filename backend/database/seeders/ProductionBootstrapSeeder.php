<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ProductionBootstrapSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([['ZHENTAI', 'Zhentai'], ['WASA', 'Wasa'], ['KUMKANG', 'Kumkang']] as [$code, $name]) {
            DB::table('vendors')->updateOrInsert(['code' => $code], [
                'name' => $name,
                'updated_at' => now(),
                'created_at' => now(),
            ]);
        }

        foreach ([['OS', 'Outsole'], ['FB', 'Footbed'], ['ST', 'Strap']] as [$code, $name]) {
            DB::table('components')->updateOrInsert(['code' => $code], [
                'name' => $name,
                'updated_at' => now(),
                'created_at' => now(),
            ]);
        }

        $map = ['ZHENTAI' => ['OS'], 'WASA' => ['FB', 'ST'], 'KUMKANG' => ['ST']];
        foreach ($map as $vendor => $codes) {
            foreach ($codes as $code) {
                $vendorId = DB::table('vendors')->where('code', $vendor)->value('id');
                $componentId = DB::table('components')->where('code', $code)->value('id');
                DB::table('vendor_components')->updateOrInsert([
                    'vendor_id' => $vendorId,
                    'component_id' => $componentId,
                ], []);
            }
        }

        $email = trim((string) env('INITIAL_ADMIN_EMAIL'));
        $password = (string) env('INITIAL_ADMIN_PASSWORD');
        if ($email !== '' && $password !== '' && ! User::query()->exists()) {
            User::forceCreate([
                'name' => trim((string) env('INITIAL_ADMIN_NAME', 'Administrator')) ?: 'Administrator',
                'email' => $email,
                'role' => 'admin',
                'password' => $password,
            ]);
        }
    }
}
