<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['strategy_account_id', 'token_id', 'price', 'reasons', 'entry', 'blocked_at'])]
class BlockedSetup extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'float',
            'reasons' => 'array',
            'entry' => 'array',
            'blocked_at' => 'datetime',
        ];
    }
}
