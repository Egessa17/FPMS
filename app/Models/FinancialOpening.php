<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class FinancialOpening extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cash' => 'decimal:2', 'debt' => 'decimal:2', 'version' => 'integer', 'decided_at' => 'datetime'];
    }
}
