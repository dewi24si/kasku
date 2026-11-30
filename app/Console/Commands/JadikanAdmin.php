<?php

namespace App\Console\Commands;

use App\Models\User;
use App\UserRole;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('kasku:jadikan-admin {email : Email akun Kasku yang sudah terdaftar} {--force : Lewati pertanyaan konfirmasi}')]
#[Description('Jadikan akun Kasku sebagai Super Admin (bisa melihat transaksi proyek tim, tidak pernah data pribadi anggota)')]
class JadikanAdmin extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $email = trim((string) $this->argument('email'));
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("Akun dengan email {$email} tidak ditemukan.");

            return self::FAILURE;
        }

        if ($user->isSuperAdmin()) {
            $this->info("{$user->name} ({$user->email}) sudah menjadi Super Admin.");

            return self::SUCCESS;
        }

        $this->line("Akun: {$user->name} ({$user->email})");
        $this->line('Super Admin bisa mengelola proyek tim dan melihat transaksi proyek tim semua anggotanya.');

        if (! $this->option('force') && ! $this->confirm('Jadikan akun ini Super Admin?')) {
            $this->warn('Dibatalkan. Peran akun tidak diubah.');

            return self::FAILURE;
        }

        $user->forceFill(['role' => UserRole::SuperAdmin])->save();

        $this->info("{$user->name} sekarang Super Admin.");

        return self::SUCCESS;
    }
}
