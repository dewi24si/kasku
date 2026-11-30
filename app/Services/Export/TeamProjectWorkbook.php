<?php

namespace App\Services\Export;

use App\Models\User;
use App\Services\Format\IndonesianPeriod;
use App\Services\Reimburse\TeamProjectReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Rekap Excel satu proyek tim untuk super admin: sheet "Ringkasan" (KREDIT, DEBET, SISA per anggota dan total tim),
 * lalu satu sheet per anggota dalam format EXPENSE kantor untuk rentang tanggal yang dipilih.
 */
final class TeamProjectWorkbook
{
    public const SUMMARY_SHEET = 'Ringkasan';

    public function __construct(
        private TeamProjectReport $report,
    ) {}

    public function build(): Workbook
    {
        $workbook = new Workbook('Rekap Proyek Tim '.$this->report->project->name);
        $summaries = $this->report->memberSummaries();

        $this->writeSummary($workbook->sheet(self::SUMMARY_SHEET), $summaries);

        $usedNames = [self::SUMMARY_SHEET];

        foreach ($summaries as $summary) {
            $name = self::sheetNameFor($summary['user'], $usedNames);
            $usedNames[] = $name;

            $this->writeMemberSheet($workbook, $name, $summary['user']);
        }

        return $workbook;
    }

    public function fileName(): string
    {
        $slug = trim((string) preg_replace('/[^A-Z0-9]+/', '_', mb_strtoupper($this->report->project->name)), '_') ?: 'PROYEK';
        $suffix = $this->report->startDate?->format('Ymd') ?? 'awal';
        $suffix .= '-'.($this->report->endDate?->format('Ymd') ?? Carbon::today()->format('Ymd'));

        return "REKAP_{$slug}_{$suffix}.xlsx";
    }

    /**
     * Nama sheet dari nama anggota: huruf besar, spasi jadi _, karakter terlarang dibuang, maksimal 31 karakter, unik.
     *
     * @param  list<string>  $usedNames
     */
    public static function sheetNameFor(User $user, array $usedNames): string
    {
        $name = str_replace(' ', '_', mb_strtoupper(Str::squish($user->name)));
        $name = (string) preg_replace('/[\\\\\/\?\*\[\]:\']/u', '', $name);
        $name = mb_substr($name !== '' ? $name : 'ANGGOTA', 0, 31);

        for ($suffix = 2; in_array(mb_strtolower($name), array_map('mb_strtolower', $usedNames), true); $suffix++) {
            $name = mb_substr($name, 0, 31 - strlen("_{$suffix}"))."_{$suffix}";
        }

        return $name;
    }

    /**
     * @param  Collection<int, array{user: User, is_member: bool, credit: int, debit: int, balance: int, count: int}>  $summaries
     */
    private function writeSummary(SheetWriter $sheet, Collection $summaries): void
    {
        $project = $this->report->project;

        $sheet->title('REKAP PROYEK TIM');
        $sheet->keyValue('Proyek', $project->name);
        $sheet->keyValue('Client/Kode', $project->clientAndCode() ?? '-');
        $sheet->keyValue('Periode', $this->report->rangeLabel());
        $sheet->keyValue('Dibuat', Carbon::now()->translatedFormat('j F Y H:i'));

        $sheet->blank();
        $sheet->header(['No', 'Anggota', 'Email', 'Status', 'KREDIT', 'DEBET', 'SISA']);

        $types = [SheetWriter::NUMBER, SheetWriter::TEXT, SheetWriter::TEXT, SheetWriter::TEXT, SheetWriter::MONEY, SheetWriter::MONEY, SheetWriter::MONEY];

        foreach ($summaries->values() as $index => $summary) {
            $sheet->row([
                $index + 1,
                $summary['user']->name,
                $summary['user']->email,
                $summary['is_member'] ? 'Anggota' : 'Sudah dikeluarkan',
                $summary['credit'],
                $summary['debit'],
                $summary['balance'],
            ], $types);
        }

        $totals = $this->report->teamTotals($summaries);
        $sheet->row(['', 'TOTAL TIM', '', '', $totals['credit'], $totals['debit'], $totals['balance']], $types, bold: true);
        $sheet->finish();
    }

    private function writeMemberSheet(Workbook $workbook, string $sheetName, User $user): void
    {
        $rows = $this->report->expenseRowsFor($user);
        $dates = collect($rows)->pluck('date')->filter();

        $start = $this->report->startDate ?? $dates->min() ?? Carbon::today();
        $end = $this->report->endDate ?? $dates->max() ?? Carbon::today();

        ExpenseWorkbook::writeExpenseSheet(
            $workbook->worksheet($sheetName),
            'EXPENSE '.mb_strtoupper($this->report->project->name),
            'Anggota : '.$user->name,
            Carbon::today(),
            IndonesianPeriod::between($start, $end),
            $rows,
        );
    }
}
