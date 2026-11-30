<?php

namespace App\Services\Export;

use App\Models\Project;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\User;
use App\TransactionType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Excel reimburse/proyek: sheet Ringkasan (per proyek), Pengeluaran, dan Pemasukan dipisah.
 */
final class ReimburseWorkbook
{
    /**
     * @param  Collection<int, Transaction>  $expenses
     * @param  Collection<int, Transaction>  $incomes
     * @param  Collection<int, Project>  $extraProjects  proyek yang tetap tampil di ringkasan walau belum ada transaksinya
     */
    private function __construct(
        private User $user,
        private Collection $expenses,
        private Collection $incomes,
        private string $periodLabel,
        private ?Reimbursement $reimbursement,
        private Collection $extraProjects,
    ) {}

    /**
     * Satu pengajuan: pengeluarannya, dan pemasukan penggantiannya kalau sudah diganti.
     */
    public static function forReimbursement(Reimbursement $reimbursement): self
    {
        $expenses = $reimbursement->reportTransactions();
        $incomes = self::withRelations($reimbursement->incomeTransactions()->getQuery())->get();

        $dates = $expenses->pluck('transaction_date');
        $periodLabel = $dates->isEmpty() ? '-' : self::rangeLabel($dates->min(), $dates->max());

        return new self($reimbursement->user, $expenses, $incomes, $periodLabel, $reimbursement, new Collection);
    }

    /**
     * Rekap satu proyek atau semua proyek pada rentang tanggal. Untuk semua proyek, pengeluaran reimburse tanpa proyek
     * dan pemasukan penggantian reimburse ikut dihitung.
     */
    public static function forRange(User $user, ?Project $project, Carbon $startDate, Carbon $endDate): self
    {
        $base = fn (): Builder => Transaction::query()
            ->where('user_id', $user->id)
            ->whereBetween('transaction_date', [$startDate->toDateString(), $endDate->toDateString()]);

        $expenses = self::withRelations($base()
            ->where('type', TransactionType::Pengeluaran)
            ->when($project, fn (Builder $query) => $query->where('project_id', $project->id))
            ->when(! $project, fn (Builder $query) => $query->where(fn (Builder $query) => $query->where('is_reimbursable', true)->orWhereNotNull('project_id'))))
            ->get();

        $incomes = self::withRelations($base()
            ->where('type', TransactionType::Pemasukan)
            ->when($project, fn (Builder $query) => $query->where('project_id', $project->id))
            ->when(! $project, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereNotNull('project_id')
                ->orWhereNotNull('reimbursement_id'))))
            ->get();

