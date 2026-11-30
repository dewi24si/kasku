<?php

namespace App\Models;

use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Dua jenis proyek:
 * - Proyek pribadi (is_team = false): milik user_id, hanya terlihat dan dipakai pemiliknya, tidak pernah terlihat admin.
 * - Proyek tim (is_team = true): dibuat super admin (user_id = created_by = admin), dipakai anggotanya (project_members).
 */
#[Fillable(['user_id', 'name', 'client', 'code', 'is_active', 'is_team', 'created_by'])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    /**
     * Label yang ditempel di belakang nama proyek tim pada pilihan proyek (form, Mode Proyek, chip, AI).
     */
    public const TEAM_SUFFIX = ' (tim)';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_team' => 'boolean',
        ];
    }

    /**
     * Proyek yang belum diarsipkan, untuk pilihan transaksi baru.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function team(Builder $query): void
    {
        $query->where('is_team', true);
    }

    /**
     * Proyek pribadi milik user ini (bukan proyek tim, walaupun user_id-nya sama).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function personalOf(Builder $query, User $user): void
    {
        $query->where('is_team', false)->where('user_id', $user->id);
    }

    /**
     * Proyek yang boleh dipasang user ini di transaksinya: proyek pribadinya + proyek tim tempat dia menjadi anggota.
     * Satu-satunya definisi "proyek yang bisa dipakai"; tambahkan active() untuk transaksi baru.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function usableBy(Builder $query, User $user): void
    {
        $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->where('is_team', false)->where('user_id', $user->id))
            ->orWhere(fn (Builder $query) => $query->where('is_team', true)
                ->whereHas('members', fn (Builder $query) => $query->whereKey($user->id))));
    }

    /**
     * Proyek yang boleh dibaca user ini (filter, ringkasan, nama di riwayat): yang bisa dipakai, ditambah proyek tim
     * yang pernah dia pakai sebelum dikeluarkan, supaya transaksi lamanya tetap bisa ditanyakan.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        $query->where(fn (Builder $query) => $query
            ->usableBy($user)
            ->orWhere(fn (Builder $query) => $query->where('is_team', true)
                ->whereHas('transactions', fn (Builder $query) => $query->where('user_id', $user->id))));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Anggota proyek tim. Proyek pribadi tidak punya anggota.
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'project_members')->withTimestamps();
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function reimbursements(): HasMany
    {
        return $this->hasMany(Reimbursement::class);
    }

    public function hasMember(User $user): bool
    {
        return $this->is_team && $this->members()->whereKey($user->id)->exists();
    }

    /**
     * Apakah user ini boleh memasang proyek ini di transaksinya (tanpa melihat status arsip).
     */
    public function isUsableBy(User $user): bool
    {
        return $this->is_team ? $this->hasMember($user) : $this->user_id === $user->id;
    }

    /**
     * Nama untuk pilihan proyek, dengan label "(tim)" untuk proyek tim.
     */
    public function optionLabel(): string
    {
        return $this->name.($this->is_team ? self::TEAM_SUFFIX : '');
    }

    /**
     * Client dan kode proyek digabung, misalnya "BPBD Riau · PRJ-07". Null kalau keduanya kosong.
     */
    public function clientAndCode(): ?string
    {
        $parts = array_filter([$this->client, $this->code], 'filled');

        return $parts === [] ? null : implode(' · ', $parts);
    }
}
