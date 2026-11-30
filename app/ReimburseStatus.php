<?php

namespace App;

/**
 * Status reimburse sebuah pengeluaran (Dibatalkan hanya dipakai untuk pengajuan, bukan untuk transaksi). Tidak disimpan di kolom sendiri, tapi dibaca dari data
 * (is_reimbursable, reimbursement_id, submitted_at, reimbursed_at).
 */
enum ReimburseStatus: string
{
    case BelumDiajukan = 'belum_diajukan';
    case Diajukan = 'diajukan';
    case SudahDiganti = 'sudah_diganti';
    case Dibatalkan = 'dibatalkan';

    public function label(): string
    {
        return match ($this) {
            self::BelumDiajukan => 'Belum diajukan',
            self::Diajukan => 'Diajukan',
            self::SudahDiganti => 'Sudah diganti',
            self::Dibatalkan => 'Dibatalkan',
        };
    }
}
