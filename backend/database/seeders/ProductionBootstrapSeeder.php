<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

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
        if ($email !== '' && $password !== '') {
            $email = mb_strtolower($email);
            $name = trim((string) env('INITIAL_ADMIN_NAME', 'Administrator')) ?: 'Administrator';
            $initialAdmin = User::whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->first();
            if ($initialAdmin) {
                $passwordChanged = ! Hash::check($password, $initialAdmin->password);
                $initialAdmin->forceFill([
                    'name' => $name,
                    'role' => 'admin',
                    'is_active' => true,
                    'vendor_id' => null,
                    ...($passwordChanged ? ['password' => $password] : []),
                ])->save();
                if ($passwordChanged) {
                    $initialAdmin->tokens()->delete();
                }
            } else {
                User::forceCreate([
                    'name' => $name,
                    'email' => mb_strtolower($email),
                    'role' => 'admin',
                    'is_active' => true,
                    'password' => $password,
                ]);
            }
            DB::table('login_attempts')->where('email', $email)->delete();
        }
    }
}
