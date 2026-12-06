<?php

namespace App\Services;

use App\Models\Shift;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

final class ShiftTotals
{
    public const CHANNELS = ['cash', 'mtn_momo', 'airtel_money', 'airtel_merchant', 'credit'];

    public static function add(string $a, string $b): string
    {
        return Money::from($a)->add(Money::from($b))->amount;
    }

    public static function subtract(string $a, string $b): string
    {
        return Money::from($a)->subtract(Money::from($b))->amount;
    }

    public function calculate(Shift $shift, bool $force = false): array
    {
        if ($shift->status === 'closed' && ! $force) {
            return array_replace($shift->closed_totals, ['provisional' => $shift->review_required || Shift::where('status', 'reopened')->where('order_key', '<', $shift->order_key)->exists()]);
        }
        $revenue = array_fill_keys(self::CHANNELS, '0.00');
        $expenses = $recovered = array_fill_keys(array_slice(self::CHANNELS, 0, 4), '0.00');
        $departments = [];
        foreach (DB::table('shift_lines')->where('shift_id', $shift->id)->orderBy('id')->get() as $line) {
            $amounts = json_decode($line->amounts, true);
            foreach ($amounts as $channel => $amount) {
                $revenue[$channel] = self::add($revenue[$channel], $amount);
            }
            $key = $line->department_id;
            $departments[$key] ??= ['department_id' => $key, 'name' => $line->department_name, 'gross' => '0.00'];
            $departments[$key]['gross'] = self::add($departments[$key]['gross'], $line->gross);
        }
        foreach (DB::table('shift_movements')->where('shift_id', $shift->id)->get() as $movement) {
            if ($movement->kind === 'expense') {
                $expenses[$movement->channel] = self::add($expenses[$movement->channel], $movement->amount);
            } else {
                $recovered[$movement->channel] = self::add($recovered[$movement->channel], $movement->amount);
            }
        }
        $sum = fn (array $values) => array_reduce($values, fn (string $a, string $b) => self::add($a, $b), '0.00');
        $treasuryIn = $treasuryOut = array_fill_keys(TreasuryService::CHANNELS, '0.00');
        foreach (TreasuryService::entries()->where('shift_id', $shift->id)->get(['kind', 'channel', 'amount']) as $entry) {
            if ($entry->kind === 'loan_received') {
                $treasuryIn[$entry->channel] = self::add($treasuryIn[$entry->channel], $entry->amount);
            } else {
                $treasuryOut[$entry->channel] = self::add($treasuryOut[$entry->channel], $entry->amount);
            }
        }
        $expected = self::subtract(self::add(self::add($shift->opening_cash, $revenue['cash']), $recovered['cash']), $expenses['cash']);
        $expected = self::subtract(self::add($expected, $treasuryIn['cash']), $treasuryOut['cash']);
        $net = [];
        foreach ($expenses as $channel => $amount) {
            $net[$channel] = self::subtract(self::add($revenue[$channel], $recovered[$channel]), $amount);
            $net[$channel] = self::subtract(self::add($net[$channel], $treasuryIn[$channel]), $treasuryOut[$channel]);
        }

        $net['bank_transfer'] = self::subtract($treasuryIn['bank_transfer'], $treasuryOut['bank_transfer']);

        return ['revenue' => $revenue, 'gross' => $sum($revenue), 'paid_revenue' => $sum(array_slice($revenue, 0, 4)),
            'credit_given' => $revenue['credit'], 'expenses' => $expenses, 'total_expenses' => $sum($expenses),
            'debt_recovered' => $recovered, 'total_debt_recovered' => $sum($recovered),
            'opening_cash' => $shift->opening_cash, 'opening_debt' => $shift->opening_debt,
            'expected_cash' => $expected, 'cash_counted' => $shift->cash_counted, 'banked' => $shift->banked,
            'cash_variance' => $shift->cash_counted === null ? null : self::subtract($shift->cash_counted, $expected),
            'cash_retained' => $shift->cash_counted === null || $shift->banked === null ? null : self::subtract($shift->cash_counted, $shift->banked),
            'debt_after' => self::subtract(self::add($shift->opening_debt, $revenue['credit']), $sum($recovered)),
            'treasury_inflows' => $treasuryIn, 'treasury_outflows' => $treasuryOut,
            'net_channel_movements' => $net, 'departments' => array_values($departments), 'provisional' => true];
    }
}
