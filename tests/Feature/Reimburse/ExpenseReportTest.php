<?php

namespace Tests\Feature\Reimburse;

use App\Livewire\Chat;
use App\Livewire\Reimburse;
use App\Livewire\TransactionForm;
use App\Models\Category;
use App\Models\Project;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ai\PromptBuilder;
use App\Services\Export\ExpenseWorkbook;
use App\Services\Reimburse\ReimbursementManager;
use App\SettlementType;
use App\TransactionType;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\Support\FakesClaude;
use Tests\TestCase;

class ExpenseReportTest extends TestCase
{
    use FakesClaude, RefreshDatabase;

    private User $user;

    private Project $project;

    private ReimbursementManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CategorySeeder::class);
        $this->travelTo('2026-11-20 09:00:00');

        $this->user = User::factory()->create(['name' => 'Pengguna Contoh', 'supervisor_name' => 'Bapak Pembimbing', 'position' => 'Staf IT (Magang)']);
        $this->project = Project::factory()->for($this->user)->create(['name' => 'Command Center Lanud']);
        $this->manager = app(ReimbursementManager::class);
    }

    public function test_project_income_is_listed_as_credit_and_can_be_submitted(): void
    {
        $advance = $this->income(1_000_000, '2026-11-02', 'Uang pegangan survei');
        $expense = $this->expense(68_000, '2026-11-03', 'Grab ke lokasi survei');
        $this->income(500_000, '2026-11-04', 'Pemasukan pribadi', project: false);

        $component = Livewire::actingAs($this->user)->test(Reimburse::class)
            ->assertSee('Uang pegangan survei')
            ->assertSee('Uang masuk')
            ->assertDontSee('Pemasukan pribadi')
            ->set('selectedTransactionIds', [(string) $advance->id, (string) $expense->id])
            ->call('createReport')
            ->assertDispatched('toast', type: 'success');

        $reimbursement = Reimbursement::query()->sole();
        $this->assertSame($this->project->id, $reimbursement->project_id);
        $this->assertSame([$advance->id], $reimbursement->creditItems()->pluck('id')->all());
        $this->assertSame([$expense->id], $reimbursement->transactions()->pluck('id')->all());
        $this->assertSame(Transaction::ROLE_ITEM, $advance->fresh()->reimbursement_role);
        $this->assertSame(932_000, $reimbursement->balance());

        $component->assertDontSee('Uang pegangan survei</p>', false);
    }

    public function test_submitted_project_income_is_locked(): void
    {
        $advance = $this->income(1_000_000, '2026-11-02', 'Uang pegangan survei');
        $this->manager->submit($this->user, [$advance->id]);

        Livewire::actingAs($this->user)->test(TransactionForm::class)
            ->call('open', $advance->id)
            ->assertSee('sedang diajukan di laporan reimburse')
            ->set('amount', 2_000_000)
            ->call('save')
            ->assertHasErrors(['amount'])
            ->call('delete')
            ->assertDispatched('toast', type: 'error');

        $this->assertSame(1_000_000, $advance->fresh()->amount);
        $this->assertNotSoftDeleted($advance);
    }

    public function test_report_with_mixed_projects_is_rejected(): void
    {
        $other = Project::factory()->for($this->user)->create(['name' => 'Integrasi CCTV Hanggar']);
        $first = $this->expense(68_000, '2026-11-03', 'Grab survei');
        $second = Transaction::factory()->for($this->user)->reimbursable()->create(['project_id' => $other->id, 'amount' => 150_000]);

        $component = Livewire::actingAs($this->user)->test(Reimburse::class)
            ->set('selectedTransactionIds', [(string) $first->id, (string) $second->id])
            ->assertSee(ReimbursementManager::MIXED_PROJECTS_MESSAGE);

        $this->assertTrue($component->instance()->selectedSummary['mixed']);

        $component->call('createReport')->assertDispatched('toast', type: 'error', message: ReimbursementManager::MIXED_PROJECTS_MESSAGE);
        $this->assertDatabaseCount('reimbursements', 0);

        $withoutProject = Transaction::factory()->for($this->user)->reimbursable()->create(['amount' => 5_000]);
        $this->expectException(InvalidArgumentException::class);
        $this->manager->submit($this->user, [$first->id, $withoutProject->id]);
    }

    public function test_rows_without_project_form_one_report(): void
    {
        $first = Transaction::factory()->for($this->user)->reimbursable()->create(['amount' => 5_000]);
        $second = Transaction::factory()->for($this->user)->reimbursable()->create(['amount' => 7_000]);

        $reimbursement = $this->manager->submit($this->user, [$first->id, $second->id]);

        $this->assertNull($reimbursement->project_id);
        $this->assertSame(-12_000, $reimbursement->balance());
    }

    public function test_carried_balance_opens_next_report_for_same_project_and_stays_on_redownload(): void
    {
        $first = $this->submitAndSettle(SettlementType::CarriedForward, credit: 1_000_000, debit: 350_500);
        $this->assertSame(649_500, $first->balance());

        $otherProject = Project::factory()->for($this->user)->create(['name' => 'Integrasi CCTV Hanggar']);
        $otherExpense = Transaction::factory()->for($this->user)->reimbursable()->create(['project_id' => $otherProject->id, 'amount' => 10_000]);
        $other = $this->manager->submit($this->user, [$otherExpense->id]);
        $this->assertSame(0, $other->carried_in_amount);

        $this->income(2_000_000, '2026-11-15', 'Uang pegangan tahap 2');
        $this->expense(72_000, '2026-11-16', 'Taksi ke lanud');

        Livewire::actingAs($this->user)->test(Reimburse::class)
            ->assertSee('Sisa uang periode sebelumnya')
            ->assertSee('+Rp649.500')
            ->assertSee('Sisa Rp2.577.500');
        $second = $this->manager->submit($this->user, $this->unsubmittedIds());

        $this->assertSame(649_500, $second->carried_in_amount);
        $this->assertSame($first->id, $second->carried_from_reimbursement_id);
        $this->assertSame(649_500 + 2_000_000 - 72_000, $second->balance());

        $sheet = $this->downloadExcel($second)->getActiveSheet();
        $this->assertSame('Sisa uang periode sebelumnya (ECF '.$first->code.')', $sheet->getCell('B7')->getValue());
        $this->assertNull($sheet->getCell('C7')->getValue());
        $this->assertNull($sheet->getCell('D7')->getValue());
        $this->assertEquals(649_500, $sheet->getCell('E7')->getValue());
        $this->assertSame('Uang pegangan tahap 2', $sheet->getCell('B8')->getValue());

        $this->travelTo('2026-12-05 09:00:00');
        $again = $this->downloadExcel($second)->getActiveSheet();
        $this->assertEquals(649_500, $again->getCell('E7')->getValue());
        $this->assertEquals(649_500 + 2_000_000 - 72_000, $again->getCell('E11')->getCalculatedValue());

        $this->assertNull(Reimbursement::pendingCarryFor($this->user, $this->project->id));
    }

    public function test_carry_is_available_again_after_next_report_is_cancelled(): void
    {
        $first = $this->submitAndSettle(SettlementType::CarriedForward, credit: 300_000, debit: 100_000);
        $this->expense(50_000, '2026-11-16', 'Parkir');
        $second = $this->manager->submit($this->user, $this->unsubmittedIds());
        $this->assertSame(200_000, $second->carried_in_amount);

        $this->manager->cancel($second);
        $third = $this->manager->submit($this->user, $this->unsubmittedIds());

        $this->assertSame(200_000, $third->carried_in_amount);
        $this->assertSame($first->id, $third->carried_from_reimbursement_id);
        $this->assertSame(200_000, $second->fresh()->carried_in_amount);
    }

    public function test_settling_shortfall_creates_replacement_income(): void
    {
        $reimbursement = $this->submitAndSettle(SettlementType::Reimbursed, credit: 100_000, debit: 145_000);

        $income = $reimbursement->settlementTransactions()->sole();
        $this->assertSame(TransactionType::Pemasukan, $income->type);
        $this->assertSame(45_000, $income->amount);
        $this->assertSame("Penggantian kekurangan ECF {$reimbursement->code}", $income->description);
        $this->assertSame($this->project->id, $income->project_id);
        $this->assertSame(Transaction::ROLE_SETTLEMENT, $income->reimbursement_role);
        $this->assertSame('Diganti kantor', $reimbursement->fresh()->settlementLabel());
        $this->assertSame(0, Transaction::query()->where('user_id', $this->user->id)->unsubmittedReportItems()->count());
    }

    public function test_returning_surplus_creates_non_reimbursable_expense(): void
    {
        $reimbursement = $this->submitAndSettle(SettlementType::Returned, credit: 500_000, debit: 120_000);

        $expense = $reimbursement->settlementTransactions()->sole();
        $this->assertSame(TransactionType::Pengeluaran, $expense->type);
        $this->assertSame(380_000, $expense->amount);
        $this->assertSame("Pengembalian sisa uang pegangan ECF {$reimbursement->code}", $expense->description);
        $this->assertSame($this->project->id, $expense->project_id);
        $this->assertFalse($expense->is_reimbursable);
        $this->assertSame('Sisa dikembalikan', $reimbursement->fresh()->settlementLabel());
        $this->assertNull(Reimbursement::pendingCarryFor($this->user, $this->project->id));
    }

    public function test_carrying_forward_and_balanced_settlements_create_no_transaction(): void
    {
        $carried = $this->submitAndSettle(SettlementType::CarriedForward, credit: 500_000, debit: 120_000);
        $this->assertSame(0, $carried->settlementTransactions()->count());
        $this->assertSame('Sisa dibawa ke periode berikutnya', $carried->fresh()->settlementLabel());

        $balanced = $this->submitAndSettle(SettlementType::Balanced, credit: 100_000, debit: 100_000, project: Project::factory()->for($this->user)->create());
        $this->assertSame(0, $balanced->settlementTransactions()->count());
        $this->assertSame('Lunas', $balanced->fresh()->settlementLabel());
    }

    public function test_settlement_option_must_match_balance(): void
    {
        $this->expense(45_000, '2026-11-03', 'Grab');
        $reimbursement = $this->manager->submit($this->user, $this->unsubmittedIds());

        foreach ([SettlementType::Returned, SettlementType::CarriedForward, SettlementType::Balanced] as $wrongType) {
            try {
                $this->manager->settle($reimbursement, $wrongType);
                $this->fail("{$wrongType->value} seharusnya ditolak untuk sisa negatif.");
            } catch (InvalidArgumentException) {
                $this->assertFalse($reimbursement->fresh()->isSettled());
            }
        }
    }

    public function test_settlement_dialog_offers_options_by_balance(): void
    {
        $this->income(500_000, '2026-11-02', 'Uang pegangan');
        $this->expense(120_000, '2026-11-03', 'Kabel LAN');
        $reimbursement = $this->manager->submit($this->user, $this->unsubmittedIds());

        Livewire::actingAs($this->user)->test(Reimburse::class)
            ->call('openSettlement', $reimbursement->id)
            ->assertSet('settlementChoice', 'returned')
            ->assertSee('Dikembalikan ke kantor')
            ->assertSee('Dibawa ke periode berikutnya')
            ->assertDontSee('Kantor mengganti kekurangan')
            ->set('settlementChoice', 'carried_forward')
            ->call('settle')
            ->assertDispatched('toast', type: 'success')
            ->assertSet('settlingReimbursementId', null)
            ->assertSee('Selesai')
            ->assertSee('Sisa dibawa ke periode berikutnya');

        $this->assertSame(SettlementType::CarriedForward, $reimbursement->fresh()->settlement_type);
    }

    public function test_unsettle_removes_settlement_transactions(): void
    {
        $reimbursement = $this->submitAndSettle(SettlementType::Returned, credit: 500_000, debit: 120_000);
        $expense = $reimbursement->settlementTransactions()->sole();

        Livewire::actingAs($this->user)->test(Reimburse::class)
            ->call('unsettle', $reimbursement->id)
            ->assertDispatched('toast', type: 'success');

        $reimbursement->refresh();
        $this->assertFalse($reimbursement->isSettled());
        $this->assertNull($reimbursement->settlement_type);
        $this->assertSoftDeleted($expense);
        $this->assertSame(0, $reimbursement->settlementTransactions()->count());
    }

    public function test_unsettle_is_blocked_when_carry_already_opened_another_report(): void
    {
        $first = $this->submitAndSettle(SettlementType::CarriedForward, credit: 300_000, debit: 100_000);
        $this->expense(50_000, '2026-11-16', 'Parkir');
        $this->manager->submit($this->user, $this->unsubmittedIds());

        Livewire::actingAs($this->user)->test(Reimburse::class)
            ->call('unsettle', $first->id)
            ->assertDispatched('toast', type: 'error');

        $this->assertTrue($first->fresh()->isSettled());
    }

    public function test_expense_excel_follows_office_format(): void
    {
        $this->income(1_140_000, '2026-06-28', 'Uang pegangan');
        $this->expense(44_908, '2026-07-02', 'Bensin perjalanan dinas');
        $withPhoto = $this->expense(25_000, '2026-07-03', 'Parkir bandara');
        Storage::fake('local');
        $withPhoto->update(['receipt_path' => UploadedFile::fake()->image('struk.jpg')->store('receipts', 'local')]);
        $reimbursement = $this->manager->submit($this->user, $this->unsubmittedIds());

        $response = $this->actingAs($this->user)->get(route('reimburse.excel', $reimbursement));
        $response->assertOk();
        $response->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString("EXPENSE_COMMAND_CENTER_LANUD_{$reimbursement->code}.xlsx", $response->headers->get('content-disposition'));

        $spreadsheet = $this->spreadsheetFrom($response);
        $this->assertSame(['20-11-2026_COMMAND_CENTER_LANUD'], $spreadsheet->getSheetNames());
        $sheet = $spreadsheet->getActiveSheet();

        $this->assertSame('EXPENSE COMMAND CENTER LANUD', $sheet->getCell('A1')->getValue());
        $this->assertTrue($sheet->getStyle('A1')->getFont()->getBold());
        $this->assertContains('A1:E1', array_keys($sheet->getMergeCells()));
        $this->assertSame("ECF No. : {$reimbursement->code}", $sheet->getCell('A3')->getValue());
        $this->assertSame('Date :', $sheet->getCell('D3')->getValue());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('E3')->getDataType());
        $this->assertSame('dd-mmm-yy', $sheet->getStyle('E3')->getNumberFormat()->getFormatCode());
        $this->assertSame('2026-11-20', Carbon::instance(Date::excelToDateTimeObject($sheet->getCell('E3')->getValue()))->toDateString());
        $this->assertSame('Periode : Juni sd Juli 2026', $sheet->getCell('A4')->getValue());

        $this->assertSame(['NO.', 'URAIAN', 'TANGGAL', 'DEBET', 'KREDIT'], array_map(fn (string $column) => $sheet->getCell($column.'6')->getValue(), ['A', 'B', 'C', 'D', 'E']));
        $this->assertTrue($sheet->getStyle('B6')->getFont()->getBold());

        $this->assertSame('Uang pegangan', $sheet->getCell('B7')->getValue());
        $this->assertNull($sheet->getCell('D7')->getValue());
        $this->assertEquals(1_140_000, $sheet->getCell('E7')->getValue());
        $this->assertSame('Bensin perjalanan dinas ( no struk )', $sheet->getCell('B8')->getValue());
        $this->assertEquals(44_908, $sheet->getCell('D8')->getValue());
        $this->assertNull($sheet->getCell('E8')->getValue());
        $this->assertSame('Parkir bandara', $sheet->getCell('B9')->getValue());

        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('C8')->getDataType());
        $this->assertSame('dd-mm-yy', $sheet->getStyle('C8')->getNumberFormat()->getFormatCode());
        $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('D8')->getDataType());
        $this->assertSame('#,##0', $sheet->getStyle('D8')->getNumberFormat()->getFormatCode());
        $this->assertSame('#,##0', $sheet->getStyle('E7')->getNumberFormat()->getFormatCode());

        $this->assertSame('TOTAL', $sheet->getCell('B10')->getValue());
        $this->assertContains('B10:C10', array_keys($sheet->getMergeCells()));
        $this->assertSame('=SUM(D7:D9)', $sheet->getCell('D10')->getValue());
        $this->assertSame('=SUM(E7:E9)', $sheet->getCell('E10')->getValue());
        $this->assertSame('SISA', $sheet->getCell('B11')->getValue());
        $this->assertSame('=E10-D10', $sheet->getCell('E11')->getValue());
        $this->assertEquals(1_070_092, $sheet->getCell('E11')->getCalculatedValue());

        $this->assertSame(11, $sheet->getHighestDataRow(), 'Sheet harus berakhir di baris SISA.');
        $this->assertSame('E', $sheet->getHighestDataColumn());
        $values = array_filter(array_merge(...$sheet->toArray(null, false, false)), fn ($value) => is_string($value));
        foreach (['Diajukan oleh', 'Disetujui oleh', 'Pengguna Contoh', 'Bapak Pembimbing', 'Staf IT (Magang)'] as $signatureText) {
            $this->assertNotContains($signatureText, $values);
        }

        foreach (['A' => 6, 'B' => 51, 'C' => 11, 'D' => 14, 'E' => 14] as $column => $width) {
            $this->assertEquals($width, $sheet->getColumnDimension($column)->getWidth(), $column);
        }
    }

    public function test_negative_balance_shows_minus_in_excel(): void
    {
        $this->expense(150_000, '2026-11-03', 'Bensin ke hanggar');
        $reimbursement = $this->manager->submit($this->user, $this->unsubmittedIds());

        $sheet = $this->downloadExcel($reimbursement)->getActiveSheet();

        $this->assertEquals(-150_000, $sheet->getCell('E9')->getCalculatedValue());
        $this->assertSame('-150,000', $sheet->getCell('E9')->getFormattedValue());
    }

    public function test_cancelled_report_excel_is_marked(): void
    {
        $this->expense(45_000, '2026-11-03', 'Grab');
        $reimbursement = $this->manager->submit($this->user, $this->unsubmittedIds());
        $this->manager->cancel($reimbursement);

        $response = $this->actingAs($this->user)->get(route('reimburse.excel', $reimbursement));
        $this->assertStringContainsString("EXPENSE_COMMAND_CENTER_LANUD_{$reimbursement->code}_DIBATALKAN.xlsx", $response->headers->get('content-disposition'));

        $sheet = $this->spreadsheetFrom($response)->getActiveSheet();
        $this->assertSame('EXPENSE COMMAND CENTER LANUD (DIBATALKAN)', $sheet->getCell('A1')->getValue());
        $this->assertSame('Grab ( no struk )', $sheet->getCell('B7')->getValue());
        $this->assertEquals(45_000, $sheet->getCell('D7')->getValue());
    }

    public function test_legacy_multi_project_report_downloads_one_sheet_per_project(): void
    {
        $other = Project::factory()->for($this->user)->create(['name' => 'Integrasi CCTV Hanggar']);
        $reimbursement = Reimbursement::factory()->for($this->user)->create(['code' => 'RB-202611-009', 'submitted_at' => now()]);
        Transaction::factory()->for($this->user)->reimbursable()->create(['reimbursement_id' => $reimbursement->id, 'project_id' => $this->project->id, 'amount' => 45_000, 'transaction_date' => '2026-11-03']);
        Transaction::factory()->for($this->user)->reimbursable()->create(['reimbursement_id' => $reimbursement->id, 'project_id' => $other->id, 'amount' => 12_500, 'transaction_date' => '2026-11-04']);

        $response = $this->actingAs($this->user)->get(route('reimburse.excel', $reimbursement));
        $this->assertStringContainsString('EXPENSE_MULTI_PROYEK_RB-202611-009.xlsx', $response->headers->get('content-disposition'));
        $spreadsheet = $this->spreadsheetFrom($response);

        $this->assertSame(['20-11-2026_COMMAND_CENTER_LANUD', '20-11-2026_INTEGRASI_CCTV_HANGG'], $spreadsheet->getSheetNames());
        $this->assertSame('EXPENSE INTEGRASI CCTV HANGGAR', $spreadsheet->getSheet(1)->getCell('A1')->getValue());
        $this->assertEquals(12_500, $spreadsheet->getSheet(1)->getCell('D7')->getValue());

        $this->actingAs($this->user)->get(route('reimburse.pdf', $reimbursement))->assertOk();
    }

    public function test_sheet_name_is_sanitised_and_limited(): void
    {
        $date = Carbon::create(2026, 7, 1);

        $this->assertSame('01-07-2026_PROYEK_A-B_UJI', ExpenseWorkbook::sheetName($date, 'Proyek: A-B [Uji]*?'));
        $this->assertSame(31, mb_strlen(ExpenseWorkbook::sheetName($date, 'Integrasi Sistem Informasi Pemeliharaan Hanggar')));
        $this->assertSame('01-07-2026_INTEGRASI_SISTEM_I_2', ExpenseWorkbook::sheetName($date, 'Integrasi Sistem Informasi', ['01-07-2026_INTEGRASI_SISTEM_INF']));
    }

    public function test_excel_is_forbidden_for_guests_and_other_users(): void
    {
        $this->expense(45_000, '2026-11-03', 'Grab');
        $reimbursement = $this->manager->submit($this->user, $this->unsubmittedIds());

        $this->get(route('reimburse.excel', $reimbursement))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get(route('reimburse.excel', $reimbursement))->assertForbidden();
    }

    public function test_ai_records_project_income_from_chat(): void
    {
        $category = Category::query()->whereNull('user_id')->where('type', TransactionType::Pemasukan)->where('name', 'Lainnya')->first();

        $this->fakeClaudeToolUse('tambah_transaksi', ['items' => [[
            'type' => 'pemasukan', 'category_id' => $category->id, 'amount' => 5_000_000,
            'description' => 'Uang pegangan proyek Command Center', 'transaction_date' => now()->toDateString(),
            'project_id' => $this->project->id,
        ]]]);

        Livewire::actingAs($this->user)->test(Chat::class)
            ->set('message', 'dapat uang pegangan proyek Command Center 5jt')
            ->call('sendMessage');

        $income = Transaction::query()->where('user_id', $this->user->id)->sole();
        $this->assertSame(TransactionType::Pemasukan, $income->type);
        $this->assertSame($this->project->id, $income->project_id);
        $this->assertFalse($income->is_reimbursable);
        $this->assertSame(1, Transaction::query()->where('user_id', $this->user->id)->unsubmittedReportItems()->count());

        $prompt = app(PromptBuilder::class)->build($this->user);
        $this->assertStringContainsString('"Uang pegangan", "uang muka", "kasbon"', $prompt);
        $this->assertStringContainsString('ditransfer kantor 2jt buat proyek CCTV', $prompt);
    }

    private function submitAndSettle(SettlementType $type, int $credit, int $debit, ?Project $project = null): Reimbursement
    {
        $project ??= $this->project;

        if ($credit > 0) {
            $this->income($credit, '2026-11-02', 'Uang pegangan', project: $project);
        }

        $this->expense($debit, '2026-11-03', 'Pengeluaran proyek', project: $project);
        $reimbursement = $this->manager->submit($this->user, $this->unsubmittedIds($project));
        $this->manager->settle($reimbursement, $type);

        return $reimbursement->fresh();
    }

    private function income(int $amount, string $date, string $description, Project|bool $project = true): Transaction
    {
        return Transaction::factory()->for($this->user)->income()->create([
            'category_id' => Category::query()->whereNull('user_id')->where('type', TransactionType::Pemasukan)->value('id'),
            'project_id' => $project instanceof Project ? $project->id : ($project ? $this->project->id : null),
            'amount' => $amount,
            'transaction_date' => $date,
            'description' => $description,
        ]);
    }

    private function expense(int $amount, string $date, string $description, ?Project $project = null): Transaction
    {
        return Transaction::factory()->for($this->user)->reimbursable()->create([
            'category_id' => Category::query()->whereNull('user_id')->where('type', TransactionType::Pengeluaran)->value('id'),
            'project_id' => ($project ?? $this->project)->id,
            'amount' => $amount,
            'transaction_date' => $date,
            'description' => $description,
            'receipt_path' => null,
        ]);
    }

    /**
     * @return list<int>
     */
    private function unsubmittedIds(?Project $project = null): array
    {
        return Transaction::query()
            ->where('user_id', $this->user->id)
            ->unsubmittedReportItems()
            ->where('project_id', ($project ?? $this->project)->id)
            ->pluck('id')
            ->all();
    }

    private function downloadExcel(Reimbursement $reimbursement): Spreadsheet
    {
        return $this->spreadsheetFrom($this->actingAs($this->user)->get(route('reimburse.excel', $reimbursement)));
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
}
