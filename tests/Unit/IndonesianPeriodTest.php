<?php

namespace Tests\Unit;

use App\Services\Format\IndonesianPeriod;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IndonesianPeriodTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function periods(): array
    {
        return [
            'satu bulan' => ['2026-10-02', '2026-10-28', 'Oktober 2026'],
            'beda bulan, satu tahun' => ['2026-06-28', '2026-07-03', 'Juni sd Juli 2026'],
            'beda tahun' => ['2026-12-20', '2027-01-05', 'Desember 2026 sd Januari 2027'],
            'urutan terbalik' => ['2026-07-03', '2026-06-28', 'Juni sd Juli 2026'],
            'mei dan agustus' => ['2026-05-01', '2026-08-31', 'Mei sd Agustus 2026'],
        ];
    }

    #[DataProvider('periods')]
    public function test_formats_month_range_in_indonesian(string $start, string $end, string $expected): void
    {
        $this->assertSame($expected, IndonesianPeriod::between(Carbon::parse($start), Carbon::parse($end)));
    }
}
