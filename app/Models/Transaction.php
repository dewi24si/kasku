<?php

namespace App\Models;

use App\ReimburseStatus;
use App\TransactionSource;
use App\TransactionType;
use BackedEnum;
use Database\Factories\TransactionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['user_id', 'category_id', 'type', 'amount', 'description', 'transaction_date', 'source', 'chat_message_id', 'receipt_path', 'recurring_transaction_id', 'is_reimbursable', 'reimbursement_id', 'project_id'])]
class Transaction extends Model
{
    /** @use HasFactory<TransactionFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Disk privat untuk foto struk. File hanya bisa diambil lewat route ber-auth (ReceiptPhotoController).
     */
    public const RECEIPT_DISK = 'local';

    /**
     * Kolom yang tidak boleh diubah selama pengeluaran masuk pengajuan reimburse (Diajukan/Sudah diganti).
     */
    public const REIMBURSE_LOCKED_ATTRIBUTES = ['type', 'amount', 'project_id', 'is_reimbursable'];

    /**
     * Aturan reimburse yang selalu berlaku, dari mana pun transaksi disimpan (form, AI, seeder):
     * pemasukan tidak pernah reimburse, dan pengeluaran yang diberi proyek otomatis reimburse.
     */
    protected static function booted(): void
    {
        static::saving(function (Transaction $transaction): void {
            if ($transaction->type === TransactionType::Pemasukan) {
                $transaction->is_reimbursable = false;
            } elseif ($transaction->project_id !== null) {
                $transaction->is_reimbursable = true;
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => TransactionType::class,
            'source' => TransactionSource::class,
            'amount' => 'integer',
            'transaction_date' => 'date',
            'is_reimbursable' => 'boolean',
        ];
    }

    /**
     * Apply the transaction history filters (search, type, category, period).
     *
     * @param  Builder<self>  $query
     * @param  array{search?: string|null, type?: string|null, category_id?: int|string|null, period?: string|null}  $filters
     */
    #[Scope]
    protected function filter(Builder $query, array $filters): void
    {
        $search = $filters['search'] ?? null;
        $type = $filters['type'] ?? null;
        $categoryId = $filters['category_id'] ?? null;
        $period = $filters['period'] ?? null;

        $query
            ->when(filled($search), fn (Builder $query) => $query->where('description', 'like', '%'.$search.'%'))
            ->when(filled($type), fn (Builder $query) => $query->where('type', $type))
            ->when(filled($categoryId), fn (Builder $query) => $query->where('category_id', $categoryId))
            ->when(filled($period), function (Builder $query) use ($period): void {
                [$year, $month] = explode('-', $period);
                $query->whereYear('transaction_date', $year)->whereMonth('transaction_date', $month);
            });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function chatMessage(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class);
    }

    public function recurringTransaction(): BelongsTo
    {
        return $this->belongsTo(RecurringTransaction::class);
    }

    /**
     * Daftar barang yang terbaca dari foto struk.
     */
    public function items(): HasMany
    {
        return $this->hasMany(TransactionItem::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function reimbursement(): BelongsTo
    {
        return $this->belongsTo(Reimbursement::class);
    }

    /**
     * Pengeluaran reimburse yang belum masuk pengajuan mana pun.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unsubmittedReimbursable(Builder $query): void
    {
        $query->where('type', TransactionType::Pengeluaran)
            ->where('is_reimbursable', true)
            ->whereNull('reimbursement_id');
    }

    /**
     * Status reimburse pengeluaran ini, atau null kalau bukan pengeluaran reimburse.
     */
    public function reimburseStatus(): ?ReimburseStatus
    {
        if ($this->type !== TransactionType::Pengeluaran || ! $this->is_reimbursable) {
            return null;
        }

        if ($this->reimbursement_id === null) {
            return ReimburseStatus::BelumDiajukan;
        }

        return $this->reimbursement?->status() ?? ReimburseStatus::BelumDiajukan;
    }

    /**
     * Alasan transaksi ini dikunci oleh pengajuan reimburse, atau null kalau bebas diubah/dihapus.
     * Nominal, tipe, dan proyeknya tidak boleh diubah, dan transaksinya tidak boleh dihapus.
     */
    public function reimburseLockReason(): ?string
    {
        if ($this->reimbursement_id === null || $this->reimbursement === null || $this->reimbursement->isCancelled()) {
            return null;
        }

        $code = $this->reimbursement->code;

        if ($this->type === TransactionType::Pemasukan) {
            return "Transaksi ini adalah penggantian reimburse {$code}. Batalkan status \"sudah diganti\" di halaman Reimburse kalau ingin mengubah atau menghapusnya.";
        }

        return $this->reimbursement->isReimbursed()
                ? "Transaksi ini sudah diganti kantor lewat pengajuan {$code}. Batalkan dulu status \"sudah diganti\" lalu batalkan pengajuannya di halaman Reimburse sebelum mengubah nominal/proyek atau menghapusnya."
                : "Transaksi ini sedang diajukan di laporan reimburse {$code}. Batalkan dulu pengajuannya di halaman Reimburse sebelum mengubah nominal/proyek atau menghapusnya.";
    }

    /**
     * Apakah perubahan ini menyentuh kolom yang dikunci oleh pengajuan reimburse (tipe, nominal, proyek, tanda reimburse).
     *
     * @param  array<string, mixed>  $changes
     */
    public function changesLockedReimburseAttributes(array $changes): bool
    {
        foreach (self::REIMBURSE_LOCKED_ATTRIBUTES as $attribute) {
            if (array_key_exists($attribute, $changes)
                && $this->comparableValue($this->getAttribute($attribute)) !== $this->comparableValue($changes[$attribute])) {
                return true;
            }
        }

        return false;
    }

    private function comparableValue(mixed $value): string
    {
        return match (true) {
            $value instanceof BackedEnum => (string) $value->value,
            is_bool($value) => (string) (int) $value,
            default => (string) $value,
        };
    }

    public function hasReceiptPhoto(): bool
    {
        return filled($this->receipt_path);
    }
}
