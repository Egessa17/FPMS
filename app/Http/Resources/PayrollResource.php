<?php

namespace App\Http\Resources;

use App\Models\PayrollRun;
use App\Services\TreasuryService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

class PayrollResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return DB::transaction(function () {
            $run = PayrollRun::whereKey($this->id)->sharedLock()->firstOrFail();
            $rate = DB::table('payroll_rate_sets')->where('id', $run->rate_set_id)->firstOrFail();
            $rate->rules = json_decode($rate->rules, true);

            return $run->toArray() + ['rate_set' => $rate,
                'lines' => DB::table('payroll_lines')->where('payroll_run_id', $run->id)->orderBy('id')->get()->map(fn ($line) => ['id' => $line->id, 'staff_member_id' => $line->staff_member_id] + json_decode($line->snapshot, true)),
                'expense' => DB::table('payroll_expenses')->where('payroll_run_id', $run->id)->first(),
                'payments' => DB::table('treasury_entries')->where('payroll_run_id', $run->id)->orderBy('id')->pluck('id')->map(fn ($id) => TreasuryService::receipt($id))];
        });
    }
}
