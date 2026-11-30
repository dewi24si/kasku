<?php

namespace App\Services\Export;

use App\Models\Transaction;
use App\TransactionSource;
use App\TransactionType;
use Illuminate\Support\Collection;

/**
 * Excel semua transaksi (halaman Riwayat): sheet Ringkasan, Pemasukan, dan Pengeluaran dipisah.
 */
final class TransactionWorkbook
{
    /**
     * @param  Collection<int, Transaction>  $transactions  sudah difilter dan dibatasi milik user yang login
     * @param  Collection<int, string>  $filterLabels
     */
    public function __construct(
        private Collection $transactions,
        private Collection $filterLabels,
    ) {}

    public function build(): Workbook
    {
        $workbook = new Workbook('Laporan Transaksi Kasku');

        $incomes = $this->transactions->where('type', TransactionType::Pemasukan)->values();
        $expenses = $this->transactions->where('type', TransactionType::Pengeluaran)->values();

        $this->writeSummary($workbook->sheet('Ringkasan'), $incomes, $expenses);
        $this->writeTransactions($workbook->sheet('Pemasukan'), $incomes);
        $this->writeTransactions($workbook->sheet('Pengeluaran'), $expenses);

        return $workbook;
    }

    /**
     * @param  Collection<int, Transaction>  $incomes
     * @param  Collection<int, Transaction>  $expenses
     */
    private function writeSummary(SheetWriter $sheet, Collection $incomes, Collection $expenses): void
    {
        $totalIncome = (int) $incomes->sum('amount');
        $totalExpense = (int) $expenses->sum('amount');

        $sheet->title('LAPORAN TRANSAKSI');

        foreach ($this->filterLabels as $label) {
            [$key, $value] = array_pad(explode(': ', $label, 2), 2, '');
            $sheet->keyValue($key, $value);
        }

        $sheet->keyValue('Total Pemasukan', $totalIncome, SheetWriter::MONEY);
        $sheet->keyValue('Total Pengeluaran', $totalExpense, SheetWriter::MONEY);
        $sheet->keyValue('Saldo', $totalIncome - $totalExpense, SheetWriter::MONEY);
        $sheet->blank();

        $sheet->header(['Tipe', 'Kategori', 'Jumlah Transaksi', 'Total']);
        $types = [SheetWriter::TEXT, SheetWriter::TEXT, SheetWriter::NUMBER, SheetWriter::MONEY];

        foreach (['Pemasukan' => $incomes, 'Pengeluaran' => $expenses] as $typeLabel => $transactions) {
            $byCategory = $transactions
                ->groupBy(fn (Transaction $transaction): string => $transaction->category?->name ?? '-')
                ->map(fn (Collection $group, string $name): array => ['name' => $name, 'count' => $group->count(), 'total' => (int) $group->sum('amount')])
                ->sortByDesc('total')
                ->values();

            foreach ($byCategory as $category) {
                $sheet->row([$typeLabel, $category['name'], $category['count'], $category['total']], $types);
            }

            $sheet->row(["Total {$typeLabel}", '', $transactions->count(), (int) $transactions->sum('amount')], $types, bold: true);
        }

        $sheet->finish();
    }

    /**
     * @param  Collection<int, Transaction>  $transactions
     */
    private function writeTransactions(SheetWriter $sheet, Collection $transactions): void
    {
        $sheet->header(['No', 'Tanggal', 'Deskripsi', 'Kategori', 'Proyek', 'Lingkup', 'Sumber', 'Nominal']);
        $firstDataRow = $sheet->currentRow();
        $types = [SheetWriter::NUMBER, SheetWriter::DATE, SheetWriter::TEXT, SheetWriter::TEXT, SheetWriter::TEXT, SheetWriter::TEXT, SheetWriter::TEXT, SheetWriter::MONEY];

        foreach ($transactions as $index => $transaction) {
            $sheet->row([
                $index + 1,
                $transaction->transaction_date,
                $transaction->description ?: '-',
                $transaction->category?->name ?? '-',
                $transaction->project?->name ?? '-',
                $transaction->scopeLabel(),
                $this->sourceLabel($transaction->source),
                $transaction->amount,
            ], $types);
        }

        $sheet->sumRow('Total', 7, 8, $firstDataRow);
        $sheet->finish();
    }

    private function sourceLabel(TransactionSource $source): string
    {
        return match ($source) {
            TransactionSource::Chat => 'Chat',
            TransactionSource::Manual => 'Manual',
            TransactionSource::Rutin => 'Rutin',
        };
    }
}
