<?php

namespace App\Services\Ai\Functions\Concerns;

use App\Models\Project;
use App\Models\User;
use App\TransactionScope;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

trait ScopesToUser
{
    /**
     * @return array{0: string, 1: Exists}
     */
    protected function categoryRule(User $user, ?string $type = null): array
    {
        $rule = Rule::exists('categories', 'id')->where(function ($query) use ($user) {
            $query->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $user->id));
        });

        if ($type !== null) {
            $rule->where('type', $type);
        }

        return ['integer', $rule];
    }

    /**
     * Proyek aktif yang boleh dipakai user (pribadi + proyek tim tempat dia jadi anggota), dengan pesan Bahasa Indonesia untuk dibalas ke user. $alsoAllowProjectId mengizinkan
     * proyek arsip yang sudah terpasang di transaksi yang sedang diubah.
     *
     * @return array{0: string, 1: Closure}
     */
    protected function activeProjectRule(User $user, ?int $alsoAllowProjectId = null): array
    {
        return [
            'integer',
            function (string $attribute, mixed $value, Closure $fail) use ($user, $alsoAllowProjectId): void {
                $exists = Project::query()
                    ->whereKey($value)
                    ->where(fn ($query) => $query
                        ->where(fn ($query) => $query->usableBy($user)->active())
                        ->orWhere('id', $alsoAllowProjectId))
                    ->exists();

                if (! $exists) {
                    $fail('Proyek itu tidak ada di daftar proyek aktifmu. Tambahkan dulu proyeknya di halaman Reimburse, lalu coba lagi.');
                }
            },
        ];
    }

    /**
     * Proyek yang boleh dibaca user, termasuk yang sudah diarsipkan dan proyek tim yang pernah dia pakai
     * (untuk pertanyaan/ringkasan, bukan untuk mencatat). Ringkasannya tetap hanya menghitung transaksi user sendiri.
     *
     * @return array{0: string, 1: Closure}
     */
    protected function ownedProjectRule(User $user): array
    {
        return [
            'integer',
            function (string $attribute, mixed $value, Closure $fail) use ($user): void {
                if (! Project::query()->visibleTo($user)->whereKey($value)->exists()) {
                    $fail('Proyek itu tidak ada di daftar proyekmu.');
                }
            },
        ];
    }

    /**
     * Lingkup transaksi (pribadi/proyek/semua) untuk fungsi ringkasan, grafik, dan cek budget.
     *
     * @return array<int, mixed>
     */
    protected function transactionScopeRules(): array
    {
        return ['sometimes', 'nullable', Rule::enum(TransactionScope::class)];
    }

    /**
     * Lingkup dari argumen AI. Kalau project_id diisi, otomatis lingkup proyek (hanya proyek itu).
     *
     * @param  array<string, mixed>  $args
     */
    protected function transactionScopeFrom(array $args): TransactionScope
    {
        if (! empty($args['project_id'])) {
            return TransactionScope::Proyek;
        }

        return TransactionScope::fromInput($args['scope'] ?? null);
    }

    /**
     * Keterangan lingkup untuk judul kartu dan balasan AI, misalnya "pribadi" atau "proyek Command Center Lanud".
     *
     * @param  array<string, mixed>  $args
     */
    protected function transactionScopeDescription(User $user, array $args, TransactionScope $scope): string
    {
        if (! empty($args['project_id'])) {
            return 'proyek '.Project::query()->visibleTo($user)->whereKey($args['project_id'])->value('name');
        }

        return match ($scope) {
            TransactionScope::Pribadi => 'pribadi',
            TransactionScope::Proyek => 'semua proyek',
            TransactionScope::Semua => 'semua transaksi (pribadi + proyek)',
        };
    }

    /**
     * @return array{0: string, 1: Exists}
     */
    protected function ownedTransactionRule(User $user): array
    {
        return [
            'integer',
            Rule::exists('transactions', 'id')->where('user_id', $user->id)->withoutTrashed(),
        ];
    }
}
