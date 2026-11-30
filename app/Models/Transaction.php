<?php

namespace App\Models;

use App\ReimburseStatus;
use App\TransactionScope;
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

#[Fillable(['user_id', 'category_id', 'type', 'amount', 'description', 'transaction_date', 'source', 'chat_message_id', 'receipt_path', 'recurring_transaction_id', 'is_reimbursable', 'reimbursement_id', 'reimbursement_role', 'project_id'])]
class Transaction extends Model
{
    /** @use HasFactory<TransactionFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Disk privat untuk foto struk. File hanya bisa diambil lewat route ber-auth (ReceiptPhotoController).
     */
    public const RECEIPT_DISK = 'local';

    /**
     * Peran transaksi di pengajuan: baris laporan (pengeluaran = DEBET, pemasukan proyek = KREDIT).
     */
    public const ROLE_ITEM = 'item';

    /**
     * Peran transaksi di pengajuan: transaksi penyelesaian otomatis (penggantian kekurangan / pengembalian sisa).
     */
    public const ROLE_SETTLEMENT = 'settlement';

    /**
     * Kolom yang tidak boleh diubah selama transaksi masuk pengajuan aktif (Diajukan/Selesai).
     */
    public const REIMBURSE_LOCKED_ATTRIBUTES = ['type', 'amount', 'project_id', 'is_reimbursable'];

    /**
     * Aturan reimburse yang selalu berlaku, dari mana pun transaksi disimpan (form, AI, seeder):
     * pemasukan dan transaksi penyelesaian tidak pernah reimburse, pengeluaran yang diberi proyek otomatis reimburse,
     * dan transaksi yang masuk pengajuan tanpa peran dianggap baris laporan.
     */
    protected static function booted(): void
    {
        static::saving(function (Transaction $transaction): void {
            if ($transaction->reimbursement_id === null) {
                $transaction->reimbursement_role = null;
            } elseif ($transaction->reimbursement_role === null) {
                $transaction->reimbursement_role = self::ROLE_ITEM;
            }

            if ($transaction->type === TransactionType::Pemasukan || $transaction->reimbursement_role === self::ROLE_SETTLEMENT) {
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
     * Transaksi proyek/reimburse (uang kantor): punya proyek, ditandai reimburse, atau transaksi penyelesaian
     * pengajuan (penggantian kekurangan / pengembalian sisa). Satu-satunya tempat definisi ini ditulis.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function projectRelated(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereNotNull('project_id')
            ->orWhere('is_reimbursable', true)
            ->orWhere('reimbursement_role', self::ROLE_SETTLEMENT));
    }

    /**
     * Transaksi keuangan pribadi: kebalikan persis dari projectRelated().
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function personal(Builder $query): void
    {
        $query->whereNull('project_id')
            ->where('is_reimbursable', false)
            ->where(fn (Builder $query) => $query
                ->whereNull('reimbursement_role')
                ->orWhere('reimbursement_role', '!=', self::ROLE_SETTLEMENT));
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function inScope(Builder $query, TransactionScope $scope): void
    {
        match ($scope) {
            TransactionScope::Pribadi => $query->personal(),
            TransactionScope::Proyek => $query->projectRelated(),
            TransactionScope::Semua => null,
        };
    }

    /**
     * Versi per-model dari scope projectRelated(), untuk transaksi yang sudah dimuat.
     */
    public function isProjectRelated(): bool
    {
        return $this->project_id !== null
            || $this->is_reimbursable
            || $this->reimbursement_role === self::ROLE_SETTLEMENT;
    }

    /**
     * Transaksi yang proyeknya proyek tim. Satu-satunya jenis transaksi yang boleh dibaca super admin.
     * Transaksi tanpa proyek atau di proyek pribadi tidak pernah masuk scope ini.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function inTeamProject(Builder $query, ?Project $project = null): void
    {
        if ($project !== null) {
            $query->where('project_id', $project->is_team ? $project->id : 0);

            return;
        }

        $query->whereHas('project', fn (Builder $query) => $query->where('is_team', true));
    }

    public function isInTeamProject(): bool
    {
        return $this->project_id !== null && $this->project?->is_team === true;
    }

    public function scopeLabel(): string
    {
        return ($this->isProjectRelated() ? TransactionScope::Proyek : TransactionScope::Pribadi)->label();
    }

    /**
     * Apply the transaction history filters (search, type, category, period, scope).
     *
     * @param  Builder<self>  $query
     * @param  array{search?: string|null, type?: string|null, category_id?: int|string|null, period?: string|null, scope?: string|null}  $filters
     */
    #[Scope]
    protected function filter(Builder $query, array $filters): void
    {
        $search = $filters['search'] ?? null;
        $type = $filters['type'] ?? null;
        $categoryId = $filters['category_id'] ?? null;
        $period = $filters['period'] ?? null;
        $scope = TransactionScope::fromInput($filters['scope'] ?? null, TransactionScope::Semua);

        $query
            ->inScope($scope)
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
     * Calon baris laporan yang belum masuk pengajuan: pengeluaran reimburse (DEBET) dan pemasukan proyek (KREDIT).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unsubmittedReportItems(Builder $query): void
    {
        $query->whereNull('reimbursement_id')
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('type', TransactionType::Pengeluaran)->where('is_reimbursable', true))
                ->orWhere(fn (Builder $query) => $query->where('type', TransactionType::Pemasukan)->whereNotNull('project_id')));
    }

    public function isSettlement(): bool
    {
        return $this->reimbursement_role === self::ROLE_SETTLEMENT;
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

        if ($this->isSettlement()) {
            return "Transaksi ini adalah penyelesaian laporan reimburse {$code}. Batalkan penyelesaiannya di halaman Reimburse kalau ingin mengubah atau menghapusnya.";
        }

        return $this->reimbursement->isSettled()
                ? "Transaksi ini sudah diselesaikan lewat laporan reimburse {$code}. Batalkan dulu penyelesaiannya, lalu batalkan pengajuannya di halaman Reimburse sebelum mengubah nominal/proyek atau menghapusnya."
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
