<?php

namespace App\Services;

use App\Exceptions\ShiftException;
use App\Support\Money;

final class PayrollCalculator
{
    public static function round(string $amount): string
    {
        return Money::from(bcadd($amount, '0.005', 2))->amount;
    }

    private function percent(string $amount, string $percent): string
    {
        return bcdiv(bcmul($amount, $percent, 6), '100', 6);
    }

    public function calculate(array $profile, array $inputs, array $rules): array
    {
        $gross = ShiftTotals::add($profile['monthly_salary'], $inputs['allowance']);
        if (bccomp($inputs['local_service_tax'], $gross, 2) > 0) {
            throw new ShiftException('EXCESS_DEDUCTIONS', 'Local service tax cannot exceed gross earnings.', 422);
        }
        $taxable = ShiftTotals::subtract($gross, $inputs['local_service_tax']);
        if ($profile['tax_mode'] === 'secondary') {
            $paye = $this->percent($taxable, $rules['secondary_paye_percent']);
        } else {
            $bands = $rules[$profile['tax_residency']];
            $band = $bands[0];
            foreach ($bands as $candidate) {
                if (bccomp($taxable, $candidate['floor'], 2) >= 0) {
                    $band = $candidate;
                }
            }
            $paye = bcadd($band['base'], $this->percent(bcsub($taxable, $band['floor'], 2), $band['percent']), 6);
            if (bccomp($taxable, $rules['surcharge_threshold'], 2) > 0) {
                $paye = bcadd($paye, $this->percent(bcsub($taxable, $rules['surcharge_threshold'], 2), $rules['surcharge_percent']), 6);
            }
        }
        $paye = self::round($paye);
        $employee = $profile['nssf_eligible'] ? self::round($this->percent($gross, $rules['employee_nssf_percent'])) : '0.00';
        $employer = $profile['nssf_eligible'] ? self::round($this->percent($gross, $rules['employer_nssf_percent'])) : '0.00';
        $deductions = $paye;
        foreach ([$employee, $inputs['advance_recovery'], $inputs['medical_deduction'], $inputs['local_service_tax']] as $amount) {
            $deductions = ShiftTotals::add($deductions, $amount);
        }
        $net = ShiftTotals::subtract($gross, $deductions);
        if (bccomp($net, '0', 2) < 0) {
            throw new ShiftException('NEGATIVE_NET_PAY', 'Deductions cannot exceed gross earnings.', 422);
        }

        return ['gross' => $gross, 'taxable' => $taxable, 'paye' => $paye, 'employee_nssf' => $employee,
            'employer_nssf' => $employer, 'nssf_total' => ShiftTotals::add($employee, $employer), 'net_pay' => $net,
            'expense' => ShiftTotals::add($gross, $employer)] + array_map(fn ($amount) => Money::from($amount)->amount, $inputs);
    }
}
