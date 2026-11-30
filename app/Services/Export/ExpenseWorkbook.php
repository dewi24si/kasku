<?php

namespace App\Services\Export;

use App\Services\Reimburse\ReimbursementReport;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Excel satu pengajuan dalam format "EXPENSE" kantor (uang pegangan): satu sheet per proyek berisi
 * NO. | URAIAN | TANGGAL | DEBET | KREDIT, baris TOTAL dan SISA (rumus).
 * Sheet berakhir di baris SISA, tanpa kolom tanda tangan, sama seperti format kantor.
 */
final class ExpenseWorkbook
{
    public const FIRST_DATA_ROW = 7;

    public const HEADER_ROW = 6;

    public const AMOUNT_FORMAT = '#,##0';

    public const DATE_FORMAT = 'dd-mm-yy';

    public const SUBMITTED_DATE_FORMAT = 'dd-mmm-yy';

    /**
     * @var array<string, float>
     */
    private const COLUMN_WIDTHS = ['A' => 6, 'B' => 51, 'C' => 11, 'D' => 14, 'E' => 14];

    public function __construct(
        private ReimbursementReport $report,
    ) {}

    public function build(): Workbook
    {
        $workbook = new Workbook('EXPENSE '.$this->report->reimbursement->code);
        $usedNames = [];

        foreach ($this->report->sections as $section) {
            $name = self::sheetName($this->submittedAt(), $section['label'], $usedNames);
            $usedNames[] = $name;

            $this->writeSection($workbook->worksheet($name), $section);
        }

        return $workbook;
    }

    /**
     * EXPENSE_<NAMA_PROYEK>_<kode>.xlsx, ditambah _DIBATALKAN untuk pengajuan yang dibatalkan.
     */
    public function fileName(): string
    {
        return $this->report->fileBaseName().'.xlsx';
    }

    /**
     * "<dd-mm-yyyy>_<NAMA PROYEK>": huruf besar, spasi jadi _, karakter terlarang dibuang, maksimal 31 karakter.
     *
     * @param  list<string>  $usedNames
     */
    public static function sheetName(Carbon $submittedAt, string $projectName, array $usedNames = []): string
    {
        $project = str_replace(' ', '_', mb_strtoupper(trim($projectName)));
        $project = (string) preg_replace('/[\\\\\/\?\*\[\]:\']/u', '', $project);
        $name = mb_substr($submittedAt->format('d-m-Y').'_'.$project, 0, 31);

        for ($suffix = 2; in_array($name, $usedNames, true); $suffix++) {
            $name = mb_substr($name, 0, 31 - strlen("_{$suffix}"))."_{$suffix}";
        }

        return $name;
    }

    /**
     * @param  array{project: mixed, label: string, rows: list<array{number: int, description: string, date: Carbon|null, debit: int|null, credit: int|null}>, debit: int, credit: int, balance: int}  $section
     */
    private function writeSection(Worksheet $sheet, array $section): void
    {
        self::writeExpenseSheet(
            $sheet,
            $this->report->title($section),
            'ECF No. : '.$this->report->reimbursement->code,
            $this->submittedAt(),
            $this->report->periodLabel(),
            $section['rows'],
        );
    }

    /**
     * Tulis satu sheet format EXPENSE kantor: judul, baris ECF/tanggal, periode, tabel NO. | URAIAN | TANGGAL | DEBET | KREDIT,
     * lalu baris TOTAL dan SISA (rumus). Dipakai juga oleh rekap proyek tim (satu sheet per anggota).
     *
     * @param  list<array{number: int, description: string, date: Carbon|null, debit: int|null, credit: int|null}>  $rows
     */
    public static function writeExpenseSheet(Worksheet $sheet, string $title, string $referenceLine, Carbon $date, string $periodLabel, array $rows): void
    {
        $sheet->mergeCells('A1:E1');
        self::text($sheet, 'A1', $title);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        self::text($sheet, 'A3', $referenceLine);
        self::text($sheet, 'D3', 'Date :');
        $sheet->getStyle('D3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->setCellValueExplicit('E3', Date::dateTimeToExcel($date->copy()->startOfDay()), DataType::TYPE_NUMERIC);
        $sheet->getStyle('E3')->getNumberFormat()->setFormatCode(self::SUBMITTED_DATE_FORMAT);
        $sheet->getStyle('E3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
        self::text($sheet, 'A4', 'Periode : '.$periodLabel);

        foreach (['A' => 'NO.', 'B' => 'URAIAN', 'C' => 'TANGGAL', 'D' => 'DEBET', 'E' => 'KREDIT'] as $column => $label) {
            self::text($sheet, $column.self::HEADER_ROW, $label);
        }

        $header = $sheet->getStyle('A'.self::HEADER_ROW.':E'.self::HEADER_ROW);
        $header->getFont()->setBold(true);
        $header->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $row = self::FIRST_DATA_ROW;

        foreach ($rows as $line) {
            $sheet->setCellValueExplicit("A{$row}", $line['number'], DataType::TYPE_NUMERIC);
            $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            self::text($sheet, "B{$row}", $line['description']);

            if ($line['date'] !== null) {
                $sheet->setCellValueExplicit("C{$row}", Date::dateTimeToExcel($line['date']->copy()->startOfDay()), DataType::TYPE_NUMERIC);
                $sheet->getStyle("C{$row}")->getNumberFormat()->setFormatCode(self::DATE_FORMAT);
                $sheet->getStyle("C{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }

            foreach (['D' => $line['debit'], 'E' => $line['credit']] as $column => $amount) {
                if ($amount !== null) {
                    $sheet->setCellValueExplicit("{$column}{$row}", $amount, DataType::TYPE_NUMERIC);
                }
            }

            $row++;
        }

        $lastDataRow = $row - 1;
        $totalRow = $row;
        $balanceRow = $row + 1;

        $sheet->mergeCells("B{$totalRow}:C{$totalRow}");
        self::text($sheet, "B{$totalRow}", 'TOTAL');
        foreach (['D', 'E'] as $column) {
            $formula = $lastDataRow >= self::FIRST_DATA_ROW ? "=SUM({$column}".self::FIRST_DATA_ROW.":{$column}{$lastDataRow})" : '=0';
            $sheet->setCellValueExplicit("{$column}{$totalRow}", $formula, DataType::TYPE_FORMULA);
        }

        $sheet->mergeCells("B{$balanceRow}:C{$balanceRow}");
        self::text($sheet, "B{$balanceRow}", 'SISA');
        $sheet->setCellValueExplicit("E{$balanceRow}", "=E{$totalRow}-D{$totalRow}", DataType::TYPE_FORMULA);

        $sheet->getStyle("B{$totalRow}:E{$balanceRow}")->getFont()->setBold(true);
        $sheet->getStyle("B{$totalRow}:B{$balanceRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('D'.self::FIRST_DATA_ROW.":E{$balanceRow}")->getNumberFormat()->setFormatCode(self::AMOUNT_FORMAT);
        $sheet->getStyle('A'.self::HEADER_ROW.":E{$balanceRow}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle('B'.self::FIRST_DATA_ROW.":B{$lastDataRow}")->getAlignment()->setWrapText(true);

        foreach (self::COLUMN_WIDTHS as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        $sheet->setSelectedCell('A1');
    }

    private function submittedAt(): Carbon
    {
        return $this->report->reimbursement->submitted_at ?? Carbon::now();
    }

    private static function text(Worksheet $sheet, string $cell, string $value): void
    {
        $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
    }
}
