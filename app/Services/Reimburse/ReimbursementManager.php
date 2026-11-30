<?php

namespace App\Services\Reimburse;

use App\Models\Category;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\User;
use App\SettlementType;
use App\TransactionSource;
use App\TransactionType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Alur pengajuan (laporan EXPENSE): buat laporan, batalkan, selesaikan, dan batalkan penyelesaian.
 * Semua query dibatasi user pemilik.
 */
class ReimbursementManager
{
    public const MIXED_PROJECTS_MESSAGE = 'Satu laporan untuk satu proyek. Filter per proyek dulu.';

    /**
     * Buat pengajuan baru dari baris yang belum diajukan (pengeluaran reimburse dan pemasukan proyek) dari SATU proyek
     * (atau semuanya tanpa proyek). Kalau laporan terakhir proyek itu membawa sisa ke periode berikutnya, sisanya
     * menjadi baris KREDIT pembuka laporan ini.
     *
     * @param  list<int>  $transactionIds
     *
     * @throws InvalidArgumentException kalau tidak ada baris valid yang dipilih atau barisnya campur proyek
     */
    public function submit(User $user, array $transactionIds, ?Carbon $submittedAt = null): Reimbursement
    {
        $submittedAt ??= Carbon::now();

        return DB::transaction(function () use ($user, $transactionIds, $submittedAt): Reimbursement {
            $transactions = Transaction::query()
                ->where('user_id', $user->id)
                ->unsubmittedReportItems()
                ->whereKey($transactionIds)
                ->lockForUpdate()
                ->get();

            if ($transactions->isEmpty()) {
                throw new InvalidArgumentException('Pilih minimal satu transaksi yang belum diajukan.');
            }

            $projectIds = $transactions->pluck('project_id')->unique();

            if ($projectIds->count() > 1) {
                throw new InvalidArgumentException(self::MIXED_PROJECTS_MESSAGE);
            }

            $projectId = $projectIds->first();
            $carriedFrom = Reimbursement::pendingCarryFor($user, $projectId);

            $reimbursement = Reimbursement::query()->create([
                'user_id' => $user->id,
                'project_id' => $projectId,
                'code' => Reimbursement::nextCodeFor($user, $submittedAt),
                'submitted_at' => $submittedAt,
                'carried_in_amount' => $carriedFrom?->balance() ?? 0,
                'carried_from_reimbursement_id' => $carriedFrom?->id,
            ]);

            Transaction::query()->whereKey($transactions->modelKeys())->update([
                'reimbursement_id' => $reimbursement->id,
                'reimbursement_role' => Transaction::ROLE_ITEM,
            ]);

            return $reimbursement;
        });
    }

    /**
     * Batalkan pengajuan yang belum diselesaikan. Baris pengajuannya tetap disimpan (kodenya tidak dipakai ulang) dengan
     * snapshot baris laporannya, lalu transaksinya kembali ke "Belum diajukan". Sisa periode sebelumnya yang tadinya
     * dipakai kembali tersedia untuk laporan berikutnya.
     *
     * @throws InvalidArgumentException kalau pengajuan sudah diselesaikan atau sudah dibatalkan
     */
    public function cancel(Reimbursement $reimbursement, ?Carbon $cancelledAt = null): void
    {
        if ($reimbursement->isCancelled()) {
            throw new InvalidArgumentException("Pengajuan {$reimbursement->code} sudah dibatalkan.");
        }

        if ($reimbursement->isSettled()) {
            throw new InvalidArgumentException("Pengajuan {$reimbursement->code} sudah diselesaikan. Batalkan dulu penyelesaiannya.");
        }

        DB::transaction(function () use ($reimbursement, $cancelledAt): void {
            $transactions = Transaction::withTrashed()
                ->where('reimbursement_id', $reimbursement->id)
                ->where('reimbursement_role', Transaction::ROLE_ITEM)
                ->with(['category', 'project'])
                ->orderBy('transaction_date')
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $debit = (int) $transactions->where('type', TransactionType::Pengeluaran)->sum('amount');
            $credit = (int) $transactions->where('type', TransactionType::Pemasukan)->sum('amount');

            $reimbursement->update([
                'cancelled_at' => $cancelledAt ?? Carbon::now(),
                'cancelled_snapshot' => [
                    'count' => $transactions->count(),
                    'total' => $debit,
                    'credit' => $credit,
                    'transactions' => $transactions->map(fn (Transaction $transaction): array => [
                        'id' => $transaction->id,
                        'type' => $transaction->type->value,
                        'transaction_date' => $transaction->transaction_date->toDateString(),
                        'description' => $transaction->description,
                        'category_name' => $transaction->category?->name ?? '-',
                        'project_id' => $transaction->project_id,
                        'project_name' => $transaction->project?->name,
                        'project_client' => $transaction->project?->client,
                        'project_code' => $transaction->project?->code,
                        'amount' => $transaction->amount,
                        'receipt_path' => $transaction->receipt_path,
                    ])->all(),
                ],
            ]);

            Transaction::withTrashed()->whereKey($transactions->modelKeys())->update([
                'reimbursement_id' => null,
                'reimbursement_role' => null,
            ]);
        });
    }