        return new self($user, $expenses, $incomes, self::rangeLabel($startDate, $endDate), null, $project ? new Collection([$project]) : new Collection);
    }

    public function build(): Workbook
    {
        $workbook = new Workbook('Laporan Reimburse Kasku');

        $this->writeSummary($workbook->sheet('Ringkasan'));
        $this->writeExpenses($workbook->sheet('Pengeluaran'));
        $this->writeIncomes($workbook->sheet('Pemasukan'));

        return $workbook;
    }

    /**
     * Ringkasan per proyek: total pemasukan, total pengeluaran, selisih, dan keterangannya.
     *
     * @return list<array{project: string, client: string, income: int, expense: int, difference: int, note: string}>
     */
    public function summaryRows(): array
    {
        $projects = $this->expenses->pluck('project')
            ->merge($this->incomes->pluck('project'))
            ->merge($this->extraProjects)
            ->filter()
            ->unique('id')
            ->sortBy(fn (Project $project): string => mb_strtolower($project->name))
            ->values();

        $rows = $projects->map(fn (Project $project): array => $this->summaryRow($project->name, $project->clientAndCode() ?? '-', $project->id))->all();

        if ($this->expenses->whereNull('project_id')->isNotEmpty() || $this->incomes->whereNull('project_id')->isNotEmpty()) {
            $rows[] = $this->summaryRow('Tanpa proyek', '-', null);
        }

        return $rows;
    }

    private function writeSummary(SheetWriter $sheet): void
    {
        $sheet->title($this->reimbursement?->isCancelled() ? 'LAPORAN REIMBURSE - DIBATALKAN' : 'LAPORAN REIMBURSE');
        $sheet->keyValue('Nama', $this->user->name);
        $sheet->keyValue('Jabatan/Divisi', $this->user->position ?: '-');
        $sheet->keyValue('Perusahaan', $this->user->company_name ?: '-');
        $sheet->keyValue('Periode', $this->periodLabel);

        if ($this->reimbursement !== null) {
            $sheet->keyValue('Kode pengajuan', $this->reimbursement->code);
            $sheet->keyValue('Status', $this->reimbursement->isCancelled()
                ? 'DIBATALKAN pada '.$this->reimbursement->cancelled_at->format('d/m/Y').' (tidak berlaku untuk diajukan)'
                : $this->reimbursement->status()->label());
        }

        $sheet->blank();
        $sheet->header(['Proyek', 'Client/Kode', 'Total Pemasukan', 'Total Pengeluaran', 'Selisih', 'Keterangan']);

        $types = [SheetWriter::TEXT, SheetWriter::TEXT, SheetWriter::MONEY, SheetWriter::MONEY, SheetWriter::MONEY, SheetWriter::TEXT];
        $rows = $this->summaryRows();

        foreach ($rows as $row) {
            $sheet->row([$row['project'], $row['client'], $row['income'], $row['expense'], $row['difference'], $row['note']], $types);
        }

        $income = array_sum(array_column($rows, 'income'));
        $expense = array_sum(array_column($rows, 'expense'));
        $sheet->row(['Total', '', $income, $expense, $income - $expense, $this->differenceNote($income - $expense)], $types, bold: true);

        $sheet->finish();
    }

    private function writeExpenses(SheetWriter $sheet): void
    {
        $sheet->header(['No', 'Tanggal', 'Proyek', 'Keperluan', 'Kategori', 'Nominal', 'Struk', 'Status']);
        $firstDataRow = $sheet->currentRow();
        $types = [SheetWriter::NUMBER, SheetWriter::DATE, SheetWriter::TEXT, SheetWriter::TEXT, SheetWriter::TEXT, SheetWriter::MONEY, SheetWriter::TEXT, SheetWriter::TEXT];

        foreach ($this->expenses->values() as $index => $transaction) {
            $sheet->row([
                $index + 1,
                $transaction->transaction_date,
                $transaction->project?->name ?? 'Tanpa proyek',
                $transaction->description ?: ($transaction->category?->name ?? '-'),
                $transaction->category?->name ?? '-',
                $transaction->amount,
                $transaction->hasReceiptPhoto() ? 'Ya' : 'Tidak',
                $transaction->reimburseStatus()?->label() ?? '-',
            ], $types);
        }

        $sheet->sumRow('Total', 5, 6, $firstDataRow);
        $sheet->finish();
    }

    private function writeIncomes(SheetWriter $sheet): void
    {
        $sheet->header(['No', 'Tanggal', 'Proyek', 'Keterangan', 'Kategori', 'Nominal']);
        $firstDataRow = $sheet->currentRow();
        $types = [SheetWriter::NUMBER, SheetWriter::DATE, SheetWriter::TEXT, SheetWriter::TEXT, SheetWriter::TEXT, SheetWriter::MONEY];

        foreach ($this->incomes->values() as $index => $transaction) {
            $sheet->row([
                $index + 1,
                $transaction->transaction_date,
                $transaction->project?->name ?? 'Tanpa proyek',
                $transaction->description ?: ($transaction->category?->name ?? '-'),
                $transaction->category?->name ?? '-',
                $transaction->amount,
            ], $types);
        }

        $sheet->sumRow('Total', 5, 6, $firstDataRow);
        $sheet->finish();
    }

    /**
     * @return array{project: string, client: string, income: int, expense: int, difference: int, note: string}
     */
    private function summaryRow(string $name, string $client, ?int $projectId): array
    {
        $income = (int) $this->incomes->where('project_id', $projectId)->sum('amount');
        $expense = (int) $this->expenses->where('project_id', $projectId)->sum('amount');

        return [
            'project' => $name,
            'client' => $client,
            'income' => $income,
            'expense' => $expense,
            'difference' => $income - $expense,
            'note' => $this->differenceNote($income - $expense),
        ];
    }

    private function differenceNote(int $difference): string
    {
        return match (true) {
            (bool) $this->reimbursement?->isCancelled() => 'Dibatalkan',
            $difference > 0 => 'Sisa dana',
            $difference < 0 => 'Kurang, perlu diganti kantor',
            default => 'Lunas',
        };
    }

    /**
     * @param  Builder<Transaction>  $query
     * @return Builder<Transaction>
     */
    private static function withRelations(Builder $query): Builder
    {
        return $query->with(['category', 'project', 'reimbursement'])->orderBy('transaction_date')->orderBy('id');
    }

    private static function rangeLabel(Carbon $start, Carbon $end): string
    {
        return $start->format('d/m/Y').' - '.$end->format('d/m/Y');
    }
}
