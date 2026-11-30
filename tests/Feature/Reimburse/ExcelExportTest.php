<?php

namespace Tests\Feature\Reimburse;

use App\Models\Category;
use App\Models\Project;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Export\SheetWriter;
use App\Services\Reimburse\ReimbursementManager;
use App\TransactionSource;
use App\TransactionType;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

class ExcelExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CategorySeeder::class);
        $this->travelTo('2026-11-20 09:00:00');
    }

    public function test_guest_cannot_download_any_excel(): void
    {
        $reimbursement = Reimbursement::factory()->create();

        $this->get(route('reimburse.excel', $reimbursement))->assertRedirect(route('login'));
        $this->get(route('reimburse.ekspor-excel', ['start_date' => '2026-11-01', 'end_date' => '2026-11-30']))->assertRedirect(route('login'));
        $this->get(route('riwayat.ekspor-excel'))->assertRedirect(route('login'));
    }

    public function test_other_user_cannot_download_reimbursement_or_project_excel(): void
    {
        $reimbursement = Reimbursement::factory()->create();
        $project = Project::factory()->create();
        $intruder = User::factory()->create();

        $this->actingAs($intruder)->get(route('reimburse.excel', $reimbursement))->assertForbidden();
        $this->actingAs($intruder)
            ->get(route('reimburse.ekspor-excel', ['project_id' => $project->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-30']))
            ->assertForbidden();
    }

    public function test_owner_downloads_reimbursement_excel_with_separate_sheets(): void
    {
        [$user, $reimbursement] = $this->submittedReimbursement();

        $response = $this->actingAs($user)->get(route('reimburse.excel', $reimbursement));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('Kasku-Reimburse-RB-202611-001-2026-11.xlsx', $response->headers->get('content-disposition'));

        $spreadsheet = $this->spreadsheetFrom($response);
        $this->assertSame(['Ringkasan', 'Pengeluaran', 'Pemasukan'], $spreadsheet->getSheetNames());

        $expenses = $spreadsheet->getSheetByName('Pengeluaran');
        $this->assertSame(['No', 'Tanggal', 'Proyek', 'Keperluan', 'Kategori', 'Nominal', 'Struk', 'Status'], $this->rowValues($expenses, 1, 8));
        $this->assertSame(3, $this->dataRowCount($expenses));
        $this->assertSame('Diajukan', $expenses->getCell('H2')->getValue());
        $this->assertSame('Tidak', $expenses->getCell('G2')->getValue());

        $this->assertSame(0, $this->dataRowCount($spreadsheet->getSheetByName('Pemasukan')));

        $summary = $spreadsheet->getSheetByName('Ringkasan');
        $this->assertSheetContains($summary, 'RB-202611-001');
        $this->assertSheetContains($summary, 'PT Maju Bersama');
    }

    public function test_amounts_are_numbers_with_rupiah_format_and_totals_use_sum(): void
    {
        [$user, $reimbursement] = $this->submittedReimbursement();

        $expenses = $this->spreadsheetFrom($this->actingAs($user)->get(route('reimburse.excel', $reimbursement)))->getSheetByName('Pengeluaran');

        $amountCell = $expenses->getCell('F2');
        $this->assertSame(DataType::TYPE_NUMERIC, $amountCell->getDataType());
        $this->assertIsNumeric($amountCell->getValue());
        $this->assertSame(SheetWriter::MONEY_FORMAT, $expenses->getStyle('F2')->getNumberFormat()->getFormatCode());

        $dateCell = $expenses->getCell('B2');
        $this->assertSame(DataType::TYPE_NUMERIC, $dateCell->getDataType());
        $this->assertSame('dd/mm/yyyy', $expenses->getStyle('B2')->getNumberFormat()->getFormatCode());

        $totalCell = $expenses->getCell('F5');
        $this->assertSame('=SUM(F2:F4)', $totalCell->getValue());
        $this->assertEquals(87500, $totalCell->getCalculatedValue());
        $this->assertSame('A2', $expenses->getFreezePane());
        $this->assertTrue($expenses->getStyle('A1')->getFont()->getBold());
    }

    public function test_reimbursed_excel_lists_replacement_income_per_project_and_difference_is_zero(): void
    {
        [$user, $reimbursement] = $this->submittedReimbursement();
        app(ReimbursementManager::class)->markReimbursed($reimbursement);

        $spreadsheet = $this->spreadsheetFrom($this->actingAs($user)->get(route('reimburse.excel', $reimbursement)));

        $incomes = $spreadsheet->getSheetByName('Pemasukan');
        $this->assertSame(2, $this->dataRowCount($incomes));
        $this->assertSheetContains($incomes, 'Penggantian reimburse RB-202611-001 (BPBD)');
        $this->assertSheetContains($incomes, 'Penggantian reimburse RB-202611-001 (Dinas PU)');
        $this->assertEquals(87500, $incomes->getCell('F4')->getCalculatedValue());

        $expenses = $spreadsheet->getSheetByName('Pengeluaran');
        $this->assertSheetDoesNotContain($expenses, 'Penggantian reimburse');
        $this->assertSame('Sudah diganti', $expenses->getCell('H2')->getValue());

        $summary = $spreadsheet->getSheetByName('Ringkasan');
        $this->assertSheetDoesNotContain($summary, 'Tanpa proyek');

        foreach (['BPBD' => 75000, 'Dinas PU' => 12500, 'Total' => 87500] as $label => $amount) {
            $row = $this->findRow($summary, $label);
            $this->assertEquals($amount, $summary->getCell("C{$row}")->getValue(), $label);
            $this->assertEquals($amount, $summary->getCell("D{$row}")->getValue(), $label);
            $this->assertEquals(0, $summary->getCell("E{$row}")->getValue(), $label);
            $this->assertSame('Lunas', $summary->getCell("F{$row}")->getValue(), $label);
        }
    }

    public function test_cancelled_reimbursement_excel_is_still_downloadable_and_marked(): void
    {
        [$user, $reimbursement] = $this->submittedReimbursement();
        app(ReimbursementManager::class)->cancel($reimbursement);

        $response = $this->actingAs($user)->get(route('reimburse.excel', $reimbursement));
        $this->assertStringContainsString('Kasku-Reimburse-RB-202611-001-2026-11-DIBATALKAN.xlsx', $response->headers->get('content-disposition'));
        $spreadsheet = $this->spreadsheetFrom($response);

        $summary = $spreadsheet->getSheetByName('Ringkasan');
        $this->assertSame('LAPORAN REIMBURSE - DIBATALKAN', $summary->getCell('A1')->getValue());
        $this->assertSheetContains($summary, 'DIBATALKAN pada 20/11/2026');
        $this->assertSame('Dibatalkan', $summary->getCell('F'.$this->findRow($summary, 'Total'))->getValue());
        $this->assertSheetDoesNotContain($summary, 'perlu diganti kantor');

        $expenses = $spreadsheet->getSheetByName('Pengeluaran');
        $this->assertSame(3, $this->dataRowCount($expenses));
        $this->assertSame('Dibatalkan', $expenses->getCell('H2')->getValue());
        $this->assertEquals(87500, $expenses->getCell('F5')->getCalculatedValue());

        $this->actingAs(User::factory()->create())->get(route('reimburse.excel', $reimbursement))->assertForbidden();
    }

    public function test_project_excel_totals_and_difference_per_project(): void
    {
        $user = User::factory()->create();
        $bpbd = Project::factory()->for($user)->create(['name' => 'BPBD', 'client' => 'BPBD Riau', 'code' => 'PRJ-07']);
        $dinas = Project::factory()->for($user)->create(['name' => 'Dinas PU']);
        $income = Category::query()->whereNull('user_id')->where('type', TransactionType::Pemasukan)->where('name', 'Lainnya')->first();
        $transport = Category::query()->whereNull('user_id')->where('type', TransactionType::Pengeluaran)->where('name', 'Transport')->first();

        Transaction::factory()->for($user)->for($income)->income()->create(['project_id' => $bpbd->id, 'amount' => 1_000_000, 'transaction_date' => '2026-11-02', 'description' => 'Uang muka BPBD']);
        Transaction::factory()->for($user)->for($transport)->reimbursable()->create(['project_id' => $bpbd->id, 'amount' => 800_000, 'transaction_date' => '2026-11-05']);
        Transaction::factory()->for($user)->for($transport)->reimbursable()->create(['project_id' => $dinas->id, 'amount' => 150_000, 'transaction_date' => '2026-11-06']);
        Transaction::factory()->for($user)->for($transport)->reimbursable()->create(['project_id' => $dinas->id, 'amount' => 70_000, 'transaction_date' => '2026-10-15']);
        Transaction::factory()->for($user)->for($transport)->expense()->create(['amount' => 5_000, 'transaction_date' => '2026-11-07', 'description' => 'Jajan pribadi']);
        Transaction::factory()->for($user)->for($income)->income()->create(['amount' => 3_000_000, 'transaction_date' => '2026-11-01', 'description' => 'Gaji pribadi']);
        Transaction::factory()->reimbursable()->create(['amount' => 123_000, 'transaction_date' => '2026-11-05', 'description' => 'Milik orang lain']);

        $response = $this->actingAs($user)->get(route('reimburse.ekspor-excel', ['start_date' => '2026-11-01', 'end_date' => '2026-11-30']));
        $response->assertOk();
        $this->assertStringContainsString('Kasku-Reimburse-Semua-Proyek-2026-11.xlsx', $response->headers->get('content-disposition'));
        $spreadsheet = $this->spreadsheetFrom($response);

        $summary = $spreadsheet->getSheetByName('Ringkasan');
        $bpbdRow = $this->findRow($summary, 'BPBD');
        $this->assertSame('BPBD Riau · PRJ-07', $summary->getCell("B{$bpbdRow}")->getValue());
        $this->assertEquals(1_000_000, $summary->getCell("C{$bpbdRow}")->getValue());
        $this->assertEquals(800_000, $summary->getCell("D{$bpbdRow}")->getValue());
        $this->assertEquals(200_000, $summary->getCell("E{$bpbdRow}")->getValue());
        $this->assertSame('Sisa dana', $summary->getCell("F{$bpbdRow}")->getValue());

        $dinasRow = $this->findRow($summary, 'Dinas PU');
        $this->assertEquals(-150_000, $summary->getCell("E{$dinasRow}")->getValue());
        $this->assertSame('Kurang, perlu diganti kantor', $summary->getCell("F{$dinasRow}")->getValue());

        $totalRow = $this->findRow($summary, 'Total');
        $this->assertEquals(50_000, $summary->getCell("E{$totalRow}")->getValue());

        $expenses = $spreadsheet->getSheetByName('Pengeluaran');
        $this->assertSame(2, $this->dataRowCount($expenses));
        $this->assertSheetDoesNotContain($expenses, 'Jajan pribadi');
        $this->assertSheetDoesNotContain($expenses, 'Milik orang lain');
        $this->assertSheetDoesNotContain($expenses, 'Uang muka BPBD');

        $incomes = $spreadsheet->getSheetByName('Pemasukan');
        $this->assertSame(1, $this->dataRowCount($incomes));
        $this->assertSheetContains($incomes, 'Uang muka BPBD');
        $this->assertSheetDoesNotContain($incomes, 'Gaji pribadi');

        $onlyDinas = $this->spreadsheetFrom($this->actingAs($user)->get(route('reimburse.ekspor-excel', [
            'project_id' => $dinas->id, 'start_date' => '2026-10-01', 'end_date' => '2026-11-30',
        ])));
        $this->assertSame(2, $this->dataRowCount($onlyDinas->getSheetByName('Pengeluaran')));
        $this->assertSame(0, $this->dataRowCount($onlyDinas->getSheetByName('Pemasukan')));
        $this->assertSheetDoesNotContain($onlyDinas->getSheetByName('Ringkasan'), 'BPBD');
    }

    public function test_project_excel_validates_date_range(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('reimburse.ekspor-excel', ['start_date' => '2026-11-30', 'end_date' => '2026-11-01']))
            ->assertSessionHasErrors('end_date');
    }

    public function test_history_excel_applies_filters_and_separates_types(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create(['name' => 'BPBD']);
        $food = Category::query()->whereNull('user_id')->where('name', 'Makan & Minum')->first();
        $salary = Category::query()->whereNull('user_id')->where('name', 'Gaji')->first();

        Transaction::factory()->for($user)->for($food)->expense()->create(['amount' => 25_000, 'transaction_date' => '2026-11-03', 'description' => 'Nasi padang', 'source' => TransactionSource::Chat, 'project_id' => $project->id]);
        Transaction::factory()->for($user)->for($food)->expense()->create(['amount' => 15_000, 'transaction_date' => '2026-11-04', 'description' => 'Bakso']);
        Transaction::factory()->for($user)->for($salary)->income()->create(['amount' => 3_000_000, 'transaction_date' => '2026-11-01', 'description' => 'Gaji November', 'source' => TransactionSource::Rutin]);
        Transaction::factory()->for($user)->for($food)->expense()->create(['amount' => 99_000, 'transaction_date' => '2026-10-20', 'description' => 'Bulan lalu']);
        Transaction::factory()->for($food)->expense()->create(['amount' => 77_000, 'transaction_date' => '2026-11-05', 'description' => 'Punya orang lain']);

        $response = $this->actingAs($user)->get(route('riwayat.ekspor-excel', ['period' => '2026-11']));
        $response->assertOk();
        $this->assertStringContainsString('Kasku-Transaksi-2026-11.xlsx', $response->headers->get('content-disposition'));
        $spreadsheet = $this->spreadsheetFrom($response);

        $this->assertSame(['Ringkasan', 'Pemasukan', 'Pengeluaran'], $spreadsheet->getSheetNames());

        $expenses = $spreadsheet->getSheetByName('Pengeluaran');
        $this->assertSame(['No', 'Tanggal', 'Deskripsi', 'Kategori', 'Proyek', 'Sumber', 'Nominal'], $this->rowValues($expenses, 1, 7));
        $this->assertSame(2, $this->dataRowCount($expenses));
        $this->assertSame('Nasi padang', $expenses->getCell('C2')->getValue());
        $this->assertSame('BPBD', $expenses->getCell('E2')->getValue());
        $this->assertSame('Chat', $expenses->getCell('F2')->getValue());
        $this->assertEquals(40_000, $expenses->getCell('G4')->getCalculatedValue());
        $this->assertSheetDoesNotContain($expenses, 'Gaji November');
        $this->assertSheetDoesNotContain($expenses, 'Bulan lalu');
        $this->assertSheetDoesNotContain($expenses, 'Punya orang lain');

        $incomes = $spreadsheet->getSheetByName('Pemasukan');
        $this->assertSame(1, $this->dataRowCount($incomes));
        $this->assertSame('Rutin', $incomes->getCell('F2')->getValue());
        $this->assertSheetDoesNotContain($incomes, 'Nasi padang');

        $summary = $spreadsheet->getSheetByName('Ringkasan');
        $this->assertSheetContains($summary, 'November 2026');
        $this->assertEquals(3_000_000, $summary->getCell('B'.$this->findRow($summary, 'Total Pemasukan'))->getValue());
        $this->assertEquals(40_000, $summary->getCell('B'.$this->findRow($summary, 'Total Pengeluaran'))->getValue());
        $this->assertEquals(2_960_000, $summary->getCell('B'.$this->findRow($summary, 'Saldo'))->getValue());

        $searched = $this->spreadsheetFrom($this->actingAs($user)->get(route('riwayat.ekspor-excel', ['period' => '2026-11', 'search' => 'Bakso', 'type' => 'pengeluaran'])));
        $this->assertSame(1, $this->dataRowCount($searched->getSheetByName('Pengeluaran')));
        $this->assertSame(0, $this->dataRowCount($searched->getSheetByName('Pemasukan')));
    }

    public function test_text_starting_with_formula_characters_is_stored_as_text(): void
    {
        $user = User::factory()->create();
        Transaction::factory()->for($user)->expense()->create(['description' => '=HYPERLINK("http://contoh.test")', 'transaction_date' => '2026-11-03']);

        $expenses = $this->spreadsheetFrom($this->actingAs($user)->get(route('riwayat.ekspor-excel')))->getSheetByName('Pengeluaran');

        $this->assertSame(DataType::TYPE_STRING, $expenses->getCell('C2')->getDataType());
    }

    public function test_exports_are_throttled(): void
    {
        $user = User::factory()->create();

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->actingAs($user)->get(route('riwayat.ekspor-excel'))->assertOk();
        }

        $this->actingAs($user)->get(route('riwayat.ekspor-excel'))->assertTooManyRequests();
    }

    /**
     * @return array{0: User, 1: Reimbursement}
     */
    private function submittedReimbursement(): array
    {
        $user = User::factory()->create(['company_name' => 'PT Maju Bersama', 'position' => 'Staf IT']);
        $bpbd = Project::factory()->for($user)->create(['name' => 'BPBD']);
        $dinas = Project::factory()->for($user)->create(['name' => 'Dinas PU']);
        $transport = Category::query()->whereNull('user_id')->where('name', 'Transport')->first();

        foreach ([[$bpbd, 45_000], [$bpbd, 30_000], [$dinas, 12_500]] as [$project, $amount]) {
            Transaction::factory()->for($user)->for($transport)->reimbursable()->create([
                'project_id' => $project->id,
                'amount' => $amount,
                'transaction_date' => '2026-11-10',
            ]);
        }

        $reimbursement = app(ReimbursementManager::class)->submit($user, $user->transactions()->pluck('id')->all());

        return [$user, $reimbursement];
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

    /**
     * @return list<mixed>
     */
    private function rowValues(Worksheet $sheet, int $row, int $columns): array
    {
        return array_map(fn (int $column): mixed => $sheet->getCell([$column, $row])->getValue(), range(1, $columns));
    }

    /**
     * Jumlah baris data di bawah header (baris 1) dan di atas baris Total.
     */
    private function dataRowCount(Worksheet $sheet): int
    {
        return $sheet->getHighestDataRow() - 2;
    }

    private function findRow(Worksheet $sheet, string $firstColumnValue): int
    {
        foreach ($sheet->getRowIterator() as $row) {
            if ($sheet->getCell('A'.$row->getRowIndex())->getValue() === $firstColumnValue) {
                return $row->getRowIndex();
            }
        }

        $this->fail("Baris \"{$firstColumnValue}\" tidak ditemukan di sheet {$sheet->getTitle()}.");
    }

    private function assertSheetContains(Worksheet $sheet, string $needle): void
    {
        $this->assertStringContainsString($needle, json_encode($sheet->toArray(null, false, false), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function assertSheetDoesNotContain(Worksheet $sheet, string $needle): void
    {
        $this->assertStringNotContainsString($needle, json_encode($sheet->toArray(null, false, false), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