    /**
     * Selesaikan pengajuan sesuai SISA:
     * - SISA < 0 dan Reimbursed: kantor mengganti kekurangan, dibuat pemasukan penyelesaian senilai kekurangannya;
     * - SISA > 0 dan Returned: sisa dikembalikan, dibuat pengeluaran penyelesaian (bukan reimburse);
     * - SISA > 0 dan CarriedForward: tidak ada transaksi, sisa jadi baris pembuka laporan berikutnya;
     * - SISA = 0 dan Balanced: langsung selesai.
     *
     * @return Collection<int, Transaction> transaksi penyelesaian yang dibuat
     *
     * @throws InvalidArgumentException kalau sudah selesai/dibatalkan atau pilihan tidak cocok dengan SISA
     */
    public function settle(Reimbursement $reimbursement, SettlementType $type, ?Carbon $settledAt = null): Collection
    {
        if ($reimbursement->isCancelled()) {
            throw new InvalidArgumentException("Pengajuan {$reimbursement->code} sudah dibatalkan.");
        }

        if ($reimbursement->isSettled()) {
            throw new InvalidArgumentException("Pengajuan {$reimbursement->code} sudah diselesaikan.");
        }

        $balance = $reimbursement->balance();

        if (! in_array($type, SettlementType::optionsFor($balance), true)) {
            throw new InvalidArgumentException('Pilihan penyelesaian tidak cocok dengan sisa laporan ini.');
        }

        $settledAt ??= Carbon::now();

        return DB::transaction(function () use ($reimbursement, $type, $balance, $settledAt): Collection {
            $created = match ($type) {
                SettlementType::Reimbursed => $this->createShortfallIncomes($reimbursement, $settledAt),
                SettlementType::Returned => new Collection([$this->createSettlementTransaction(
                    $reimbursement,
                    TransactionType::Pengeluaran,
                    $balance,
                    "Pengembalian sisa uang pegangan ECF {$reimbursement->code}",
                    $reimbursement->project_id,
                    $settledAt,
                )]),
                default => new Collection,
            };

            $reimbursement->update(['settled_at' => $settledAt, 'settlement_type' => $type]);

            return $created;
        });
    }

    /**
     * Kembalikan pengajuan ke status "Diajukan" dan hapus transaksi penyelesaiannya.
     *
     * @throws InvalidArgumentException kalau sisanya sudah dipakai sebagai baris pembuka laporan lain
     */
    public function unsettle(Reimbursement $reimbursement): void
    {
        if (! $reimbursement->isSettled()) {
            return;
        }

        if ($reimbursement->carriedForwardIsUsed()) {
            throw new InvalidArgumentException("Sisa {$reimbursement->code} sudah dipakai sebagai baris pembuka laporan berikutnya. Batalkan dulu laporan itu.");
        }

        DB::transaction(function () use ($reimbursement): void {
            $reimbursement->settlementTransactions()->get()->each(function (Transaction $transaction): void {
                $transaction->update(['reimbursement_id' => null]);
                $transaction->delete();
            });

            $reimbursement->update(['settled_at' => null, 'settlement_type' => null]);
        });
    }

    /**
     * Pemasukan "Penggantian kekurangan" senilai kekurangan. Pengajuan lama yang berisi beberapa proyek mendapat satu
     * pemasukan per proyek yang kurang, supaya selisih per proyek menjadi nol.
     *
     * @return Collection<int, Transaction>
     */
    private function createShortfallIncomes(Reimbursement $reimbursement, Carbon $settledAt): Collection
    {
        $groups = ReimbursementReport::groupByProject($reimbursement->reportTransactions());
        $isMultiProject = $groups->count() > 1;

        if (! $isMultiProject) {
            return new Collection([$this->createSettlementTransaction(
                $reimbursement,
                TransactionType::Pemasukan,
                abs($reimbursement->balance()),
                "Penggantian kekurangan ECF {$reimbursement->code}",
                $reimbursement->project_id ?? $groups->first()['project']?->id,
                $settledAt,
            )]);
        }

        return $groups
            ->filter(fn (array $group): bool => $group['credit'] - $group['subtotal'] < 0)
            ->map(fn (array $group): Transaction => $this->createSettlementTransaction(
                $reimbursement,
                TransactionType::Pemasukan,
                $group['subtotal'] - $group['credit'],
                "Penggantian kekurangan ECF {$reimbursement->code} ({$group['label']})",
                $group['project']?->id,
                $settledAt,
            ))
            ->values();
    }

    private function createSettlementTransaction(Reimbursement $reimbursement, TransactionType $type, int $amount, string $description, ?int $projectId, Carbon $settledAt): Transaction
    {
        return Transaction::query()->create([
            'user_id' => $reimbursement->user_id,
            'category_id' => $this->categoryFor($reimbursement->user, $type)->id,
            'type' => $type,
            'amount' => $amount,
            'description' => $description,
            'transaction_date' => $settledAt->toDateString(),
            'source' => TransactionSource::Manual,
            'project_id' => $projectId,
            'is_reimbursable' => false,
            'reimbursement_id' => $reimbursement->id,
            'reimbursement_role' => Transaction::ROLE_SETTLEMENT,
        ]);
    }

    /**
     * Kategori untuk transaksi penyelesaian: kategori milik user yang namanya memuat "reimburse" kalau ada,
     * lalu kategori bawaan "Lainnya", lalu kategori apa pun dengan tipe yang sama.
     */
    private function categoryFor(User $user, TransactionType $type): Category
    {
        $categories = Category::query()
            ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $user->id))
            ->where('type', $type);

        return (clone $categories)->where('user_id', $user->id)->where('name', 'like', '%reimburse%')->first()
            ?? (clone $categories)->whereNull('user_id')->where('name', 'Lainnya')->first()
            ?? (clone $categories)->orderBy('id')->firstOrFail();
    }
}
