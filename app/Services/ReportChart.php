<?php

namespace App\Services;

use GdImage;

final class ReportChart
{
    public const TYPES = ['revenue', 'profit_loss', 'credit_debt', 'financing', 'payment_mix', 'comparison'];

    public function data(array $payload, string $type): array
    {
        abort_unless(in_array($type, self::TYPES, true), 404);
        $labels = array_column($payload['series'], 'date');
        $metrics = match ($type) {
            'revenue' => ['revenue', 'revenue_moving_average_7'],
            'profit_loss' => $payload['period']['scope'] === 'daily' ? ['revenue', 'total_cost', 'profit_loss'] : ['revenue', 'operating_expenses', 'operating_margin'],
            'credit_debt' => ['credit_given', 'debt_recovered', 'closing_debt'],
            'financing' => ['loan_received', 'loan_repaid'],
            default => [],
        };
        $series = [];
        foreach ($metrics as $metric) {
            $series[$metric] = array_map(fn ($day) => ! $day['complete'] ? null : ($metric === 'total_cost'
                ? ShiftTotals::add($day['operating_expenses'], $day['payroll']) : ($day[$metric] ?? null)), $payload['series']);
        }
        if ($type === 'payment_mix') {
            $labels = array_keys($payload['revenue_channels']);
            $series = ['revenue' => array_values($payload['revenue_channels'])];
        }
        if ($type === 'comparison') {
            $comparison = $payload['comparison'] ?? null;
            $labels = [];
            $series = [];
            if (isset($comparison['baseline'])) {
                $labels = ['Baseline', 'Selected'];
                $series = ['revenue' => [$comparison['baseline']['totals']['revenue'], $payload['totals']['revenue']],
                    'operating_expenses' => [$comparison['baseline']['totals']['operating_expenses'], $payload['totals']['operating_expenses']]];
            } elseif (isset($comparison['day'])) {
                $labels = ['Day', 'Night'];
                $series = ['revenue' => [$comparison['day']['totals']['revenue'], $comparison['night']['totals']['revenue']],
                    'operating_margin' => [$comparison['day']['totals']['operating_margin'], $comparison['night']['totals']['operating_margin']]];
            } elseif (isset($comparison['departments'])) {
                $labels = array_column($comparison['departments'], 'name');
                $series = ['revenue' => array_column($comparison['departments'], 'revenue'),
                    'contribution' => array_column($comparison['departments'], 'contribution_before_unallocated_expenses')];
            }
        }

        return ['type' => $type, 'labels' => $labels, 'series' => $series, 'provisional' => $payload['provisional'], 'unit' => 'UGX'];
    }

    private function label(GdImage $image, int $x, int $y, string $text, int $colour, int $size = 13): void
    {
        $font = '/usr/share/fonts/truetype/liberation2/LiberationSans-Regular.ttf';
        if (is_file($font)) {
            imagettftext($image, $size, 0, $x, $y, $colour, $font, $text);
        } else {
            imagestring($image, 3, $x, $y - 12, $text, $colour);
        }
    }

    public function render(array $payload, string $type): string
    {
        $data = $this->data($payload, $type);
        $image = imagecreatetruecolor(1200, 620);
        $white = imagecolorallocate($image, 255, 255, 255);
        $ink = imagecolorallocate($image, 25, 40, 57);
        $grid = imagecolorallocate($image, 220, 227, 232);
        $palette = [imagecolorallocate($image, 0, 115, 145), imagecolorallocate($image, 220, 115, 20), imagecolorallocate($image, 130, 65, 155)];
        imagefill($image, 0, 0, $white);
        $this->label($image, 35, 38, str_replace('_', ' ', strtoupper($type)).' | UGX', $ink, 19);
        $this->label($image, 35, 67, $payload['period']['start'].' to '.$payload['period']['end'].' | '.strtoupper($payload['period']['scope']).($data['provisional'] ? ' | PROVISIONAL' : ''), $ink);
        $values = [];
        foreach ($data['series'] as $points) {
            foreach ($points as $point) {
                if ($point !== null) {
                    $values[] = (float) $point;
                }
            }
        }
        $minimum = min(0, ...($values ?: [0]));
        $maximum = max(0, ...($values ?: [0]));
        if ($maximum === $minimum) {
            $maximum = $minimum + 1;
        }
        $left = 145;
        $right = 1140;
        $top = 140;
        $bottom = 490;
        $y = fn (float $value) => (int) round($bottom - ($value - $minimum) / ($maximum - $minimum) * ($bottom - $top));
        for ($step = 0; $step <= 4; $step++) {
            $value = $minimum + ($maximum - $minimum) * $step / 4;
            imageline($image, $left, $y($value), $right, $y($value), $grid);
            $this->label($image, 10, $y($value) + 5, number_format($value, 0), $ink, 10);
        }
        $count = count($data['labels']);
        $x = fn (int $index) => (int) round($left + ($index + 0.5) * ($right - $left) / max(1, $count));
        $bars = in_array($type, ['comparison', 'payment_mix'], true);
        $number = 0;
        foreach ($data['series'] as $name => $points) {
            $colour = $palette[$number % count($palette)];
            $this->label($image, 35 + $number * 360, 110, str_replace('_', ' ', $name), $colour, 12);
            $previous = null;
            foreach ($points as $index => $point) {
                if ($point === null) {
                    $previous = null;

                    continue;
                }
                $px = $x($index);
                $py = $y((float) $point);
                if ($bars) {
                    $width = max(4, (int) (($right - $left) / max(1, $count) / max(1, count($data['series'])) * 0.55));
                    $offset = $number * $width - (int) (count($data['series']) * $width / 2);
                    imagefilledrectangle($image, $px + $offset, min($py, $y(0)), $px + $offset + $width - 2, max($py, $y(0)), $colour);
                } else {
                    if ($previous !== null) {
                        imageline($image, $previous[0], $previous[1], $px, $py, $colour);
                    }
                    imagefilledellipse($image, $px, $py, 5, 5, $colour);
                }
                $previous = [$px, $py];
            }
            $number++;
        }
        foreach ($data['labels'] as $index => $label) {
            if ($index % max(1, (int) ceil($count / 6)) === 0 || $index === $count - 1) {
                $this->label($image, max(5, $x($index) - 35), 520, mb_strimwidth((string) $label, 0, 24, '...'), $ink, 10);
            }
        }
        if ($values === []) {
            $this->label($image, 330, 300, 'No complete observations for this chart', $ink, 18);
        }
        $this->label($image, 35, 570, $bars ? 'Recorded totals; missing shifts/payroll can make this comparison incomplete.' : 'Gaps indicate incomplete observations. Lines do not bridge missing data.', $ink);
        $this->label($image, 35, 596, 'Chart coordinates are rounded for display. Exact decimal amounts are in the report tables.', $ink, 11);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }
}
