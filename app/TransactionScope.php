<?php

namespace App;

/**
 * Lingkup transaksi: keuangan pribadi atau transaksi proyek/reimburse (uang kantor).
 * Definisi "transaksi proyek" ada di Transaction::scopeProjectRelated().
 */
enum TransactionScope: string
{
    case Pribadi = 'pribadi';
    case Proyek = 'proyek';
    case Semua = 'semua';

    public function label(): string
    {
        return match ($this) {
            self::Pribadi => 'Pribadi',
            self::Proyek => 'Proyek',
            self::Semua => 'Semua',
        };
    }

    /**
     * Nilai dari URL/argumen AI. Kosong atau tidak dikenal dianggap $default.
     */
    public static function fromInput(?string $value, self $default = self::Pribadi): self
    {
        return self::tryFrom((string) $value) ?? $default;
    }
}
