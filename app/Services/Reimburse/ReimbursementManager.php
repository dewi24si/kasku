<?php

namespace App\Services\Reimburse;

use App\Models\Category;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\User;
use App\TransactionSource;
use App\TransactionType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Alur pengajuan reimburse: buat laporan, batalkan, tandai sudah diganti, dan batalkan status sudah diganti.
 * Semua query dibatasi user pemilik.
 */
class ReimbursementManager
{
    /**
     * Buat pengajuan baru dari pengeluaran reimburse yang belum diajukan.
     *
     * @param  list<int>  $transactionIds
     *
     * @throws InvalidArgumentException kalau tidak ada transaksi valid yang dipilih
     */
    public function submit(User $user, array $transactionIds, ?Carbon $submittedAt = null): Reimbursement
    {
        $submittedAt ??= Carbon::now();

        return DB::transaction(function () use ($user, $transactionIds, $submittedAt): Reimbursement {
            $transactions = Transaction::query()
                ->where('user_id', $user->id)
                ->unsubmittedReimbursable()
                ->whereKey($transactionIds)
                ->lockForUpdate()
                ->get();

            if ($transactions->isEmpty()) {
                throw new InvalidArgumentException('Pilih minimal satu pengeluaran yang belum diajukan.');
            }

            $reimbursement = Reimbursement::query()->create([
                'user_id' => $user->id,
                'code' => Reimbursement::nextCodeFor($user, $submittedAt),
                'submitted_at' => $submittedAt,
            ]);

            Transaction::query()->whereKey($transactions->modelKeys())->update(['reimbursement_id' => $reimbursement->id]);

            return $reimbursement;
        });
    }

    /**
     * Batalkan pengajuan yang belum diganti. Baris pengajuannya tetap disimpan (kodenya tidak dipakai ulang) dengan
     * snapshot transaksi yang tadinya tercakup, lalu transaksinya kembali ke "Belum diajukan".
     *
     * @throws InvalidArgumentException kalau pengajuan sudah diganti atau sudah dibatalkan
     */
    public function cancel(Reimbursement $reimbursement, ?Carbon $cancelledAt = null): void
    {
        if ($reimbursement->isCancelled()) {
            throw new InvalidArgumentException("Pengajuan {$reimbursement->code} sudah dibatalkan.");
        }

        if ($reimbursement->isReimbursed()) {
            throw new InvalidArgumentException("Pengajuan {$reimbursement->code} sudah diganti. Batalkan dulu status \"sudah diganti\".");
        }

        DB::transaction(function () use ($reimbursement, $cancelledAt): void {
            $transactions = Transaction::withTrashed()
                ->where('reimbursement_id', $reimbursement->id)
                ->where('type', TransactionType::Pengeluaran)
                ->with(['category', 'project'])
                ->orderBy('transaction_date')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $reimbursement->update([
                'cancelled_at' => $cancelledAt ?? Carbon::now(),
                'cancelled_snapshot' => [
                    'count' => $transactions->count(),
                    'total' => (int) $transactions->sum('amount'),
                    'transactions' => $transactions->map(fn (Transaction $transaction): array => [
                        'id' => $transaction->id,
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

            Transaction::withTrashed()->whereKey($transactions->modelKeys())->update(['reimbursement_id' => null]);
        });
    }

    /**
     * Tandai pengajuan sudah diganti kantor dan catat pemasukan "Penggantian reimburse" per proyek (satu untuk
     * "Tanpa proyek" kalau ada) senilai subtotal proyek itu.
     *
     * @return Collection<int, Transaction> pemasukan yang dibuat
     *
     * @throws InvalidArgumentException kalau pengajuan sudah diganti atau dibatalkan
     */
    public function markReimbursed(Reimbursement $reimbursement, ?Carbon $reimbursedAt = null): Collection
    {
        if ($reimbursement->isCancelled()) {
            throw new InvalidArgumentException("Pengajuan {$reimbursement->code} sudah dibatalkan.");
        }

        if ($reimbursement->isReimbursed()) {
            throw new InvalidArgumentException("Pengajuan {$reimbursement->code} sudah ditandai diganti.");
        }

        $reimbursedAt ??= Carbon::now();

        return DB::transaction(function () use ($reimbursement, $reimbursedAt): Collection {
            $category = $this->incomeCategoryFor($reimbursement->user);

            $incomes = ReimbursementReport::groupByProject($reimbursement->transactions()->with('project')->get())
                ->map(fn (array $group): Transaction => Transaction::query()->create([
                    'user_id' => $reimbursement->user_id,
                    'category_id' => $category->id,
                    'type' => TransactionType::Pemasukan,
                    'amount' => $group['subtotal'],
                    'description' => "Penggantian reimburse {$reimbursement->code} ({$group['label']})",
                    'transaction_date' => $reimbursedAt->toDateString(),
                    'source' => TransactionSource::Manual,
                    'project_id' => $group['project']?->id,
                    'reimbursement_id' => $reimbursement->id,
                ]));

            $reimbursement->update(['reimbursed_at' => $reimbursedAt]);

            return $incomes;
        });
    }

    /**
     * Kembalikan pengajuan ke status "Diajukan" dan hapus semua pemasukan penggantiannya.
     */
    public function unmarkReimbursed(Reimbursement $reimbursement): void
    {
        DB::transaction(function () use ($reimbursement): void {
            $reimbursement->incomeTransactions()->get()->each(function (Transaction $income): void {
                $income->update(['reimbursement_id' => null]);
                $income->delete();
            });

            $reimbursement->update(['reimbursed_at' => null]);
        });
    }

    /**
     * Kategori pemasukan untuk penggantian: kategori milik user yang namanya memuat "reimburse" kalau ada,
     * lalu kategori bawaan "Lainnya", lalu kategori pemasukan apa pun.
     */
    private function incomeCategoryFor(User $user): Category
    {
        $incomeCategories = Category::query()
            ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $user->id))
            ->where('type', TransactionType::Pemasukan);

        return (clone $incomeCategories)->where('user_id', $user->id)->where('name', 'like', '%reimburse%')->first()
            ?? (clone $incomeCategories)->whereNull('user_id')->where('name', 'Lainnya')->first()
            ?? (clone $incomeCategories)->orderBy('id')->firstOrFail();
    }
}
