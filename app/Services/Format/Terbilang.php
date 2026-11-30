<?php

namespace App\Services\Format;

use InvalidArgumentException;

class Terbilang
{
    private const DIGITS = ['', 'satu', 'dua', 'tiga', 'empat', 'lima', 'enam', 'tujuh', 'delapan', 'sembilan', 'sepuluh', 'sebelas'];

    /**
     * @var array<int, string>
     */
    private const SCALES = [
        1_000_000_000_000 => 'triliun',
        1_000_000_000 => 'miliar',
        1_000_000 => 'juta',
    ];

    /**
     * Ubah bilangan bulat menjadi kata Bahasa Indonesia, misalnya 1.250.000 menjadi "satu juta dua ratus lima puluh ribu".
     */
    public static function convert(int $number): string
    {
        if ($number < 0) {
            return 'minus '.self::convert(abs($number));
        }

        if ($number === 0) {
            return 'nol';
        }

        if ($number >= 1_000_000_000_000_000) {
            throw new InvalidArgumentException('Bilangan terlalu besar untuk diubah menjadi terbilang.');
        }

        return trim(preg_replace('/\s+/', ' ', self::words($number)));
    }

    /**
     * Terbilang untuk nominal uang dengan huruf depan kapital, misalnya "Tujuh puluh lima ribu rupiah".
     */
    public static function rupiah(int $amount): string
    {
        return ucfirst(self::convert($amount)).' rupiah';
    }

    private static function words(int $number): string
    {
        if ($number < 12) {
            return self::DIGITS[$number];
        }

        if ($number < 20) {
            return self::words($number - 10).' belas';
        }

        if ($number < 100) {
            return self::words(intdiv($number, 10)).' puluh '.self::words($number % 10);
        }

        if ($number < 200) {
            return 'seratus '.self::words($number - 100);
        }

        if ($number < 1_000) {
            return self::words(intdiv($number, 100)).' ratus '.self::words($number % 100);
        }

        if ($number < 2_000) {
            return 'seribu '.self::words($number - 1_000);
        }

        if ($number < 1_000_000) {
            return self::words(intdiv($number, 1_000)).' ribu '.self::words($number % 1_000);
        }

        foreach (self::SCALES as $scale => $name) {
            if ($number >= $scale) {
                return self::words(intdiv($number, $scale))." {$name} ".self::words($number % $scale);
            }
        }

        return '';
    }
}
