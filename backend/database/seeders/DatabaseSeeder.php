<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(ProductionBootstrapSeeder::class);
        $user = User::firstOrNew(['email' => 'admin@local.test']);
        $user->name = 'Local Administrator';
        $user->role = 'admin';
        $user->password = Hash::make('password');
        $user->save();
    }
}
