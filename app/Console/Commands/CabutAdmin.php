<?php

namespace App\Console\Commands;

use App\Models\User;
use App\UserRole;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('kasku:cabut-admin {email : Email akun Super Admin} {--force : Lewati pertanyaan konfirmasi}')]
#[Description('Cabut peran Super Admin dari akun Kasku (akun kembali menjadi pengguna biasa)')]
class CabutAdmin extends Command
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

        if (! $user->isSuperAdmin()) {
            $this->info("{$user->name} ({$user->email}) bukan Super Admin, tidak ada yang diubah.");

            return self::SUCCESS;
        }

        $this->line("Akun: {$user->name} ({$user->email})");
        $this->line('Proyek tim dan transaksinya tetap ada, tapi akun ini tidak bisa membuka halaman Admin lagi.');

        if (! $this->option('force') && ! $this->confirm('Cabut peran Super Admin dari akun ini?')) {
            $this->warn('Dibatalkan. Peran akun tidak diubah.');

            return self::FAILURE;
        }

        $user->forceFill(['role' => UserRole::User])->save();

        $this->info("Peran Super Admin {$user->name} sudah dicabut.");

        return self::SUCCESS;
    }
}
