<?php

namespace App\Services;

use App\Exceptions\ShiftException;
use Carbon\CarbonImmutable;

final class ReportPeriod
{
    public static function resolve(array $criteria): array
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $criteria['date'], 'Africa/Kampala');
        $type = $criteria['period'];
        if ($type === 'shift' && $criteria['scope'] === 'daily') {
            throw new ShiftException('SHIFT_SCOPE_REQUIRED', 'A shift report must select Day or Night.', 422);
        }
        if ($type === 'fortnightly' && ! $date->isMonday()) {
            throw new ShiftException('MONDAY_REQUIRED', 'Select a Monday for the first day of a fortnight.', 422);
        }
        $start = match ($type) {
            'weekly' => $date->startOfWeek(CarbonImmutable::MONDAY),
            'monthly' => $date->startOfMonth(),
            'quarterly' => $date->startOfQuarter(),
            'half_year' => $date->setMonth($date->month <= 6 ? 1 : 7)->startOfMonth(),
            'annual' => $date->startOfYear(),
            default => $date,
        };
        $end = match ($type) {
            'weekly' => $start->addDays(6),'fortnightly' => $start->addDays(13),'monthly' => $start->endOfMonth(),
            'quarterly' => $start->addMonths(3)->subDay(),'half_year' => $start->addMonths(6)->subDay(),
            'annual' => $start->endOfYear(),default => $start,
        };

        return ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'timezone' => 'Africa/Kampala', 'scope' => $criteria['scope'], 'type' => $type];
    }

    public static function comparison(array $criteria): ?array
    {
        $mode = $criteria['comparison'] ?? 'none';
        if (! in_array($mode, ['previous_period', 'same_period_last_year'], true)) {
            return null;
        }
        $range = self::resolve($criteria);
        $start = CarbonImmutable::parse($range['start'], 'Africa/Kampala');
        if ($mode === 'same_period_last_year') {
            $date = $start->subYearNoOverflow();
            if (in_array($criteria['period'], ['weekly', 'fortnightly'], true)) {
                $date = $date->startOfWeek(CarbonImmutable::MONDAY);
            }
        } else {
            $date = match ($criteria['period']) {
                'weekly' => $start->subDays(7),'fortnightly' => $start->subDays(14),'monthly' => $start->subMonthNoOverflow(),
                'quarterly' => $start->subMonthsNoOverflow(3),'half_year' => $start->subMonthsNoOverflow(6),'annual' => $start->subYearNoOverflow(),
                default => $start->subDay(),
            };
            if ($criteria['period'] === 'shift') {
                $date = $criteria['scope'] === 'night' ? $start : $start->subDay();
                $criteria['scope'] = $criteria['scope'] === 'day' ? 'night' : 'day';
            }
        }

        return array_replace($criteria, ['date' => $date->toDateString(), 'comparison' => 'none']);
    }

    public static function dates(string $start, string $end): array
    {
        $dates = [];
        for ($date = CarbonImmutable::parse($start); $date->toDateString() <= $end; $date = $date->addDay()) {
            $dates[] = $date->toDateString();
        }

        return $dates;
    }

    public static function round(string $amount, int $scale = 2): string
    {
        $negative = bccomp($amount, '0', 8) < 0;
        $absolute = $negative ? bcsub('0', $amount, 8) : $amount;
        $rounded = bcadd($absolute, '0.'.str_repeat('0', $scale).'5', $scale);

        return $negative && bccomp($rounded, '0', $scale) !== 0 ? '-'.$rounded : $rounded;
    }
}
