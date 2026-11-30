<?php

namespace App\Services\Export;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Satu file .xlsx Kasku. Sheet dibuat berurutan lewat sheet(), lalu diunduh lewat download().
 */
final class Workbook
{
    public const CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private Spreadsheet $spreadsheet;

    private bool $hasSheet = false;

    public function __construct(string $title)
    {
        $this->spreadsheet = new Spreadsheet;
        $this->spreadsheet->getProperties()->setCreator('Kasku')->setTitle($title);
        $this->spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
    }

    public function sheet(string $title): SheetWriter
    {
        return new SheetWriter($this->worksheet($title));
    }

    /**
     * Sheet kosong untuk tata letak bebas (misalnya format EXPENSE kantor).
     */
    public function worksheet(string $title): Worksheet
    {
        $worksheet = $this->hasSheet ? $this->spreadsheet->createSheet() : $this->spreadsheet->getActiveSheet();
        $worksheet->setTitle($title);
        $this->hasSheet = true;

        return $worksheet;
    }

    public function download(string $fileName): StreamedResponse
    {
        $this->spreadsheet->setActiveSheetIndex(0);
        $spreadsheet = $this->spreadsheet;

        return response()->streamDownload(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $fileName, [
            'Content-Type' => self::CONTENT_TYPE,
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
