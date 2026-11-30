<?php

namespace App\Services\Format;

use Carbon\CarbonInterface;

class IndonesianPeriod
{
    private const MONTHS = [
        1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
        'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember',
    ];

    public static function monthName(int $month): string
    {
        return self::MONTHS[$month];
    }

    /**
     * Label periode bulan, misalnya "Oktober 2026", "Juni sd Juli 2026", atau "Desember 2026 sd Januari 2027".
     */
    public static function between(CarbonInterface $start, CarbonInterface $end): string
    {
        if ($end->lessThan($start)) {
            [$start, $end] = [$end, $start];
        }

        $startMonth = self::monthName($start->month);
        $endMonth = self::monthName($end->month);

        return match (true) {
            $start->format('Y-m') === $end->format('Y-m') => "{$startMonth} {$start->year}",
            $start->year === $end->year => "{$startMonth} sd {$endMonth} {$end->year}",
            default => "{$startMonth} {$start->year} sd {$endMonth} {$end->year}",
        };
    }
}
