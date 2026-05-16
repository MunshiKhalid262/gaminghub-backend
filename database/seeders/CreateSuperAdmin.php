<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class CreateSuperAdmin extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        User::updateOrCreate(
            ['email' => 'admin@immhub.com'],
            [
                'name' => 'Super Admin',
                'password' => Hash::make('immhub@1234'), // change in prod!
                'role' => 'Super Admin',
                'email_verified_at' => now(),
            ]
        );
    }
}
