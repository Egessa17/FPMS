<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffPayProfile extends Model
{
    use HasFactory;

    protected $guarded = ['id'];

    public function staffMember(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class);
    }

    protected function casts(): array
    {
        return ['version' => 'integer', 'monthly_salary' => 'decimal:2', 'nssf_eligible' => 'boolean', 'bank_name' => 'encrypted', 'bank_account' => 'encrypted'];
    }
}
