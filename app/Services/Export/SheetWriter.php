<?php

namespace App\Services\Export;

use DateTimeInterface;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Penulis baris demi baris untuk satu sheet Excel dengan format Kasku: nominal sebagai angka berformat rupiah,
 * tanggal sebagai tanggal Excel, teks selalu ditulis eksplisit sebagai teks (tidak pernah dievaluasi sebagai rumus).
 */
final class SheetWriter
{
    public const TEXT = 'text';

    public const MONEY = 'money';

    public const DATE = 'date';

    public const NUMBER = 'number';

    public const MONEY_FORMAT = '"Rp"#,##0;-"Rp"#,##0';

    public const DATE_FORMAT = 'dd/mm/yyyy';

    private int $row = 1;

    private ?int $headerRow = null;

    private int $maxColumn = 1;

    public function __construct(public readonly Worksheet $sheet) {}

    public function currentRow(): int
    {
        return $this->row;
    }

    public function title(string $text): self
    {
        $this->setText(1, $this->row, $text);
        $this->sheet->getStyle($this->cell(1, $this->row))->getFont()->setBold(true)->setSize(14);
        $this->row++;

        return $this;
    }

    /**
     * Baris "Label: nilai" di kepala sheet.
     */
    public function keyValue(string $label, string|int|DateTimeInterface $value, string $type = self::TEXT): self
    {
        $this->setText(1, $this->row, $label);
        $this->sheet->getStyle($this->cell(1, $this->row))->getFont()->setBold(true);
        $this->write(2, $this->row, $value, $type);
        $this->row++;

        return $this;
    }

    public function blank(): self
    {
        $this->row++;

        return $this;
    }

    /**
     * Header tabel tebal dengan latar abu muda. Header pertama yang ditulis menjadi batas freeze pane.
     *
     * @param  list<string>  $labels
     */
    public function header(array $labels): self
    {
        foreach ($labels as $index => $label) {
            $this->setText($index + 1, $this->row, $label);
        }

        $range = $this->cell(1, $this->row).':'.$this->cell(count($labels), $this->row);
        $style = $this->sheet->getStyle($range);
        $style->getFont()->setBold(true);
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F1F0EB');
        $style->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN);

        $this->headerRow ??= $this->row;
        $this->maxColumn = max($this->maxColumn, count($labels));
        $this->row++;

        return $this;
    }

    /**
     * @param  list<string|int|DateTimeInterface|null>  $values
     * @param  list<string>  $types  tipe per kolom: text, money, date, number
     */
    public function row(array $values, array $types, bool $bold = false): self
    {
        foreach ($values as $index => $value) {
            $this->write($index + 1, $this->row, $value, $types[$index] ?? self::TEXT);
        }

        if ($bold) {
            $range = $this->cell(1, $this->row).':'.$this->cell(count($values), $this->row);
            $this->sheet->getStyle($range)->getFont()->setBold(true);
            $this->sheet->getStyle($range)->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
        }

        $this->maxColumn = max($this->maxColumn, count($values));
        $this->row++;

        return $this;
    }

    /**
     * Baris Total dengan rumus SUM pada kolom nominal untuk baris data dari $firstDataRow sampai baris sebelum Total.
     */
    public function sumRow(string $label, int $labelColumn, int $moneyColumn, int $firstDataRow): self
    {
        $lastDataRow = $this->row - 1;
        $this->setText($labelColumn, $this->row, $label);

        $column = Coordinate::stringFromColumnIndex($moneyColumn);
        $formula = $lastDataRow >= $firstDataRow ? "=SUM({$column}{$firstDataRow}:{$column}{$lastDataRow})" : '=0';
        $this->sheet->setCellValueExplicit($this->cell($moneyColumn, $this->row), $formula, DataType::TYPE_FORMULA);
        $this->sheet->getStyle($this->cell($moneyColumn, $this->row))->getNumberFormat()->setFormatCode(self::MONEY_FORMAT);

        $range = $this->cell(1, $this->row).':'.$this->cell(max($moneyColumn, $this->maxColumn), $this->row);
        $this->sheet->getStyle($range)->getFont()->setBold(true);
        $this->sheet->getStyle($range)->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);
        $this->row++;

        return $this;
    }

    /**
     * Bekukan baris header tabel dan atur lebar kolom otomatis.
     */
    public function finish(): void
    {
        if ($this->headerRow !== null) {
            $this->sheet->freezePane('A'.($this->headerRow + 1));
        }

        for ($column = 1; $column <= $this->maxColumn; $column++) {
            $this->sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column))->setAutoSize(true);
        }

        $this->sheet->setSelectedCell('A1');
    }

    private function write(int $column, int $row, string|int|DateTimeInterface|null $value, string $type): void
    {
        $cell = $this->cell($column, $row);

        if ($value === null) {
            return;
        }

        match ($type) {
            self::MONEY, self::NUMBER => $this->sheet->setCellValueExplicit($cell, (int) $value, DataType::TYPE_NUMERIC),
            self::DATE => $this->sheet->setCellValueExplicit($cell, Date::dateTimeToExcel($value), DataType::TYPE_NUMERIC),
            default => $this->setText($column, $row, (string) $value),
        };

        if ($type === self::MONEY) {
            $this->sheet->getStyle($cell)->getNumberFormat()->setFormatCode(self::MONEY_FORMAT);
        } elseif ($type === self::DATE) {
            $this->sheet->getStyle($cell)->getNumberFormat()->setFormatCode(self::DATE_FORMAT);
        }
    }

    private function setText(int $column, int $row, string $value): void
    {
        $this->sheet->setCellValueExplicit($this->cell($column, $row), $value, DataType::TYPE_STRING);
    }

    private function cell(int $column, int $row): string
    {
        return Coordinate::stringFromColumnIndex($column).$row;
    }
}
