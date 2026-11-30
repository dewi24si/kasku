<?php

namespace Tests\Feature\Admin;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\Support\BuildsTeamProject;
use Tests\TestCase;

class TeamProjectExcelTest extends TestCase
{
    use BuildsTeamProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildTeamProject();
    }

    public function test_recap_has_summary_sheet_and_one_expense_sheet_per_member(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.proyek.rekap-excel', $this->teamProject));
        $this->assertStringContainsString('REKAP_PROYEK_TIM_HANGGAR_', (string) $response->headers->get('content-disposition'));
        $spreadsheet = $this->spreadsheetFrom($response);

        $this->assertSame(['Ringkasan', 'ANDI_ANGGOTA', 'BUDI_ANGGOTA'], $spreadsheet->getSheetNames());

        $summary = $spreadsheet->getSheetByName('Ringkasan');
        $andiRow = $this->findRow($summary, 'B', 'Andi Anggota');
        $this->assertEquals(2_000_000, $summary->getCell("E{$andiRow}")->getValue());
        $this->assertEquals(450_000, $summary->getCell("F{$andiRow}")->getValue());
        $this->assertEquals(1_550_000, $summary->getCell("G{$andiRow}")->getValue());

        $budiRow = $this->findRow($summary, 'B', 'Budi Anggota');
        $this->assertEquals(0, $summary->getCell("E{$budiRow}")->getValue());
        $this->assertEquals(500_000, $summary->getCell("F{$budiRow}")->getValue());
        $this->assertEquals(-500_000, $summary->getCell("G{$budiRow}")->getValue());

        $totalRow = $this->findRow($summary, 'B', 'TOTAL TIM');
        $this->assertEquals(2_000_000, $summary->getCell("E{$totalRow}")->getValue());
        $this->assertEquals(950_000, $summary->getCell("F{$totalRow}")->getValue());
        $this->assertEquals(1_050_000, $summary->getCell("G{$totalRow}")->getValue());

        $andi = $spreadsheet->getSheetByName('ANDI_ANGGOTA');
        $this->assertSame('EXPENSE PROYEK TIM HANGGAR', $andi->getCell('A1')->getValue());
        $this->assertSame('Anggota : Andi Anggota', $andi->getCell('A3')->getValue());
        $this->assertSame(['NO.', 'URAIAN', 'TANGGAL', 'DEBET', 'KREDIT'], [
            $andi->getCell('A6')->getValue(), $andi->getCell('B6')->getValue(), $andi->getCell('C6')->getValue(),
            $andi->getCell('D6')->getValue(), $andi->getCell('E6')->getValue(),
        ]);
        $this->assertSame('Uang pegangan tim', $andi->getCell('B7')->getValue());
        $this->assertEquals(2_000_000, $andi->getCell('E7')->getValue());
        $this->assertSame('Sewa mobil tim', $andi->getCell('B8')->getValue());
        $this->assertSame('Parkir tim ( no struk )', $andi->getCell('B9')->getValue());
        $this->assertSame('TOTAL', $andi->getCell('B10')->getValue());
        $this->assertEquals(450_000, $andi->getCell('D10')->getCalculatedValue());
        $this->assertEquals(2_000_000, $andi->getCell('E10')->getCalculatedValue());
        $this->assertSame('SISA', $andi->getCell('B11')->getValue());
        $this->assertEquals(1_550_000, $andi->getCell('E11')->getCalculatedValue());

        $budi = $spreadsheet->getSheetByName('BUDI_ANGGOTA');
        $this->assertSame('Bensin tim Budi ( no struk )', $budi->getCell('B7')->getValue());
        $this->assertEquals(-500_000, $budi->getCell('E9')->getCalculatedValue());

        $allText = collect($spreadsheet->getAllSheets())
            ->map(fn (Worksheet $sheet): string => json_encode($sheet->toArray()))
            ->implode(' ');
        $this->assertStringNotContainsString('Jajan rahasia Andi', $allText);
        $this->assertStringNotContainsString('Belanja proyek pribadi rahasia', $allText);
        $this->assertStringNotContainsString('Proyek Pribadi Andi', $allText);
    }

    public function test_recap_follows_the_selected_date_range(): void
    {
        $spreadsheet = $this->spreadsheetFrom($this->actingAs($this->admin)->get(route('admin.proyek.rekap-excel', [
            $this->teamProject, 'dari' => '2026-11-06', 'sampai' => '2026-11-06',
        ])));

        $summary = $spreadsheet->getSheetByName('Ringkasan');
        $andiRow = $this->findRow($summary, 'B', 'Andi Anggota');
        $this->assertEquals(0, $summary->getCell("E{$andiRow}")->getValue());
        $this->assertEquals(150_000, $summary->getCell("F{$andiRow}")->getValue());

        $andi = $spreadsheet->getSheetByName('ANDI_ANGGOTA');
        $this->assertSame('Parkir tim ( no struk )', $andi->getCell('B7')->getValue());
        $this->assertSame('TOTAL', $andi->getCell('B8')->getValue());
    }

    public function test_recap_still_includes_removed_member(): void
    {
        $this->teamProject->members()->detach($this->budi->id);

        $summary = $this->spreadsheetFrom($this->actingAs($this->admin)->get(route('admin.proyek.rekap-excel', $this->teamProject)))
            ->getSheetByName('Ringkasan');

        $budiRow = $this->findRow($summary, 'B', 'Budi Anggota');
        $this->assertSame('Sudah dikeluarkan', $summary->getCell("D{$budiRow}")->getValue());
        $this->assertEquals(500_000, $summary->getCell("F{$budiRow}")->getValue());
    }

    public function test_recap_is_refused_for_personal_project_and_regular_user(): void
    {
        $this->actingAs($this->admin)->get(route('admin.proyek.rekap-excel', $this->andiPersonalProject))->assertForbidden();
        $this->actingAs($this->andi)->get(route('admin.proyek.rekap-excel', $this->teamProject))->assertForbidden();
    }

    private function spreadsheetFrom(TestResponse $response): Spreadsheet
    {
        $response->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'kasku').'.xlsx';
        file_put_contents($path, $response->streamedContent());

        try {
            return IOFactory::createReader('Xlsx')->load($path);
        } finally {
            @unlink($path);
        }
    }

    private function findRow(Worksheet $sheet, string $column, string $value): int
    {
        foreach ($sheet->getRowIterator() as $row) {
            if ($sheet->getCell($column.$row->getRowIndex())->getValue() === $value) {
                return $row->getRowIndex();
            }
        }

        $this->fail("Baris \"{$value}\" tidak ditemukan di sheet {$sheet->getTitle()}.");
    }
}
