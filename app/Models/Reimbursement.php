<?php

namespace App\Models;

use App\ReimburseStatus;
use App\SettlementType;
use App\TransactionType;
use Database\Factories\ReimbursementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Satu pengajuan (laporan EXPENSE / ECF) ke kantor dengan sistem uang pegangan:
 * KREDIT = uang masuk (pemasukan proyek + sisa periode sebelumnya), DEBET = pengeluaran, SISA = KREDIT - DEBET.
 */
#[Fillable([
    'user_id', 'project_id', 'code', 'submitted_at', 'carried_in_amount', 'carried_from_reimbursement_id',
    'settled_at', 'settlement_type', 'cancelled_at', 'cancelled_snapshot', 'note',
])]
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
            'settled_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancelled_snapshot' => 'array',
            'carried_in_amount' => 'integer',
            'settlement_type' => SettlementType::class,
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Proyek laporan ini. Null untuk "Tanpa proyek" atau pengajuan lama yang berisi beberapa proyek.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Pengajuan sebelumnya yang sisanya dibawa ke laporan ini sebagai baris KREDIT pembuka.
     */
    public function carriedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'carried_from_reimbursement_id');
    }

    /**
     * Semua baris laporan: pengeluaran (DEBET) dan pemasukan proyek (KREDIT). Kosong setelah dibatalkan.
     */
    public function items(): HasMany
    {
        return $this->hasMany(Transaction::class)->where('reimbursement_role', Transaction::ROLE_ITEM);
    }

    /**
     * Baris DEBET (pengeluaran) di laporan ini.
     */
    public function transactions(): HasMany
    {
        return $this->items()->where('type', TransactionType::Pengeluaran);
    }

    /**
     * Baris KREDIT (pemasukan proyek) di laporan ini.
     */
    public function creditItems(): HasMany
    {
        return $this->items()->where('type', TransactionType::Pemasukan);
    }

    /**
     * Transaksi penyelesaian otomatis: penggantian kekurangan dari kantor atau pengembalian sisa ke kantor.
     */
    public function settlementTransactions(): HasMany
    {
        return $this->hasMany(Transaction::class)->where('reimbursement_role', Transaction::ROLE_SETTLEMENT);
    }

    public function isSettled(): bool
    {
        return $this->settled_at !== null;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function status(): ReimburseStatus
    {
        return match (true) {
            $this->isCancelled() => ReimburseStatus::Dibatalkan,
            $this->isSettled() => ReimburseStatus::Selesai,
            default => ReimburseStatus::Diajukan,
        };
    }

    /**
     * Keterangan penyelesaian, misalnya "Diganti kantor". Null kalau belum selesai.
     */
    public function settlementLabel(): ?string
    {
        return $this->isSettled() ? $this->settlement_type?->label() : null;
    }

    /**
     * Apakah sisa pengajuan ini sudah dipakai sebagai baris pembuka laporan lain yang masih aktif.
     */
    public function carriedForwardIsUsed(): bool
    {
        return self::query()
            ->where('carried_from_reimbursement_id', $this->id)
            ->whereNull('cancelled_at')
            ->exists();
    }

    /**
     * Pengajuan terakhir yang sudah diselesaikan untuk proyek ini, kalau penyelesaiannya "dibawa ke periode
     * berikutnya" dan sisanya belum dipakai laporan lain yang aktif.
     */
    public static function pendingCarryFor(User $user, ?int $projectId): ?self
    {
        $latest = self::query()
            ->where('user_id', $user->id)
            ->where('project_id', $projectId)
            ->whereNull('cancelled_at')
            ->whereNotNull('settled_at')
            ->latest('settled_at')
            ->latest('id')
            ->first();

        if ($latest === null || $latest->settlement_type !== SettlementType::CarriedForward || $latest->carriedForwardIsUsed()) {
            return null;
        }

        return $latest->balance() > 0 ? $latest : null;
    }

    /**
     * SISA = sisa periode sebelumnya + total KREDIT - total DEBET.
     */
    public function balance(): int
    {
        $rows = $this->reportTransactions();

        return $this->carried_in_amount
            + (int) $rows->where('type', TransactionType::Pemasukan)->sum('amount')
            - (int) $rows->where('type', TransactionType::Pengeluaran)->sum('amount');
    }

    /**
     * Baris laporan pengajuan ini, urut tanggal lalu waktu dibuat. Pengajuan yang dibatalkan dibangun ulang dari
     * snapshot (model tidak disimpan), jadi laporannya tetap sama seperti saat diajukan walaupun transaksinya sudah dilepas.
     *
     * @return Collection<int, Transaction>
     */
    public function reportTransactions(): Collection
    {
        if (! $this->isCancelled()) {
            if ($this->relationLoaded('items')) {
                return $this->items->sortBy([['transaction_date', 'asc'], ['created_at', 'asc'], ['id', 'asc']])->values();
            }

            return $this->items()
                ->with(['category', 'project', 'reimbursement', 'items' => fn ($query) => $query->orderBy('id')])
                ->orderBy('transaction_date')
                ->orderBy('created_at')
                ->orderBy('id')
                ->get();
        }

        $rows = collect($this->cancelled_snapshot['transactions'] ?? []);
        $projects = Project::query()->where('user_id', $this->user_id)->whereKey($rows->pluck('project_id')->filter()->unique())->get()->keyBy('id');
        $items = TransactionItem::query()->whereIn('transaction_id', $rows->pluck('id'))->orderBy('id')->get()->groupBy('transaction_id');

        return $rows->map(function (array $row) use ($projects, $items): Transaction {
            $type = TransactionType::tryFrom($row['type'] ?? '') ?? TransactionType::Pengeluaran;

            $transaction = (new Transaction)->forceFill([
                'id' => $row['id'],
                'user_id' => $this->user_id,
                'type' => $type,
                'amount' => $row['amount'],
                'description' => $row['description'],
                'transaction_date' => $row['transaction_date'],
                'receipt_path' => $row['receipt_path'] ?? null,
                'project_id' => $row['project_id'],
                'is_reimbursable' => $type === TransactionType::Pengeluaran,
                'reimbursement_id' => $this->id,
                'reimbursement_role' => Transaction::ROLE_ITEM,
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
     * Ringkasan untuk riwayat pengajuan, dari snapshot kalau sudah dibatalkan.
     *
     * @return array{count: int, debit: int, credit: int, carried_in: int, balance: int, projects: list<string>}
     */
    public function historySummary(): array
    {
        $rows = $this->reportTransactions();
        $debit = (int) $rows->where('type', TransactionType::Pengeluaran)->sum('amount');
        $credit = (int) $rows->where('type', TransactionType::Pemasukan)->sum('amount');

        return [
            'count' => $rows->count(),
            'debit' => $debit,
            'credit' => $credit,
            'carried_in' => $this->carried_in_amount,
            'balance' => $this->carried_in_amount + $credit - $debit,
            'projects' => $rows->toBase()->map(fn (Transaction $transaction): string => $transaction->project?->name ?? 'Tanpa proyek')
                ->whenEmpty(fn (Collection $names) => $names->push($this->project?->name ?? 'Tanpa proyek'))
                ->unique()->sort()->values()->all(),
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
