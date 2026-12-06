<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Shift extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'revision' => 'integer', 'review_required' => 'boolean', 'opening_cash' => 'decimal:2', 'opening_debt' => 'decimal:2',
            'cash_counted' => 'decimal:2', 'banked' => 'decimal:2', 'closed_totals' => 'array', 'closed_at' => 'datetime'];
    }
}
