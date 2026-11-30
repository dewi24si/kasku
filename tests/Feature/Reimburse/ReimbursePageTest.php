<?php

namespace Tests\Feature\Reimburse;

use App\Livewire\Dashboard;
use App\Livewire\Profile;
use App\Livewire\Reimburse;
use App\Livewire\TransactionForm;
use App\Models\Category;
use App\Models\Project;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\User;
use App\ReimburseStatus;
use App\Services\Reimburse\ReimbursementManager;
use App\TransactionType;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ReimbursePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CategorySeeder::class);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('reimburse'))->assertRedirect(route('login'));
    }

    public function test_page_shows_only_own_projects_and_transactions(): void
    {
        $user = User::factory()->create();
        Project::factory()->for($user)->create(['name' => 'Proyek Saya Sendiri']);
        Transaction::factory()->for($user)->reimbursable()->create(['description' => 'Parkir kantor klien']);
        $otherUser = User::factory()->create();
        Project::factory()->for($otherUser)->create(['name' => 'Proyek Rahasia']);
        Transaction::factory()->for($otherUser)->reimbursable()->create(['description' => 'Taksi orang lain']);

        $this->actingAs($user)->get(route('reimburse'))
            ->assertOk()
            ->assertSee('Proyek Saya Sendiri')
            ->assertSee('Parkir kantor klien')
            ->assertDontSee('Proyek Rahasia')
            ->assertDontSee('Taksi orang lain');
    }

    /**
     * .card-body daisyUI memberi flex-grow ke setiap <p>, jadi label dan nominal di baris buku kas wajib grow-0
     * supaya subtotal proyek dan nominal transaksi rata kanan di garis yang sama.
     */
    public function test_unsubmitted_ledger_rows_keep_amounts_flush_right_without_shadow(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create(['name' => 'Command Center Lanud']);
        Transaction::factory()->for($user)->reimbursable()->create(['project_id' => $project->id, 'amount' => 72000]);

        $response = $this->actingAs($user)->get(route('reimburse'))->assertOk();

        $response->assertSee('<p class="label-struk min-w-0 grow-0 truncate">', false);
        $response->assertSee('<p class="rupiah shrink-0 grow-0 text-right text-xs font-semibold">', false);
        $response->assertSee('<p class="min-w-0 grow-0 truncate text-sm font-medium">', false);
        $response->assertSee('<p class="rupiah shrink-0 grow-0 text-right text-sm text-error">', false);
        $response->assertSee('data-selected-summary class="sticky bottom-16 z-10 flex items-center justify-between gap-3 border-t border-base-300 bg-base-100 py-3 lg:bottom-4 lg:rounded-box lg:border lg:px-4"', false);

        $main = str($response->getContent())->after('<main')->before('</main>');
        $this->assertStringNotContainsString('shadow', (string) $main);
    }

    public function test_sidebar_links_to_reimburse_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('riwayat'))
            ->assertOk()
            ->assertSee(route('reimburse'));
    }

    public function test_can_create_update_archive_and_delete_project(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(Reimburse::class)
            ->call('openProjectForm')
            ->set('projectName', 'BPBD')
            ->set('projectClient', 'BPBD Riau')
            ->set('projectCode', 'PRJ-07')
            ->call('saveProject')
            ->assertHasNoErrors();

        $project = Project::query()->where('user_id', $user->id)->sole();
        $this->assertSame('BPBD Riau', $project->client);

        Livewire::actingAs($user)->test(Reimburse::class)
            ->call('openProjectForm', $project->id)
            ->assertSet('projectName', 'BPBD')
            ->set('projectName', 'BPBD Riau 2026')
            ->call('saveProject')
            ->assertHasNoErrors()
            ->call('toggleArchiveProject', $project->id);

        $project->refresh();
        $this->assertSame('BPBD Riau 2026', $project->name);
        $this->assertFalse($project->is_active);

        Livewire::actingAs($user)->test(Reimburse::class)->call('deleteProject', $project->id);
        $this->assertModelMissing($project);
    }

    public function test_project_name_is_unique_per_user(): void
    {
        $user = User::factory()->create();
        Project::factory()->for($user)->create(['name' => 'BPBD']);
        Project::factory()->create(['name' => 'Dinas PU']);

        Livewire::actingAs($user)->test(Reimburse::class)
            ->call('openProjectForm')
            ->set('projectName', 'BPBD')
            ->call('saveProject')
            ->assertHasErrors(['projectName' => 'unique']);

        Livewire::actingAs($user)->test(Reimburse::class)
            ->call('openProjectForm')
            ->set('projectName', 'Dinas PU')
            ->call('saveProject')
            ->assertHasNoErrors();
    }

    public function test_used_project_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        Transaction::factory()->for($user)->reimbursable()->create(['project_id' => $project->id]);

        Livewire::actingAs($user)->test(Reimburse::class)
            ->call('deleteProject', $project->id)
            ->assertDispatched('toast', type: 'error');

        $this->assertModelExists($project);
    }

    public function test_cannot_manage_other_users_project(): void
    {
        $user = User::factory()->create();
        $otherProject = Project::factory()->create(['name' => 'Milik Orang']);

        Livewire::actingAs($user)->test(Reimburse::class)
            ->call('deleteProject', $otherProject->id)
            ->assertNotFound();

        Livewire::actingAs($user)->test(Reimburse::class)
            ->call('openProjectForm', $otherProject->id)
            ->assertNotFound();

        $this->assertModelExists($otherProject);
    }

    public function test_archived_project_stays_on_old_transactions_but_not_in_new_form(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->archived()->create(['name' => 'Proyek Lama']);
        $transaction = Transaction::factory()->for($user)->reimbursable()->create(['project_id' => $project->id]);

        Livewire::actingAs($user)->test(TransactionForm::class)
            ->call('open')
            ->assertDontSee('Proyek Lama')
            ->call('open', $transaction->id)
            ->assertSee('Proyek Lama (arsip)');
    }

    public function test_filter_by_project_and_without_project(): void
    {
        $user = User::factory()->create();
        $bpbd = Project::factory()->for($user)->create(['name' => 'BPBD']);
        $dinas = Project::factory()->for($user)->create(['name' => 'Dinas PU']);
        Transaction::factory()->for($user)->reimbursable()->create(['project_id' => $bpbd->id, 'description' => 'Grab BPBD', 'amount' => 45000]);
        Transaction::factory()->for($user)->reimbursable()->create(['project_id' => $dinas->id, 'description' => 'Fotokopi Dinas', 'amount' => 10000]);
        Transaction::factory()->for($user)->reimbursable()->create(['description' => 'Parkir umum', 'amount' => 5000]);

        Livewire::actingAs($user)->test(Reimburse::class)
            ->assertSee('Grab BPBD')->assertSee('Fotokopi Dinas')->assertSee('Parkir umum')
            ->set('projectFilter', (string) $bpbd->id)
            ->assertSee('Grab BPBD')->assertDontSee('Fotokopi Dinas')->assertDontSee('Parkir umum')
            ->set('projectFilter', Reimburse::FILTER_WITHOUT_PROJECT)
            ->assertDontSee('Grab BPBD')->assertSee('Parkir umum');
    }

    public function test_groups_show_subtotal_per_project_and_selected_total(): void
    {
        $user = User::factory()->create();
        $bpbd = Project::factory()->for($user)->create(['name' => 'BPBD']);
        $first = Transaction::factory()->for($user)->reimbursable()->create(['project_id' => $bpbd->id, 'amount' => 45000]);
        Transaction::factory()->for($user)->reimbursable()->create(['project_id' => $bpbd->id, 'amount' => 30000]);
        $third = Transaction::factory()->for($user)->reimbursable()->create(['amount' => 5000]);

        $component = Livewire::actingAs($user)->test(Reimburse::class)
            ->assertSee('Rp75.000')
            ->set('selectedTransactionIds', [(string) $first->id, (string) $third->id]);

        $this->assertSame(['total' => 50000, 'count' => 2], $component->instance()->selectedSummary);

        $component->call('toggleSelectAll');
        $this->assertSame(['total' => 80000, 'count' => 3], $component->instance()->selectedSummary);
    }

    public function test_create_report_submits_selected_transactions(): void
    {
        $this->travelTo('2026-11-20 09:00:00');
        $user = User::factory()->create();
        $selected = Transaction::factory()->for($user)->reimbursable()->create(['amount' => 45000]);
        $notSelected = Transaction::factory()->for($user)->reimbursable()->create(['amount' => 5000]);

        Livewire::actingAs($user)->test(Reimburse::class)
            ->set('selectedTransactionIds', [(string) $selected->id])
            ->call('createReport')
            ->assertDispatched('toast', type: 'success')
            ->assertSee('RB-202611-001')
            ->assertSee(route('reimburse.pdf', Reimbursement::query()->sole()))
            ->assertSee('Unduh Excel');

        $reimbursement = Reimbursement::query()->sole();
        $this->assertSame('RB-202611-001', $reimbursement->code);
        $this->assertNotNull($reimbursement->submitted_at);
        $this->assertSame(ReimburseStatus::Diajukan, $selected->fresh()->reimburseStatus());
        $this->assertSame(ReimburseStatus::BelumDiajukan, $notSelected->fresh()->reimburseStatus());
    }

    public function test_create_report_ignores_other_users_transactions(): void
    {
        $user = User::factory()->create();
        $otherTransaction = Transaction::factory()->reimbursable()->create();

        Livewire::actingAs($user)->test(Reimburse::class)
            ->set('selectedTransactionIds', [(string) $otherTransaction->id])
            ->call('createReport')
            ->assertDispatched('toast', type: 'error');

        $this->assertDatabaseCount('reimbursements', 0);
        $this->assertNull($otherTransaction->fresh()->reimbursement_id);
    }

    public function test_cancel_report_keeps_row_with_snapshot_and_releases_transactions(): void
    {
        $this->travelTo('2026-11-20 09:00:00');
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create(['name' => 'BPBD']);
        $first = Transaction::factory()->for($user)->reimbursable()->create(['project_id' => $project->id, 'amount' => 45000, 'description' => 'Grab BPBD']);
        $second = Transaction::factory()->for($user)->reimbursable()->create(['amount' => 5000, 'description' => 'Parkir umum']);
        $reimbursement = app(ReimbursementManager::class)->submit($user, [$first->id, $second->id]);

        Livewire::actingAs($user)->test(Reimburse::class)
            ->call('cancelReimbursement', $reimbursement->id)
            ->assertDispatched('toast', type: 'success')
            ->assertSee('Dibatalkan')
            ->assertSee('Rp50.000')
            ->assertDontSee('Tandai sudah diganti')
            ->assertDontSee('Batalkan pengajuan');

        $reimbursement->refresh();
        $this->assertModelExists($reimbursement);
        $this->assertTrue($reimbursement->isCancelled());
        $this->assertSame(ReimburseStatus::Dibatalkan, $reimbursement->status());
        $this->assertSame(50000, $reimbursement->cancelled_snapshot['total']);
        $this->assertSame(2, $reimbursement->cancelled_snapshot['count']);
        $this->assertSame('BPBD', collect($reimbursement->cancelled_snapshot['transactions'])->firstWhere('id', $first->id)['project_name']);
        $this->assertSame(['count' => 2, 'total' => 50000, 'projects' => ['BPBD', 'Tanpa proyek']], $reimbursement->historySummary());
        $this->assertSame(ReimburseStatus::BelumDiajukan, $first->fresh()->reimburseStatus());
        $this->assertSame(ReimburseStatus::BelumDiajukan, $second->fresh()->reimburseStatus());
    }

    public function test_code_is_not_reused_after_cancellation(): void
    {
        $this->travelTo('2026-11-20 09:00:00');
        $user = User::factory()->create();
        $transaction = Transaction::factory()->for($user)->reimbursable()->create();
        $manager = app(ReimbursementManager::class);

        $first = $manager->submit($user, [$transaction->id]);
        $manager->cancel($first);
        $second = $manager->submit($user, [$transaction->id]);

        $this->assertSame('RB-202611-001', $first->code);
        $this->assertSame('RB-202611-002', $second->code);
        $this->assertSame(2, Reimbursement::query()->where('user_id', $user->id)->count());
    }

    public function test_cancelled_report_has_no_actions(): void
    {
        $user = User::factory()->create();
        $reimbursement = Reimbursement::factory()->for($user)->cancelled()->create();

        Livewire::actingAs($user)->test(Reimburse::class)
            ->call('markReimbursed', $reimbursement->id)
            ->assertDispatched('toast', type: 'error')
            ->call('cancelReimbursement', $reimbursement->id)
            ->assertDispatched('toast', type: 'error');

        $reimbursement->refresh();
        $this->assertNull($reimbursement->reimbursed_at);
        $this->assertSame(0, $reimbursement->incomeTransactions()->count());
    }

    public function test_cannot_cancel_reimbursed_report(): void
    {
        $user = User::factory()->create();
        $reimbursement = Reimbursement::factory()->for($user)->reimbursed()->create();

        Livewire::actingAs($user)->test(Reimburse::class)
            ->call('cancelReimbursement', $reimbursement->id)
            ->assertDispatched('toast', type: 'error');

        $this->assertFalse($reimbursement->fresh()->isCancelled());
    }

    public function test_mark_reimbursed_creates_income_and_unmark_removes_it(): void
    {
        $this->travelTo('2026-11-25 10:00:00');
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create(['name' => 'BPBD']);
        $reimbursement = Reimbursement::factory()->for($user)->create(['code' => 'RB-202611-003']);
        Transaction::factory()->for($user)->reimbursable()->create(['reimbursement_id' => $reimbursement->id, 'project_id' => $project->id, 'amount' => 45000]);
        Transaction::factory()->for($user)->reimbursable()->create(['reimbursement_id' => $reimbursement->id, 'project_id' => $project->id, 'amount' => 30000]);

        Livewire::actingAs($user)->test(Reimburse::class)
            ->call('markReimbursed', $reimbursement->id)
            ->assertDispatched('toast', type: 'success')
            ->assertSee('Sudah diganti');

        $reimbursement->refresh();
        $income = $reimbursement->incomeTransactions()->sole();
        $this->assertNotNull($reimbursement->reimbursed_at);
        $this->assertSame(TransactionType::Pemasukan, $income->type);
        $this->assertSame(75000, $income->amount);
        $this->assertSame('Penggantian reimburse RB-202611-003 (BPBD)', $income->description);
        $this->assertSame('Lainnya', $income->category->name);
        $this->assertNull($income->category->user_id);
        $this->assertSame($project->id, $income->project_id);
        $this->assertSame('2026-11-25', $income->transaction_date->toDateString());
        $this->assertSame(2, $reimbursement->transactions()->count());

        Livewire::actingAs($user)->test(Reimburse::class)
            ->call('unmarkReimbursed', $reimbursement->id)
            ->assertDispatched('toast', type: 'success');

        $reimbursement->refresh();
        $this->assertNull($reimbursement->reimbursed_at);
        $this->assertSame(0, $reimbursement->incomeTransactions()->count());
        $this->assertSoftDeleted($income);
    }

    public function test_mark_reimbursed_with_multiple_projects_creates_income_per_project(): void
    {
        $user = User::factory()->create();
        $bpbd = Project::factory()->for($user)->create(['name' => 'BPBD']);
        $dinas = Project::factory()->for($user)->create(['name' => 'Dinas PU']);
        $reimbursement = Reimbursement::factory()->for($user)->create(['code' => 'RB-202611-004']);
        foreach ([[$bpbd->id, 45000], [$bpbd->id, 30000], [$dinas->id, 12500], [null, 5000]] as [$projectId, $amount]) {
            Transaction::factory()->for($user)->reimbursable()->create(['reimbursement_id' => $reimbursement->id, 'project_id' => $projectId, 'amount' => $amount]);
        }

        Livewire::actingAs($user)->test(Reimburse::class)->call('markReimbursed', $reimbursement->id);

        $incomes = $reimbursement->incomeTransactions()->get()->keyBy('description');
        $this->assertCount(3, $incomes);
        $this->assertSame(75000, $incomes['Penggantian reimburse RB-202611-004 (BPBD)']->amount);
        $this->assertSame($bpbd->id, $incomes['Penggantian reimburse RB-202611-004 (BPBD)']->project_id);
        $this->assertSame(12500, $incomes['Penggantian reimburse RB-202611-004 (Dinas PU)']->amount);
        $this->assertSame($dinas->id, $incomes['Penggantian reimburse RB-202611-004 (Dinas PU)']->project_id);
        $this->assertSame(5000, $incomes['Penggantian reimburse RB-202611-004 (Tanpa proyek)']->amount);
        $this->assertNull($incomes['Penggantian reimburse RB-202611-004 (Tanpa proyek)']->project_id);
        $this->assertSame(92500, (int) $incomes->sum('amount'));

        Livewire::actingAs($user)->test(Reimburse::class)->call('unmarkReimbursed', $reimbursement->id);

        $this->assertSame(0, $reimbursement->incomeTransactions()->count());
        foreach ($incomes as $income) {
            $this->assertSoftDeleted($income);
        }
    }

    public function test_reimbursement_income_cannot_be_changed_or_deleted_from_form(): void
    {
        $user = User::factory()->create();
        $reimbursement = Reimbursement::factory()->for($user)->create();
        Transaction::factory()->for($user)->reimbursable()->create(['reimbursement_id' => $reimbursement->id, 'amount' => 20000]);

        Livewire::actingAs($user)->test(Reimburse::class)->call('markReimbursed', $reimbursement->id);
        $income = $reimbursement->incomeTransactions()->sole();

        Livewire::actingAs($user)->test(TransactionForm::class)
            ->call('open', $income->id)
            ->assertSee('penggantian reimburse')
            ->set('amount', 99000)
            ->call('save')
            ->assertHasErrors(['amount'])
            ->call('delete')
            ->assertDispatched('toast', type: 'error');

        $this->assertNotSoftDeleted($income);
        $this->assertSame(20000, $income->fresh()->amount);
    }

    public function test_cannot_act_on_other_users_reimbursement(): void
    {
        $user = User::factory()->create();
        $otherReimbursement = Reimbursement::factory()->create();

        Livewire::actingAs($user)->test(Reimburse::class)
            ->call('markReimbursed', $otherReimbursement->id)
            ->assertNotFound();

        Livewire::actingAs($user)->test(Reimburse::class)
            ->call('cancelReimbursement', $otherReimbursement->id)
            ->assertNotFound();

        $this->assertNull($otherReimbursement->fresh()->reimbursed_at);
    }

    public function test_dashboard_shows_unsubmitted_reimburse_card(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(Dashboard::class)->assertDontSee('Reimburse belum diajukan');

        Transaction::factory()->for($user)->reimbursable()->create(['amount' => 45000]);
        Transaction::factory()->for($user)->reimbursable()->create(['amount' => 30000]);

        Livewire::actingAs($user)->test(Dashboard::class)
            ->assertSee('Reimburse belum diajukan')
            ->assertSee('Rp75.000')
            ->assertSee('(2 transaksi)');
    }

    public function test_history_and_dashboard_rows_show_reimburse_label_and_project(): void
    {
        $user = User::factory()->create();
        $category = Category::query()->whereNull('user_id')->where('name', 'Transport')->first();
        $project = Project::factory()->for($user)->create(['name' => 'BPBD']);
        Transaction::factory()->for($user)->for($category)->reimbursable()->create([
            'project_id' => $project->id,
            'transaction_date' => now()->toDateString(),
        ]);

        $this->actingAs($user)->get(route('riwayat'))
            ->assertSee('Reimburse')
            ->assertSee('&middot; BPBD', false);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertSee('&middot; BPBD', false);
    }

    public function test_profile_saves_reimburse_data(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(Profile::class)
            ->set('companyName', 'PT Maju Bersama')
            ->set('position', 'Staf IT')
            ->set('supervisorName', 'Bapak Pembimbing')
            ->call('updateReimburseProfile')
            ->assertHasNoErrors()
            ->assertDispatched('toast', type: 'success');

        $user->refresh();
        $this->assertSame('PT Maju Bersama', $user->company_name);
        $this->assertSame('Staf IT', $user->position);
        $this->assertSame('Bapak Pembimbing', $user->supervisor_name);

        Livewire::actingAs($user)->test(Profile::class)
            ->assertSet('companyName', 'PT Maju Bersama')
            ->set('supervisorName', '')
            ->call('updateReimburseProfile');

        $this->assertNull($user->fresh()->supervisor_name);
    }
}
