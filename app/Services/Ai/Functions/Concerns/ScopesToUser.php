<?php

namespace App\Services\Ai\Functions\Concerns;

use App\Models\Project;
use App\Models\User;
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
     * Proyek aktif milik user, dengan pesan Bahasa Indonesia untuk dibalas ke user. $alsoAllowProjectId mengizinkan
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
                    ->where('user_id', $user->id)
                    ->whereKey($value)
                    ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', $alsoAllowProjectId))
                    ->exists();

                if (! $exists) {
                    $fail('Proyek itu tidak ada di daftar proyek aktifmu. Tambahkan dulu proyeknya di halaman Reimburse, lalu coba lagi.');
                }
            },
        ];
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
