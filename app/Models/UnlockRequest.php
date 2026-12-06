<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UnlockRequest extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'shift_version' => 'integer', 'shift_revision' => 'integer', 'private_note' => 'encrypted', 'decided_at' => 'datetime'];
    }
}
