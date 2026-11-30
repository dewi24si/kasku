<?php

namespace App\Models;

use App\ReimburseStatus;
use App\TransactionType;
use Database\Factories\ReimbursementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

#[Fillable(['user_id', 'code', 'submitted_at', 'reimbursed_at', 'cancelled_at', 'cancelled_snapshot', 'note'])]
class Reimbursement extends Model
{
    /** @use HasFactory<ReimbursementFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
            'reimbursed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancelled_snapshot' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Pengeluaran yang tercakup di pengajuan ini (kosong setelah pengajuan dibatalkan).
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class)->where('type', TransactionType::Pengeluaran);
    }

    /**
     * Transaksi pemasukan "Penggantian reimburse", satu per proyek, dibuat saat pengajuan ditandai sudah diganti.
     */
    public function incomeTransactions(): HasMany
    {
        return $this->hasMany(Transaction::class)->where('type', TransactionType::Pemasukan);
    }

    public function isReimbursed(): bool
    {
        return $this->reimbursed_at !== null;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function status(): ReimburseStatus
    {
        return match (true) {
            $this->isCancelled() => ReimburseStatus::Dibatalkan,
            $this->isReimbursed() => ReimburseStatus::SudahDiganti,
            default => ReimburseStatus::Diajukan,
        };
    }

    /**
     * Pengeluaran pengajuan ini untuk laporan. Pengajuan yang dibatalkan dibangun ulang dari snapshot
     * (model tidak disimpan), jadi laporannya tetap sama seperti saat diajukan walaupun transaksinya sudah dilepas.
     *
     * @return Collection<int, Transaction>
     */
    public function reportTransactions(): Collection
    {
        if (! $this->isCancelled()) {
            return $this->transactions()
                ->with(['category', 'project', 'reimbursement', 'items' => fn ($query) => $query->orderBy('id')])
                ->orderBy('transaction_date')
                ->orderBy('id')
                ->get();
        }

        $rows = collect($this->cancelled_snapshot['transactions'] ?? []);
        $projects = Project::query()->where('user_id', $this->user_id)->whereKey($rows->pluck('project_id')->filter()->unique())->get()->keyBy('id');
        $items = TransactionItem::query()->whereIn('transaction_id', $rows->pluck('id'))->orderBy('id')->get()->groupBy('transaction_id');

        return $rows->map(function (array $row) use ($projects, $items): Transaction {
            $transaction = (new Transaction)->forceFill([
                'id' => $row['id'],
                'user_id' => $this->user_id,
                'type' => TransactionType::Pengeluaran,
                'amount' => $row['amount'],
                'description' => $row['description'],
                'transaction_date' => $row['transaction_date'],
                'receipt_path' => $row['receipt_path'] ?? null,
                'project_id' => $row['project_id'],
                'is_reimbursable' => true,
                'reimbursement_id' => $this->id,
            ]);

            $project = $row['project_id'] === null ? null
                : ($projects->get($row['project_id']) ?? (new Project)->forceFill(['id' => $row['project_id'], 'name' => $row['project_name'], 'client' => $row['project_client'] ?? null, 'code' => $row['project_code'] ?? null]));

            return $transaction
                ->setRelation('category', (new Category)->forceFill(['name' => $row['category_name']]))
                ->setRelation('project', $project)
                ->setRelation('reimbursement', $this)
                ->setRelation('items', $items->get($row['id'], new Collection));
        })->sortBy([['transaction_date', 'asc'], ['id', 'asc']])->values();
    }

    /**
     * Jumlah transaksi dan total untuk riwayat pengajuan, dari snapshot kalau sudah dibatalkan.
     *
     * @return array{count: int, total: int, projects: list<string>}
     */
    public function historySummary(): array
    {
        if ($this->isCancelled()) {
            $rows = collect($this->cancelled_snapshot['transactions'] ?? []);
            $projects = $rows->map(fn (array $row): string => $row['project_name'] ?? 'Tanpa proyek');
        } else {
            $rows = $this->transactions;
            $projects = $rows->map(fn (Transaction $transaction): string => $transaction->project?->name ?? 'Tanpa proyek');
        }

        return [
            'count' => $rows->count(),
            'total' => (int) ($this->isCancelled() ? ($this->cancelled_snapshot['total'] ?? 0) : $rows->sum('amount')),
            'projects' => $projects->unique()->sort()->values()->all(),
        ];
    }

    /**
     * Kode pengajuan berikutnya untuk bulan tersebut, format RB-YYYYMM-NNN. Menghitung semua pengajuan bulan itu,
     * termasuk yang dibatalkan, jadi kode tidak pernah dipakai ulang.
     */
    public static function nextCodeFor(User $user, Carbon $date): string
    {
        $prefix = 'RB-'.$date->format('Ym').'-';

        $lastCode = self::query()
            ->where('user_id', $user->id)
            ->where('code', 'like', $prefix.'%')
            ->orderByDesc('code')
            ->lockForUpdate()
            ->value('code');

        $nextNumber = $lastCode === null ? 1 : ((int) substr($lastCode, strlen($prefix))) + 1;

        return $prefix.str_pad((string) $nextNumber, 3, '0', STR_PAD_LEFT);
    }
}
