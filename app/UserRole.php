<?php

namespace App;

/**
 * Peran akun. Super admin hanya bisa dibuat lewat command kasku:jadikan-admin, tidak pernah lewat UI atau pendaftaran.
 */
enum UserRole: string
{
    case User = 'user';
    case SuperAdmin = 'super_admin';

    public function label(): string
    {
        return match ($this) {
            self::User => 'Pengguna',
            self::SuperAdmin => 'Super Admin',
        };
    }
}
