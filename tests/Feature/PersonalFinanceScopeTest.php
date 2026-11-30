<?php

namespace Tests\Feature;

use App\Livewire\Budget as BudgetPage;
use App\Livewire\Dashboard;
use App\Livewire\TransactionHistory;
use App\Models\Budget;
use App\Models\Category;
use App\Models\ChatMessage;
use App\Models\Project;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ai\AiFunctionResult;
use App\Services\Ai\FunctionDefinitions;
use App\Services\Ai\Functions\CekBudgetFunction;
use App\Services\Ai\Functions\RingkasanFunction;
use App\Services\Ai\Functions\TampilkanGrafikFunction;
use App\Services\Ai\PromptBuilder;
use App\Services\Budget\BudgetAlertChecker;
use App\Services\Insight\SpendingInsights;
use App\Services\Reimburse\ReimbursementManager;
use App\SettlementType;
use App\TransactionType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/**
 * Transaksi proyek/reimburse (uang kantor) dipisahkan dari perhitungan keuangan pribadi.
 */
class PersonalFinanceScopeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $food;

    private Category $transport;

    private Category $otherIncome;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-11-20 10:00:00');
        $this->user = User::factory()->create();
        $this->food = Category::factory()->for($this->user)->create(['type' => TransactionType::Pengeluaran, 'name' => 'Makan & Minum']);
        $this->transport = Category::factory()->for($this->user)->create(['type' => TransactionType::Pengeluaran, 'name' => 'Transport']);
        $this->otherIncome = Category::factory()->for($this->user)->create(['type' => TransactionType::Pemasukan, 'name' => 'Lainnya']);
        $this->project = Project::factory()->for($this->user)->create(['name' => 'Command Center Lanud']);
    }

    public function test_scopes_split_personal_and_project_transactions(): void
    {
        $personal = $this->expense($this->food, 50_000, 'Makan siang');
        $withProject = $this->expense($this->transport, 1_400_000, 'Rental mobil', $this->project);
        $reimbursableOnly = Transaction::factory()->for($this->user)->for($this->transport)->reimbursable()->create(['transaction_date' => '2026-11-10']);
        $settlement = $this->settledShortfallIncome();

        $personalIds = Transaction::query()->personal()->pluck('id')->all();
        $projectIds = Transaction::query()->projectRelated()->pluck('id')->sort()->values()->all();

        $this->assertSame([$personal->id], $personalIds);
        $this->assertContains($withProject->id, $projectIds);
        $this->assertContains($reimbursableOnly->id, $projectIds);
        $this->assertContains($settlement->id, $projectIds);
        $this->assertSame(Transaction::query()->count(), count($personalIds) + count($projectIds));
        $this->assertFalse($personal->isProjectRelated());
        $this->assertTrue($settlement->fresh()->isProjectRelated());
    }

    public function test_project_expense_does_not_use_budget_or_trigger_warning(): void
    {
        $budget = Budget::factory()->for($this->user)->for($this->transport)->create(['amount' => 500_000, 'period' => '2026-11', 'alert_threshold' => 80]);
        $this->expense($this->transport, 100_000, 'Ojek ke kampus');
        $rental = $this->expense($this->transport, 1_400_000, 'Rental mobil', $this->project);

        $this->assertSame(100_000, $budget->spentAmount());
        $this->assertNull(app(BudgetAlertChecker::class)->check($rental));

        Livewire::actingAs($this->user)->test(BudgetPage::class)
            ->assertSee('Rp100.000')
            ->assertDontSee('Rp1.500.000');

        $personal = $this->expense($this->transport, 320_000, 'Ojek seminggu');
        $this->assertNotNull(app(BudgetAlertChecker::class)->check($personal));
    }

    public function test_dashboard_counts_only_personal_but_balance_includes_project_funds(): void
    {
        $this->income($this->otherIncome, 3_000_000, 'Uang saku');
        $this->expense($this->food, 200_000, 'Makan');
        $this->income($this->otherIncome, 5_000_000, 'Uang pegangan proyek', $this->project);
        $this->expense($this->transport, 1_400_000, 'Rental mobil', $this->project);

        $dashboard = Livewire::actingAs($this->user)->test(Dashboard::class);
        $summary = $dashboard->instance()->summary;

        $this->assertSame(3_000_000, $summary['pemasukan']);
        $this->assertSame(200_000, $summary['pengeluaran']);
        $this->assertSame(2, $summary['jumlah']);
        $this->assertSame(3_600_000, $summary['dana_proyek']);
        $this->assertSame(6_400_000, $summary['saldo']);
        $this->assertSame(['Makan & Minum'], $dashboard->instance()->expenseChart['labels']);

        $dashboard->assertSee('Termasuk dana proyek yang kamu pegang:')
            ->assertSee('Rp3.600.000')
            ->assertDontSee('Talangan proyek');
    }

    public function test_dashboard_shows_unreimbursed_project_advance(): void
    {
        $this->income($this->otherIncome, 1_000_000, 'Uang saku');
        $this->expense($this->transport, 450_000, 'Kabel LAN', $this->project);

        $dashboard = Livewire::actingAs($this->user)->test(Dashboard::class);

        $this->assertSame(-450_000, $dashboard->instance()->summary['dana_proyek']);
        $this->assertSame(550_000, $dashboard->instance()->summary['saldo']);
        $dashboard->assertSee('Talangan proyek yang belum diganti:')
            ->assertSee('Rp450.000')
            ->assertDontSee('Termasuk dana proyek');
    }

    public function test_dashboard_hides_project_funds_line_when_zero(): void
    {
        $this->income($this->otherIncome, 1_000_000, 'Uang saku');
        $this->settledShortfallIncome();

        Livewire::actingAs($this->user)->test(Dashboard::class)
            ->assertDontSee('Termasuk dana proyek')
            ->assertDontSee('Talangan proyek');
    }

    public function test_insights_ignore_project_transactions(): void
    {
        $this->expense($this->food, 60_000, 'Makan', date: '2026-11-18');
        $this->expense($this->transport, 40_000, 'Ojek', date: '2026-11-18');
        $this->expense($this->transport, 2_000_000, 'Rental mobil', $this->project, '2026-11-18');

        $messages = collect(app(SpendingInsights::class)->forUser($this->user, Carbon::today(), 10))->pluck('message')->implode(' ');

        $this->assertStringContainsString('Pengeluaran terbesar bulan ini: Makan & Minum (Rp60.000, 60% dari total)', $messages);
        $this->assertStringNotContainsString('2.000.000', $messages);
    }

    public function test_ringkasan_defaults_to_personal_and_matches_dashboard(): void
    {
        $this->income($this->otherIncome, 3_000_000, 'Uang saku');
        $this->expense($this->food, 200_000, 'Makan');
        $this->income($this->otherIncome, 5_000_000, 'Uang pegangan proyek', $this->project);
        $this->expense($this->transport, 1_400_000, 'Rental mobil', $this->project);

        $personal = $this->callFunction(RingkasanFunction::class, ['period' => '2026-11'])->attachment;
        $dashboard = Livewire::actingAs($this->user)->test(Dashboard::class)->instance()->summary;

        $this->assertSame($dashboard['pemasukan'], $personal['total_pemasukan']);
        $this->assertSame($dashboard['pengeluaran'], $personal['total_pengeluaran']);
        $this->assertSame('pribadi', $personal['scope']);

        $project = $this->callFunction(RingkasanFunction::class, ['period' => '2026-11', 'project_id' => $this->project->id]);
        $this->assertSame(5_000_000, $project->attachment['total_pemasukan']);
        $this->assertSame(1_400_000, $project->attachment['total_pengeluaran']);
        $this->assertStringContainsString('Ringkasan proyek Command Center Lanud November 2026', $project->message);

        $all = $this->callFunction(RingkasanFunction::class, ['period' => '2026-11', 'scope' => 'semua'])->attachment;
        $this->assertSame(8_000_000, $all['total_pemasukan']);
        $this->assertSame(1_600_000, $all['total_pengeluaran']);
        $this->assertSame($dashboard['saldo'], $all['saldo']);

        $projects = $this->callFunction(RingkasanFunction::class, ['period' => '2026-11', 'scope' => 'proyek'])->attachment;
        $this->assertSame(1_400_000, $projects['total_pengeluaran']);
    }

    public function test_ringkasan_rejects_project_of_other_user(): void
    {
        $other = Project::factory()->create();

        $validator = Validator::make(['period' => '2026-11', 'project_id' => $other->id], app(RingkasanFunction::class)->rules($this->user, []));

        $this->assertTrue($validator->fails());
    }

    public function test_grafik_defaults_to_personal_and_supports_project_scope(): void
    {
        $this->expense($this->food, 200_000, 'Makan');
        $this->expense($this->transport, 1_400_000, 'Rental mobil', $this->project);

        $personal = $this->callFunction(TampilkanGrafikFunction::class, ['period' => '2026-11', 'type' => 'pengeluaran'])->attachment;
        $this->assertSame(['Makan & Minum'], $personal['labels']);

        $project = $this->callFunction(TampilkanGrafikFunction::class, ['period' => '2026-11', 'type' => 'pengeluaran', 'scope' => 'proyek'])->attachment;
        $this->assertSame(['Transport'], $project['labels']);
        $this->assertSame([1_400_000], $project['datasets'][0]['data']);
    }

    public function test_cek_budget_defaults_to_personal_and_can_include_projects(): void
    {
        Budget::factory()->for($this->user)->for($this->transport)->create(['amount' => 500_000, 'period' => '2026-11', 'alert_threshold' => 80]);
        $this->expense($this->transport, 100_000, 'Ojek');
        $this->expense($this->transport, 1_400_000, 'Rental mobil', $this->project);

        $personal = $this->callFunction(CekBudgetFunction::class, ['period' => '2026-11']);
        $this->assertSame(100_000, $personal->attachment['budgets'][0]['spent']);
        $this->assertSame('ok', $personal->attachment['budgets'][0]['status']);

        $all = $this->callFunction(CekBudgetFunction::class, ['period' => '2026-11', 'scope' => 'semua']);
        $this->assertSame(1_500_000, $all->attachment['budgets'][0]['spent']);
        $this->assertSame('warning', $all->attachment['budgets'][0]['status']);
        $this->assertStringContainsString('termasuk proyek', $all->message);
    }

    public function test_function_schemas_and_prompt_describe_scope(): void
    {
        $definitions = collect(FunctionDefinitions::all())->keyBy('name');

        foreach (['ringkasan', 'tampilkan_grafik', 'cek_budget'] as $name) {
            $this->assertSame(['pribadi', 'proyek', 'semua'], $definitions[$name]['input_schema']['properties']['scope']['enum'], $name);
        }

        $this->assertArrayHasKey('project_id', $definitions['ringkasan']['input_schema']['properties']);
        $this->assertStringContainsString('secara default hanya menghitung transaksi pribadi', app(PromptBuilder::class)->build($this->user));
    }

    public function test_history_scope_filter_and_exports(): void
    {
        $this->expense($this->food, 50_000, 'Makan siang pribadi');
        $this->expense($this->transport, 1_400_000, 'Rental mobil dinas', $this->project);

        Livewire::actingAs($this->user)->test(TransactionHistory::class)
            ->assertSee('Makan siang pribadi')
            ->assertSee('Rental mobil dinas')
            ->set('scope', 'pribadi')
            ->assertSee('Makan siang pribadi')
            ->assertDontSee('Rental mobil dinas')
            ->assertSee(route('riwayat.ekspor', ['scope' => 'pribadi']), false)
            ->set('scope', 'proyek')
            ->assertDontSee('Makan siang pribadi')
            ->assertSee('Rental mobil dinas')
            ->set('scope', 'ngawur')
            ->assertSet('scope', '');

        $csv = $this->actingAs($this->user)->get(route('riwayat.ekspor', ['scope' => 'proyek']))->streamedContent();
        $this->assertStringContainsString('Sumber;Lingkup', $csv);
        $this->assertStringContainsString('Rental mobil dinas', $csv);
        $this->assertStringContainsString(';Proyek', $csv);
        $this->assertStringNotContainsString('Makan siang pribadi', $csv);

        $allCsv = $this->actingAs($this->user)->get(route('riwayat.ekspor'))->streamedContent();
        $this->assertStringContainsString(';Pribadi', $allCsv);
        $this->assertStringContainsString(';Proyek', $allCsv);

        $response = $this->actingAs($this->user)->get(route('riwayat.ekspor-excel', ['scope' => 'pribadi']));
        $response->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'kasku').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $expenses = IOFactory::load($path)->getSheetByName('Pengeluaran');
        $this->assertSame('Lingkup', $expenses->getCell('F1')->getValue());
        $this->assertSame('Makan siang pribadi', $expenses->getCell('C2')->getValue());
        $this->assertSame('Pribadi', $expenses->getCell('F2')->getValue());
        $this->assertNotSame('Rental mobil dinas', $expenses->getCell('C3')->getValue());
        @unlink($path);

        $this->actingAs($this->user)->get(route('riwayat.ekspor-pdf', ['scope' => 'proyek']))->assertOk();
        $this->actingAs($this->user)->get(route('riwayat.ekspor', ['scope' => 'salah']))->assertSessionHasErrors('scope');
    }

    private function expense(Category $category, int $amount, string $description, ?Project $project = null, string $date = '2026-11-10'): Transaction
    {
        return Transaction::factory()->for($this->user)->for($category)->expense()->create([
            'amount' => $amount,
            'description' => $description,
            'transaction_date' => $date,
            'project_id' => $project?->id,
            'is_reimbursable' => false,
        ]);
    }

    private function income(Category $category, int $amount, string $description, ?Project $project = null): Transaction
    {
        return Transaction::factory()->for($this->user)->for($category)->income()->create([
            'amount' => $amount,
            'description' => $description,
            'transaction_date' => '2026-11-05',
            'project_id' => $project?->id,
        ]);
    }

    /**
     * Pengeluaran proyek tanpa uang pegangan yang kekurangannya sudah diganti kantor: total dana proyek jadi nol.
     */
    private function settledShortfallIncome(): Transaction
    {
        $expense = $this->expense($this->transport, 300_000, 'Bensin dinas', $this->project);
        $manager = app(ReimbursementManager::class);
        $reimbursement = $manager->submit($this->user, [$expense->id]);

        return $manager->settle($reimbursement, SettlementType::Reimbursed)->sole();
    }

    /**
     * @param  class-string  $functionClass
     * @param  array<string, mixed>  $args
     */
    private function callFunction(string $functionClass, array $args): AiFunctionResult
    {
        $function = app($functionClass);
        $validated = Validator::make($args, $function->rules($this->user, $args))->validate();
        $message = ChatMessage::query()->create(['user_id' => $this->user->id, 'role' => 'user', 'content' => 'tes']);

        return $function->execute($this->user, $validated, $message);
    }
}
