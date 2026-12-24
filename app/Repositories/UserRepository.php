<?php

namespace App\Repositories;

use App\Models\User;

class UserRepository
{
    public function findByEmail(string $email): ?User
    {
        return User::where('email', $email)->first();
    }

    /** @param  array<string, mixed>  $attributes */
    public function create(array $attributes): User
    {
        return User::create($attributes);
    }
}
