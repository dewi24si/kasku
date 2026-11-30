<?php

namespace Tests\Feature;

use App\ChatRole;
use App\Livewire\Chat;
use App\Models\AiFunctionLog;
use App\Models\Budget;
use App\Models\Category;
use App\Models\ChatMessage;
use App\Models\Project;
use App\Models\RecurringTransaction;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\ReimburseStatus;
use App\Services\Insight\SpendingInsights;
use App\Services\Reimburse\ReimbursementReport;
use App\SettlementType;
use App\TransactionSource;
use App\TransactionType;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Transaction::RECEIPT_DISK);
    }

    public function test_creates_demo_account_with_transactions_budgets_and_chat(): void
    {
        $this->travelTo('2026-11-20 10:00:00');

        $this->seed(DemoSeeder::class);

        $demo = User::query()->where('email', DemoSeeder::DEMO_EMAIL)->firstOrFail();
        $transactions = Transaction::query()->where('user_id', $demo->id)->get();

        $this->assertGreaterThan(150, $transactions->count());
        $this->assertSame('2026-09-01', $transactions->min(fn (Transaction $transaction) => $transaction->transaction_date->toDateString()));
        $this->assertTrue($transactions->contains('type', TransactionType::Pemasukan));
        $this->assertTrue($transactions->contains('type', TransactionType::Pengeluaran));
        $this->assertTrue($transactions->contains('source', TransactionSource::Chat));
        $this->assertTrue($transactions->contains('source', TransactionSource::Manual));

        $this->assertSame(4, Budget::query()->where('user_id', $demo->id)->where('period', '2026-11')->count());
        $this->assertSame(12, ChatMessage::query()->where('user_id', $demo->id)->count());
    }

    #[DataProvider('demoDates')]
    public function test_at_least_one_budget_is_past_its_alert_threshold_and_others_are_safe(string $now): void
    {
        $this->travelTo($now);

        $this->seed(DemoSeeder::class);

        $demo = User::query()->where('email', DemoSeeder::DEMO_EMAIL)->firstOrFail();
        $usage = Budget::query()->where('user_id', $demo->id)->with('category')->get()
            ->mapWithKeys(fn (Budget $budget): array => [$budget->category->name => $budget->usagePercentage($budget->spentAmount())]);

        $this->assertGreaterThanOrEqual(80, $usage['Belanja']);
        $this->assertLessThan(80, $usage['Makan & Minum']);
        $this->assertLessThan(80, $usage['Transport']);
        $this->assertLessThan(80, $usage['Hiburan']);
    }

    public function test_running_twice_does_not_duplicate_data(): void
    {
        $this->travelTo('2026-11-20 10:00:00');

        $this->seed(DemoSeeder::class);
        $demo = User::query()->where('email', DemoSeeder::DEMO_EMAIL)->firstOrFail();
        $counts = $this->countsFor($demo);
        $reimburseState = $this->reimburseStateFor($demo);

        $this->seed(DemoSeeder::class);

        $this->assertSame(1, User::query()->where('email', DemoSeeder::DEMO_EMAIL)->count());
        $this->assertSame($counts, $this->countsFor($demo));
        $this->assertSame($reimburseState, $this->reimburseStateFor($demo));
        $this->assertSame(12, Category::query()->whereNull('user_id')->count());
    }

    public function test_creates_fictional_reimburse_projects_expenses_and_submissions(): void
    {
        $this->travelTo('2026-11-20 10:00:00');

        $this->seed(DemoSeeder::class);

        $demo = User::query()->where('email', DemoSeeder::DEMO_EMAIL)->firstOrFail();
        $this->assertSame('PT Contoh Teknologi', $demo->company_name);
        $this->assertSame('Staf IT (Magang)', $demo->position);

        $projects = Project::query()->usableBy($demo)->orderBy('code')->get()->keyBy('code');
        $this->assertSame(['DEMO-AU-01', 'DEMO-AU-02', 'DEMO-AU-03', 'DEMO-AU-04'], $projects->keys()->all());
        $this->assertSame(['Command Center Lanud', 'Integrasi CCTV Hanggar', 'Pemeliharaan Ruang Server', 'Upgrade Radio Komunikasi'], $projects->pluck('name')->values()->all());
        $this->assertSame(['TNI AU (contoh)'], $projects->pluck('client')->unique()->values()->all());
        $this->assertSame([true, true, false, true], $projects->pluck('is_active')->values()->all());
        [$commandCenter, $cctv, $serverRoom, $radio] = $projects->values()->all();

        $reimbursements = Reimbursement::query()->where('user_id', $demo->id)->orderBy('id')->get();
        $this->assertCount(5, $reimbursements);
        $this->assertSame(1, $reimbursements->filter->isCancelled()->count());
        $this->assertTrue($reimbursements->firstWhere(fn (Reimbursement $reimbursement) => $reimbursement->isCancelled())->project_id === $commandCenter->id);
        $this->assertSame($reimbursements->count(), $reimbursements->pluck('code')->unique()->count());

        $settledBy = fn (SettlementType $type): Reimbursement => $reimbursements->sole(fn (Reimbursement $reimbursement) => $reimbursement->settlement_type === $type);

        $carried = $settledBy(SettlementType::CarriedForward);
        $this->assertSame($commandCenter->id, $carried->project_id);
        $this->assertSame(3_000_000, (int) $carried->creditItems()->sum('amount'));
        $this->assertCount(10, $carried->transactions);
        $this->assertSame(585_500, $carried->balance());
        $this->assertSame($carried->id, Reimbursement::pendingCarryFor($demo, $commandCenter->id)?->id);

        $shortfall = $settledBy(SettlementType::Reimbursed);
        $this->assertSame($cctv->id, $shortfall->project_id);
        $this->assertSame(-785_000, $shortfall->balance());
        $replacement = $shortfall->settlementTransactions()->sole();
        $this->assertSame(TransactionType::Pemasukan, $replacement->type);
        $this->assertSame(785_000, $replacement->amount);

        $returned = $settledBy(SettlementType::Returned);
        $this->assertSame($serverRoom->id, $returned->project_id);
        $returnTransaction = $returned->settlementTransactions()->sole();
        $this->assertSame(TransactionType::Pengeluaran, $returnTransaction->type);
        $this->assertSame(789_000, $returnTransaction->amount);
        $this->assertFalse($returnTransaction->is_reimbursable);

        $submitted = $reimbursements->sole(fn (Reimbursement $reimbursement) => $reimbursement->status() === ReimburseStatus::Diajukan);
        $this->assertSame($radio->id, $submitted->project_id);
        $this->assertSame(214_000, $submitted->balance());
        $this->assertSame([SettlementType::Returned, SettlementType::CarriedForward], SettlementType::optionsFor($submitted->balance()));

        $unsubmitted = Transaction::query()->where('user_id', $demo->id)->unsubmittedReportItems()->get()->groupBy('project_id');
        $this->assertSame([$commandCenter->id, $cctv->id], $unsubmitted->keys()->sort()->values()->all());

        $commandCenterRows = $unsubmitted[$commandCenter->id];
        $this->assertSame(5_000_000, $commandCenterRows->where('type', TransactionType::Pemasukan)->sole()->amount);
        $commandCenterExpenses = $commandCenterRows->where('type', TransactionType::Pengeluaran);
        $this->assertGreaterThanOrEqual(15, $commandCenterExpenses->count());
        $this->assertLessThanOrEqual(18, $commandCenterExpenses->count());
        $this->assertTrue($commandCenterExpenses->every(fn (Transaction $transaction) => $transaction->amount >= 10_000 && $transaction->amount <= 1_500_000));
        $this->assertGreaterThan(0, 585_500 + 5_000_000 - $commandCenterExpenses->sum('amount'));
        $this->assertTrue($commandCenterExpenses->contains('description', 'Makan malam 4 orang'));
        $this->assertFalse($commandCenterExpenses->firstWhere('description', 'Makan malam 4 orang')->hasReceiptPhoto());

        $cctvRows = $unsubmitted[$cctv->id];
        $this->assertSame(0, $cctvRows->where('type', TransactionType::Pemasukan)->count());
        $this->assertGreaterThanOrEqual(6, $cctvRows->count());
        $this->assertLessThanOrEqual(8, $cctvRows->count());

        $expenses = Transaction::query()->where('user_id', $demo->id)->where('is_reimbursable', true)->get();
        $withItems = $expenses->filter(fn (Transaction $transaction) => $transaction->items()->exists());
        $this->assertGreaterThanOrEqual(10, $withItems->count());
        $this->assertTrue($withItems->every(fn (Transaction $transaction) => $transaction->hasReceiptPhoto()));
        $this->assertTrue($withItems->every(fn (Transaction $transaction) => Storage::disk(Transaction::RECEIPT_DISK)->exists($transaction->receipt_path)));
        $this->assertGreaterThanOrEqual(5, $expenses->reject(fn (Transaction $transaction) => $transaction->hasReceiptPhoto())->count());

        $report = ReimbursementReport::for($carried);
        $rows = $report->sections->sole()['rows'];
        $this->assertTrue(collect($rows)->contains(fn (array $row) => str_ends_with($row['description'], ReimbursementReport::NO_RECEIPT_SUFFIX)));
        $this->assertTrue(collect($rows)->contains(fn (array $row) => $row['debit'] !== null && ! str_ends_with($row['description'], ReimbursementReport::NO_RECEIPT_SUFFIX)));
    }

    public function test_seeds_personal_expenses_during_the_business_trip(): void
    {
        $this->travelTo('2026-11-20 10:00:00');

        $this->seed(DemoSeeder::class);

        $demo = User::query()->where('email', DemoSeeder::DEMO_EMAIL)->firstOrFail();
        $tripDates = collect(range(1, 5))->map(fn (int $days) => Carbon::today()->subDays($days)->toDateString())->all();
        $tripDescriptions = ['Roti dan kopi sebelum boarding', 'Camilan dan minuman di hotel', 'Oleh-oleh keripik dan dodol', 'Kaos oleh-oleh', 'Obat masuk angin', 'Bakso urat dekat hotel', 'Pulsa dan paket data', 'Baterai AA'];

        $personal = Transaction::query()->where('user_id', $demo->id)->whereIn('description', $tripDescriptions)->get();
        $this->assertCount(8, $personal);
        $this->assertTrue($personal->every(fn (Transaction $transaction) => $transaction->project_id === null && ! $transaction->is_reimbursable));
        $this->assertTrue($personal->every(fn (Transaction $transaction) => in_array($transaction->transaction_date->toDateString(), $tripDates, true)));
    }

    public function test_chat_history_shows_project_mode_personal_and_quick_tag_without_using_quota(): void
    {
        $this->travelTo('2026-11-20 10:00:00');

        $this->seed(DemoSeeder::class);

        $demo = User::query()->where('email', DemoSeeder::DEMO_EMAIL)->firstOrFail();
        $commandCenter = Project::query()->usableBy($demo)->where('code', 'DEMO-AU-01')->sole();

        $this->assertSame(0, $demo->chatMessages()->where('role', ChatRole::User)->where('created_at', '>=', Carbon::today())->count());
        $this->assertSame(12, $demo->chatMessages()->count());

        $projectModeMessages = $demo->chatMessages()->where('role', ChatRole::User)->get()
            ->filter(fn (ChatMessage $message) => ($message->attachment['type'] ?? null) === 'project_mode');
        $this->assertCount(2, $projectModeMessages);
        $this->assertTrue($projectModeMessages->every(fn (ChatMessage $message) => $message->attachment['project_id'] === $commandCenter->id));
        $this->assertTrue($projectModeMessages->contains('content', 'tol ke bandara 60.500'));

        $toll = Transaction::query()->where('user_id', $demo->id)->where('description', 'Tol rumah ke bandara')->sole();
        $this->assertSame($commandCenter->id, $toll->project_id);
        $this->assertTrue($toll->is_reimbursable);
        $this->assertNotNull($toll->chat_message_id);

        foreach (['Bakso urat dekat hotel', 'Pulsa dan paket data'] as $description) {
            $this->assertNull(Transaction::query()->where('user_id', $demo->id)->where('description', $description)->sole()->project_id);
        }

        $battery = Transaction::query()->where('user_id', $demo->id)->where('description', 'Baterai AA')->sole();
        $this->assertNull($battery->project_id);

        Livewire::actingAs($demo)->test(Chat::class)
            ->assertSee('Proyek: Command Center Lanud')
            ->assertSee('Masukkan ke proyek:')
            ->assertSet('activeProjectId', null);
    }

    #[DataProvider('demoDates')]
    public function test_never_creates_future_dates(string $now): void
    {
        $this->travelTo($now);

        $this->seed(DemoSeeder::class);

        $demo = User::query()->where('email', DemoSeeder::DEMO_EMAIL)->firstOrFail();
        $today = Carbon::today()->toDateString();

        $this->assertSame(0, Transaction::query()->where('user_id', $demo->id)->where('transaction_date', '>', $today)->count());

        foreach (Reimbursement::query()->where('user_id', $demo->id)->get() as $reimbursement) {
            foreach (['submitted_at', 'settled_at', 'cancelled_at'] as $column) {
                $this->assertTrue($reimbursement->{$column} === null || $reimbursement->{$column}->lte(now()), "{$reimbursement->code} {$column}");
            }
        }

        $this->assertSame(0, $demo->chatMessages()->where('created_at', '>', now())->count());
        $this->assertSame(0, $demo->chatMessages()->where('role', ChatRole::User)->where('created_at', '>=', Carbon::today())->count());
    }

    #[DataProvider('demoDates')]
    public function test_dashboard_balance_stays_positive(string $now): void
    {
        $this->travelTo($now);

        $this->seed(DemoSeeder::class);

        $demo = User::query()->where('email', DemoSeeder::DEMO_EMAIL)->firstOrFail();
        $income = Transaction::query()->where('user_id', $demo->id)->where('type', TransactionType::Pemasukan)->sum('amount');
        $expense = Transaction::query()->where('user_id', $demo->id)->where('type', TransactionType::Pengeluaran)->sum('amount');

        $this->assertGreaterThan(0, $income - $expense);
    }

    public function test_demo_data_does_not_use_real_organisations_or_people(): void
    {
        $this->travelTo('2026-11-20 10:00:00');

        $this->seed(DemoSeeder::class);

        $demo = User::query()->where('email', DemoSeeder::DEMO_EMAIL)->firstOrFail();
        $text = Project::query()->usableBy($demo)->get()->toJson()
            .Transaction::query()->where('user_id', $demo->id)->pluck('description')->toJson()
            .ChatMessage::query()->where('user_id', $demo->id)->get()->toJson()
            .TransactionItem::query()->whereIn('transaction_id', Transaction::query()->where('user_id', $demo->id)->select('id'))->pluck('name')->toJson();

        foreach (['BPBD', 'Diskominfo', 'Dinas PU', 'Pekanbaru', 'Riau', 'PRJ-2026', 'Rina Wulandari', 'Cipta Solusi', 'Danlanud', 'Kolonel', 'Mayor', 'Kapten', 'Letnan', 'Roesmin', 'Halim'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $text);
        }
    }

    public function test_creates_two_recurring_rules_starting_next_month(): void
    {
        $this->travelTo('2026-11-20 10:00:00');

        $this->seed(DemoSeeder::class);
        $this->seed(DemoSeeder::class);

        $demo = User::query()->where('email', DemoSeeder::DEMO_EMAIL)->firstOrFail();
        $rules = RecurringTransaction::query()->where('user_id', $demo->id)->with('category')->orderBy('description')->get();

        $this->assertSame(['Bayar kos', 'Uang bulanan'], $rules->pluck('description')->all());

        [$rent, $allowance] = $rules->all();
        $this->assertSame(TransactionType::Pengeluaran, $rent->type);
        $this->assertSame(800_000, $rent->amount);
        $this->assertSame('Tagihan', $rent->category->name);
        $this->assertSame(TransactionType::Pemasukan, $allowance->type);
        $this->assertSame(1_500_000, $allowance->amount);
        $this->assertSame('Uang Saku', $allowance->category->name);

        foreach ($rules as $rule) {
            $this->assertSame(1, $rule->day_of_month);
            $this->assertTrue($rule->is_active);
            $this->assertSame('2026-12-01', $rule->next_run_date->toDateString());
        }

        $this->artisan('kasku:proses-transaksi-rutin')->expectsOutputToContain('0 transaksi rutin dicatat');
    }

    public function test_does_not_touch_other_users_data(): void
    {
        $this->travelTo('2026-11-20 10:00:00');
        $other = User::factory()->create(['password' => 'rahasia-lain']);
        $category = Category::factory()->create(['user_id' => $other->id, 'type' => TransactionType::Pengeluaran]);
        Transaction::factory()->count(3)->create(['user_id' => $other->id, 'category_id' => $category->id, 'transaction_date' => '2026-11-10']);
        Budget::query()->create(['user_id' => $other->id, 'category_id' => $category->id, 'amount' => 100_000, 'period' => '2026-11', 'alert_threshold' => 80]);
        ChatMessage::query()->create(['user_id' => $other->id, 'role' => 'user', 'content' => 'halo']);
        $before = $this->countsFor($other);
        $passwordHash = $other->password;

        $this->seed(DemoSeeder::class);
        $this->seed(DemoSeeder::class);

        $this->assertSame($before, $this->countsFor($other));
        $this->assertSame(1, Category::query()->where('user_id', $other->id)->count());
        $this->assertSame($passwordHash, $other->refresh()->password);
    }

    public function test_creates_demo_admin_partner_and_team_projects_idempotently(): void
    {
        $this->travelTo('2026-11-20 10:00:00');
        config(['app.demo_admin_password' => 'admin-seminar-2026']);

        $this->seed(DemoSeeder::class);
        $this->seed(DemoSeeder::class);

        $admin = User::query()->where('email', DemoSeeder::ADMIN_EMAIL)->sole();
        $demo = User::query()->where('email', DemoSeeder::DEMO_EMAIL)->sole();
        $partner = User::query()->where('email', DemoSeeder::PARTNER_EMAIL)->sole();

        $this->assertTrue($admin->isSuperAdmin());
        $this->assertTrue(Hash::check('admin-seminar-2026', $admin->password));
        $this->assertFalse($demo->isSuperAdmin());
        $this->assertSame('Rekan Demo', $partner->name);
        $this->assertFalse($partner->isSuperAdmin());

        $teamProjects = Project::query()->team()->orderBy('code')->get();
        $this->assertSame(['Command Center Lanud', 'Integrasi CCTV Hanggar'], $teamProjects->pluck('name')->all());

        foreach ($teamProjects as $teamProject) {
            $this->assertSame($admin->id, $teamProject->created_by);
            $this->assertEqualsCanonicalizing([$demo->id, $partner->id], $teamProject->members()->pluck('users.id')->all());
        }

        [$commandCenter, $cctv] = $teamProjects->all();
        $this->assertGreaterThan(0, Transaction::query()->where('user_id', $partner->id)->where('project_id', $commandCenter->id)->count());
        $this->assertGreaterThan(0, Transaction::query()->where('user_id', $partner->id)->where('project_id', $cctv->id)->count());
        $this->assertSame(1, Reimbursement::query()->where('user_id', $partner->id)->count());
        $this->assertSame($commandCenter->id, Reimbursement::query()->where('user_id', $partner->id)->sole()->project_id);

        $this->assertGreaterThan(0, Transaction::query()->where('user_id', $partner->id)->personal()->count());
        $this->assertSame(1, Budget::query()->where('user_id', $partner->id)->count());
        $this->assertSame(1, $partner->chatMessages()->count());
        $this->assertTrue(Project::query()->personalOf($partner)->exists());

        $this->actingAs($admin)->get(route('admin.proyek.detail', [$commandCenter, 'anggota' => $partner->id]))
            ->assertOk()
            ->assertSee('Uang pegangan teknisi Command Center Lanud');

        $this->actingAs($admin)->get(route('admin.proyek.detail', [$commandCenter, 'anggota' => $demo->id, 'dari' => '2026-11-13']))
            ->assertOk()
            ->assertSee('Uang pegangan perjalanan dinas Command Center Lanud')
            ->assertDontSee('Martabak manis pribadi')
            ->assertDontSee('SSD pengganti laptop tetangga')
            ->assertDontSee('Bakso urat dekat hotel');
    }

    public function test_generates_random_admin_password_when_setting_is_empty(): void
    {
        config(['app.demo_admin_password' => null]);

        $this->artisan('db:seed', ['--class' => DemoSeeder::class])
            ->expectsOutputToContain('DEMO_ADMIN_PASSWORD kosong, password acak dibuat untuk '.DemoSeeder::ADMIN_EMAIL)
            ->assertSuccessful();

        $this->assertTrue(User::query()->where('email', DemoSeeder::ADMIN_EMAIL)->sole()->isSuperAdmin());
    }

    public function test_uses_password_from_demo_password_setting(): void
    {
        config(['app.demo_password' => 'demo-seminar-2026']);

        $this->seed(DemoSeeder::class);

        $demo = User::query()->where('email', DemoSeeder::DEMO_EMAIL)->firstOrFail();
        $this->assertTrue(Hash::check('demo-seminar-2026', $demo->password));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function demoDates(): array
    {
        return [
            'awal bulan' => ['2026-11-02 09:00:00'],
            'tengah bulan' => ['2026-11-20 09:00:00'],
            'akhir bulan' => ['2026-11-30 09:00:00'],
        ];
    }

    #[DataProvider('demoDates')]
    public function test_dashboard_insights_show_budget_warning_and_weekly_increase(string $now): void
    {
        $this->travelTo($now);

        $this->seed(DemoSeeder::class);

        $demo = User::query()->where('email', DemoSeeder::DEMO_EMAIL)->firstOrFail();
        $messages = collect(app(SpendingInsights::class)->forUser($demo, Carbon::today(), 10))->pluck('message');

        $this->assertTrue($messages->contains(fn (string $message): bool => str_starts_with($message, 'Budget Belanja bulan ini')));
        $this->assertTrue($messages->contains(fn (string $message): bool => str_contains($message, '7 hari terakhir naik')));
        $this->assertFalse($messages->contains(fn (string $message): bool => str_contains($message, 'melebihi pemasukanmu')));
    }

    /**
     * Kode, status, dan saldo setiap pengajuan plus isi transaksi proyek, untuk membuktikan seeder idempoten.
     *
     * @return array{reimbursements: list<string>, project_transactions: list<string>}
     */
    private function reimburseStateFor(User $user): array
    {
        return [
            'reimbursements' => Reimbursement::query()->where('user_id', $user->id)->orderBy('code')->get()
                ->map(fn (Reimbursement $reimbursement): string => implode('|', [$reimbursement->code, $reimbursement->project->code, $reimbursement->status()->value, $reimbursement->settlement_type?->value, $reimbursement->balance()]))
                ->all(),
            'project_transactions' => Transaction::query()->where('user_id', $user->id)->whereNotNull('project_id')->get()
                ->map(fn (Transaction $transaction): string => implode('|', [$transaction->transaction_date->toDateString(), $transaction->description, $transaction->amount, $transaction->reimburseStatus()?->value, $transaction->hasReceiptPhoto() ? 'struk' : 'no struk']))
                ->sort()
                ->values()
                ->all(),
        ];
    }

    /**
     * @return array{transactions: int, budgets: int, chat_messages: int, ai_function_logs: int}
     */
    private function countsFor(User $user): array
    {
        return [
            'transactions' => Transaction::withTrashed()->where('user_id', $user->id)->count(),
            'budgets' => Budget::query()->where('user_id', $user->id)->count(),
            'chat_messages' => ChatMessage::query()->where('user_id', $user->id)->count(),
            'ai_function_logs' => AiFunctionLog::query()->where('user_id', $user->id)->count(),
            'recurring_transactions' => RecurringTransaction::query()->where('user_id', $user->id)->count(),
            'projects' => Project::query()->where('user_id', $user->id)->count(),
            'reimbursements' => Reimbursement::query()->where('user_id', $user->id)->count(),
            'receipt_files' => count(Storage::disk(Transaction::RECEIPT_DISK)->files("receipts/{$user->id}")),
        ];
    }
}
