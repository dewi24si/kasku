<?php

namespace App\Services\Reimburse;

use App\Models\Project;
use App\Models\Transaction;
use App\Models\User;
use App\ReimburseStatus;
use App\TransactionType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Rekap read-only satu proyek tim untuk super admin: transaksi proyek itu dari semua anggota (juga anggota yang sudah
 * dikeluarkan), dengan KREDIT (uang masuk), DEBET (pengeluaran), dan SISA per anggota.
 *
 * Semua query di sini selalu dibatasi project_id = proyek tim ini, jadi transaksi pribadi, transaksi di proyek pribadi,
 * chat, dan budget anggota tidak pernah ikut terbaca.
 *
 * @phpstan-type MemberSummary array{user: User, is_member: bool, credit: int, debit: int, balance: int, count: int}
 */
final readonly class TeamProjectReport
{
    private function __construct(
        public Project $project,
        public ?Carbon $startDate,
        public ?Carbon $endDate,
    ) {}

    /**
     * @throws InvalidArgumentException kalau proyeknya bukan proyek tim
     */
    public static function for(Project $project, ?Carbon $startDate = null, ?Carbon $endDate = null): self
    {
        if (! $project->is_team) {
            throw new InvalidArgumentException('Rekap admin hanya untuk proyek tim.');
        }

        return new self($project, $startDate?->copy()->startOfDay(), $endDate?->copy()->startOfDay());
    }

    /**
     * Transaksi proyek tim ini pada rentang tanggal, dari semua anggota.
     *
     * @return Builder<Transaction>
     */
    public function transactionsQuery(?int $memberId = null): Builder
    {
        return Transaction::query()
            ->inTeamProject($this->project)
            ->when($this->startDate, fn (Builder $query) => $query->whereDate('transaction_date', '>=', $this->startDate->toDateString()))
            ->when($this->endDate, fn (Builder $query) => $query->whereDate('transaction_date', '<=', $this->endDate->toDateString()))
            ->when($memberId !== null, fn (Builder $query) => $query->where('user_id', $memberId));
    }

    /**
     * Anggota saat ini ditambah pengguna yang pernah mencatat transaksi di proyek ini (anggota yang sudah dikeluarkan),
     * urut nama. Hanya nama dan email yang dipakai.
     *
     * @return Collection<int, User>
     */
    public function people(): Collection
    {
        $memberIds = $this->project->members()->pluck('users.id');
        $contributorIds = Transaction::query()->inTeamProject($this->project)->distinct()->pluck('user_id');

        return User::query()
            ->whereKey($memberIds->merge($contributorIds)->unique()->values())
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->each(fn (User $user) => $user->setAttribute('is_member', $memberIds->contains($user->id)));
    }

    /**
     * KREDIT, DEBET, SISA, dan jumlah transaksi per orang pada rentang tanggal.
     *
     * @return Collection<int, MemberSummary>
     */
    public function memberSummaries(): Collection
    {
        $totals = $this->transactionsQuery()
            ->reorder()
            ->selectRaw('user_id, type, SUM(amount) as total, COUNT(*) as count')
            ->groupBy('user_id', 'type')
            ->get()
            ->groupBy('user_id');

        return $this->people()->map(function (User $user) use ($totals): array {
            $rows = $totals->get($user->id, new Collection);
            $credit = (int) $rows->firstWhere('type', TransactionType::Pemasukan)?->total;
            $debit = (int) $rows->firstWhere('type', TransactionType::Pengeluaran)?->total;

            return [
                'user' => $user,
                'is_member' => (bool) $user->getAttribute('is_member'),
                'credit' => $credit,
                'debit' => $debit,
                'balance' => $credit - $debit,
                'count' => (int) $rows->sum('count'),
            ];
        })->values();
    }

    /**
     * Total seluruh tim.
     *
     * @param  Collection<int, MemberSummary>|null  $summaries
     * @return array{credit: int, debit: int, balance: int, count: int}
     */
    public function teamTotals(?Collection $summaries = null): array
    {
        $summaries ??= $this->memberSummaries();

        return [
            'credit' => (int) $summaries->sum('credit'),
            'debit' => (int) $summaries->sum('debit'),
            'balance' => (int) $summaries->sum('balance'),
            'count' => (int) $summaries->sum('count'),
        ];
    }

    /**
     * Baris format EXPENSE untuk satu orang: urut tanggal, uraian ditambah " ( no struk )" untuk pengeluaran tanpa foto.
     *
     * @return list<array{number: int, description: string, date: Carbon, debit: int|null, credit: int|null}>
     */
    public function expenseRowsFor(User $user): array
    {
        return $this->transactionsQuery($user->id)
            ->with('category')
            ->orderBy('transaction_date')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->values()
            ->map(fn (Transaction $transaction, int $index): array => [
                'number' => $index + 1,
                'description' => ReimbursementReport::descriptionFor($transaction),
                'date' => $transaction->transaction_date,
                'debit' => $transaction->type === TransactionType::Pengeluaran ? $transaction->amount : null,
                'credit' => $transaction->type === TransactionType::Pemasukan ? $transaction->amount : null,
            ])
            ->all();
    }

    /**
     * Status reimburse satu baris untuk daftar admin: Belum diajukan / Diajukan / Selesai, atau "Penyelesaian"
     * untuk transaksi penyelesaian otomatis.
     */
    public static function statusLabelFor(Transaction $transaction): string
    {
        if ($transaction->isSettlement()) {
            return 'Penyelesaian';
        }

        if ($transaction->reimbursement_id === null || $transaction->reimbursement === null) {
            return ReimburseStatus::BelumDiajukan->label();
        }

        return $transaction->reimbursement->status()->label();
    }

    /**
     * Label rentang tanggal, misalnya "1 Nov 2026 - 30 Nov 2026" atau "Semua tanggal".
     */
    public function rangeLabel(): string
    {
        if ($this->startDate === null && $this->endDate === null) {
            return 'Semua tanggal';
        }

        return ($this->startDate?->translatedFormat('j M Y') ?? 'Awal').' - '.($this->endDate?->translatedFormat('j M Y') ?? 'Sekarang');
    }
}
