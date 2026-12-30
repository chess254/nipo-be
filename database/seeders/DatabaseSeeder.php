<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        User::create([
            'name' => 'Demo Host',
            'email' => 'host@nipo.demo',
            'phone' => '+254700000001',
            'password' => Hash::make('password'),
            'role' => UserRole::Host,
            'venue_name' => 'The Sundowner Deck',
            'bio' => 'Curating the best sundowner sessions in Westlands.',
        ]);

        User::create([
            'name' => 'Demo Fan',
            'email' => 'fan@nipo.demo',
            'phone' => '+254700000002',
            'password' => Hash::make('password'),
            'role' => UserRole::Attendee,
        ]);

        User::create([
            'name' => 'Platform Admin',
            'email' => 'admin@nipo.demo',
            'phone' => '+254700000003',
            'password' => Hash::make('password'),
            'role' => UserRole::Admin,
        ]);

        $this->call(EventSeeder::class);
    }
}
