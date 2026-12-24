<?php

namespace Database\Seeders;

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
            'role' => User::ROLE_HOST,
            'venue_name' => 'The Sundowner Deck',
            'bio' => 'Curating the best sundowner sessions in Westlands.',
        ]);

        User::create([
            'name' => 'Demo Fan',
            'email' => 'fan@nipo.demo',
            'phone' => '+254700000002',
            'password' => Hash::make('password'),
            'role' => User::ROLE_ATTENDEE,
        ]);

        $this->call(EventSeeder::class);
    }
}
