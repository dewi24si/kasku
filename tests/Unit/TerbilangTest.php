<?php

namespace Tests\Unit;

use App\Services\Format\Terbilang;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TerbilangTest extends TestCase
{
    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function numbers(): array
    {
        return [
            'nol' => [0, 'nol'],
            'satu' => [1, 'satu'],
            'sepuluh' => [10, 'sepuluh'],
            'sebelas' => [11, 'sebelas'],
            'belasan' => [15, 'lima belas'],
            'puluhan' => [20, 'dua puluh'],
            'puluhan dan satuan' => [45, 'empat puluh lima'],
            'seratus' => [100, 'seratus'],
            'seratus lebih' => [111, 'seratus sebelas'],
            'ratusan' => [999, 'sembilan ratus sembilan puluh sembilan'],
            'seribu' => [1000, 'seribu'],
            'seribu lebih' => [1500, 'seribu lima ratus'],
            'ribuan' => [75000, 'tujuh puluh lima ribu'],
            'seratus ribu' => [100000, 'seratus ribu'],
            'ratusan ribu' => [345500, 'tiga ratus empat puluh lima ribu lima ratus'],
            'satu juta' => [1000000, 'satu juta'],
            'jutaan' => [1250000, 'satu juta dua ratus lima puluh ribu'],
            'seratus juta lebih' => [101001001, 'seratus satu juta seribu satu'],
            'miliar' => [2000000000, 'dua miliar'],
            'triliun' => [3000000000005, 'tiga triliun lima'],
        ];
    }

    #[DataProvider('numbers')]
    public function test_converts_number_to_indonesian_words(int $number, string $expected): void
    {
        $this->assertSame($expected, Terbilang::convert($number));
    }

    public function test_formats_rupiah_with_capital_letter(): void
    {
        $this->assertSame('Tujuh puluh lima ribu rupiah', Terbilang::rupiah(75000));
        $this->assertSame('Nol rupiah', Terbilang::rupiah(0));
    }

    public function test_negative_numbers_are_prefixed_with_minus(): void
    {
        $this->assertSame('minus dua ribu', Terbilang::convert(-2000));
    }
}
