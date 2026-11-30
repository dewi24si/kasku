<?php

namespace App;

/**
 * Status reimburse. Untuk transaksi: Belum diajukan / Diajukan / Selesai (dibaca dari pengajuannya).
 * Untuk pengajuan: Diajukan / Selesai / Dibatalkan.
 */
enum ReimburseStatus: string
{
    case BelumDiajukan = 'belum_diajukan';
    case Diajukan = 'diajukan';
    case Selesai = 'selesai';
    case Dibatalkan = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::BelumDiajukan => 'Belum diajukan',
            self::Diajukan => 'Diajukan',
            self::Selesai => 'Selesai',
            self::Dibatalkan => 'Dibatalkan',
        };
    }
}
