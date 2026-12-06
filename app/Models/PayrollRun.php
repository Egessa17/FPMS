<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PayrollRun extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'revision' => 'integer', 'totals' => 'array', 'submitted_at' => 'datetime', 'decided_at' => 'datetime'];
    }
}
