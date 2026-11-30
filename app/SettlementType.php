<?php

namespace App;

/**
 * Cara sebuah pengajuan (laporan EXPENSE) diselesaikan, ditentukan oleh SISA = total KREDIT - total DEBET.
 */
enum SettlementType: string
{
    /** SISA < 0: kantor mengganti kekurangan (dibuat pemasukan penyelesaian). */
    case Reimbursed = 'reimbursed';

    /** SISA > 0: sisa uang pegangan dikembalikan ke kantor (dibuat pengeluaran penyelesaian). */
    case Returned = 'returned';

    /** SISA > 0: sisa dibawa sebagai baris pembuka laporan berikutnya untuk proyek yang sama. */
    case CarriedForward = 'carried_forward';

    /** SISA = 0: langsung selesai. */
    case Balanced = 'balanced';

    public function label(): string
    {
        return match ($this) {
            self::Reimbursed => 'Diganti kantor',
            self::Returned => 'Sisa dikembalikan',
            self::CarriedForward => 'Sisa dibawa ke periode berikutnya',
            self::Balanced => 'Lunas',
        };
    }

    /**
     * Pilihan penyelesaian yang sah untuk nilai SISA tertentu.
     *
     * @return list<self>
     */
    public static function optionsFor(int $balance): array
    {
        return match (true) {
            $balance < 0 => [self::Reimbursed],
            $balance > 0 => [self::Returned, self::CarriedForward],
            default => [self::Balanced],
        };
    }
}
