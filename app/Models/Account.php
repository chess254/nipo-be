<?php

namespace App\Models;

use App\Enums\AccountType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Account extends Model
{
    protected $fillable = ['code', 'name', 'type', 'description'];

    protected function casts(): array
    {
        return ['type' => AccountType::class];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalLine::class);
    }
}
