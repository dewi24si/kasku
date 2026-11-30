<?php

namespace Tests\Feature\Admin;

use App\ChatRole;
use App\Livewire\Admin\TeamProjectDetail;
use App\Livewire\Chat;
use App\Livewire\Reimburse;
use App\Livewire\TransactionForm;
use App\Models\ChatMessage;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Services\Ai\Functions\HapusTransaksiFunction;
use App\Services\Ai\Functions\UbahTransaksiFunction;
use App\Services\Reimburse\ReimbursementManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use Tests\Support\BuildsTeamProject;
use Tests\TestCase;

class TeamProjectAdminViewTest extends TestCase
{
    use BuildsTeamProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildTeamProject();
    }

    public function test_admin_sees_team_transactions_of_all_members_with_correct_totals(): void
    {
        $component = Livewire::actingAs($this->admin)->test(TeamProjectDetail::class, ['project' => $this->teamProject])
            ->assertOk()
            ->assertSee('Sewa mobil tim')
            ->assertSee('Parkir tim')
            ->assertSee('Bensin tim Budi')
            ->assertSee('Uang pegangan tim')
            ->assertSee('no struk')
            ->assertSee(route('struk.foto', $this->andiTeamExpense), false);

        $summaries = $component->instance()->summaries->keyBy(fn (array $summary): int => $summary['user']->id);

        $this->assertSame(2_000_000, $summaries[$this->andi->id]['credit']);
        $this->assertSame(450_000, $summaries[$this->andi->id]['debit']);
        $this->assertSame(1_550_000, $summaries[$this->andi->id]['balance']);
        $this->assertSame(0, $summaries[$this->budi->id]['credit']);
        $this->assertSame(500_000, $summaries[$this->budi->id]['debit']);
        $this->assertSame(-500_000, $summaries[$this->budi->id]['balance']);
        $this->assertSame(['credit' => 2_000_000, 'debit' => 950_000, 'balance' => 1_050_000, 'count' => 4], $component->instance()->totals);

        $component->assertSee('Rp1.550.000')->assertSee('-Rp500.000')->assertSee('Rp1.050.000');
    }

    public function test_member_and_date_filters_narrow_the_list_and_summary(): void
    {
        $component = Livewire::actingAs($this->admin)->test(TeamProjectDetail::class, ['project' => $this->teamProject])
            ->set('memberFilter', (string) $this->budi->id)
            ->assertSee('Bensin tim Budi')
            ->assertDontSee('Sewa mobil tim')
            ->set('memberFilter', '')
            ->set('startDate', '2026-11-06')
            ->set('endDate', '2026-11-06')
            ->assertSee('Parkir tim')
            ->assertDontSee('Sewa mobil tim')
            ->assertDontSee('Bensin tim Budi');

        $andi = $component->instance()->summaries->firstWhere(fn (array $summary): bool => $summary['user']->is($this->andi));
        $this->assertSame(['credit' => 0, 'debit' => 150_000, 'balance' => -150_000], array_intersect_key($andi, array_flip(['credit', 'debit', 'balance'])));
    }

    public function test_admin_never_sees_personal_transactions_private_projects_chat_or_budget_on_the_page(): void
    {
        $this->actingAs($this->admin)->get(route('admin.proyek.detail', $this->teamProject))
            ->assertOk()
            ->assertSee('Sewa mobil tim')
            ->assertDontSee('Jajan rahasia Andi')
            ->assertDontSee('Belanja proyek pribadi rahasia')
            ->assertDontSee('Proyek Pribadi Andi')
            ->assertDontSee('Pesan chat rahasia Andi')
            ->assertDontSee('987.654');

        $this->actingAs($this->admin)->get(route('admin.proyek'))
            ->assertOk()
            ->assertDontSee('Proyek Pribadi Andi');

        $this->actingAs($this->admin)->get(route('admin.proyek.detail', $this->andiPersonalProject))->assertForbidden();
    }

    public function test_admin_can_open_receipt_photo_only_for_team_project_transactions(): void
    {
        $this->actingAs($this->admin)->get(route('struk.foto', $this->andiTeamExpense))->assertOk();
        $this->actingAs($this->admin)->get(route('struk.foto', $this->andiPersonalExpense))->assertForbidden();
        $this->actingAs($this->admin)->get(route('struk.foto', $this->andiPrivateProjectExpense))->assertForbidden();

        $photoMessage = ChatMessage::query()->create([
            'user_id' => $this->andi->id, 'role' => ChatRole::User, 'content' => 'foto',
            'attachment' => ['type' => 'receipt_photo', 'path' => $this->andiTeamExpense->receipt_path],
        ]);
        $this->actingAs($this->admin)->get(route('struk.foto-chat', $photoMessage))->assertForbidden();
    }

    public function test_receipt_photo_access_ends_when_transaction_leaves_the_team_project(): void
    {
        $this->andiTeamExpense->update(['project_id' => null, 'is_reimbursable' => false]);

        $this->actingAs($this->admin)->get(route('struk.foto', $this->andiTeamExpense))->assertForbidden();
    }

    public function test_admin_can_download_team_reimbursements_but_not_personal_project_ones(): void
    {
        $manager = app(ReimbursementManager::class);
        $teamReport = $manager->submit($this->andi, Transaction::query()->where('user_id', $this->andi->id)->where('project_id', $this->teamProject->id)->pluck('id')->all());
        $privateReport = $manager->submit($this->andi, [$this->andiPrivateProjectExpense->id]);

        Livewire::actingAs($this->admin)->test(TeamProjectDetail::class, ['project' => $this->teamProject])
            ->assertSee($teamReport->code)
            ->assertDontSee($privateReport->code)
            ->assertSee(route('reimburse.excel', $teamReport), false)
            ->assertSee(route('reimburse.pdf', $teamReport), false);

        $this->actingAs($this->admin)->get(route('reimburse.excel', $teamReport))->assertOk();
        $pdf = $this->actingAs($this->admin)->get(route('reimburse.pdf', $teamReport))->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdf->headers->get('content-type'));

        $this->actingAs($this->admin)->get(route('reimburse.excel', $privateReport))->assertForbidden();
        $this->actingAs($this->admin)->get(route('reimburse.pdf', $privateReport))->assertForbidden();
    }

    public function test_admin_download_endpoints_never_include_member_personal_data(): void
    {
        $csv = $this->actingAs($this->admin)->get(route('riwayat.ekspor', ['scope' => 'semua']))->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Jajan rahasia Andi', $csv);
        $this->assertStringNotContainsString('Sewa mobil tim', $csv);

        $this->actingAs($this->admin)->get(route('reimburse.ekspor-excel', [
            'project_id' => $this->andiPersonalProject->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-30',
        ]))->assertForbidden();
    }

    public function test_admin_cannot_change_delete_submit_or_settle_member_transactions(): void
    {
        $this->assertFalse($this->admin->can('update', $this->andiTeamExpense));
        $this->assertFalse($this->admin->can('delete', $this->andiTeamExpense));
        $this->assertTrue($this->admin->can('view', $this->andiTeamExpense));

        Livewire::actingAs($this->admin)->test(Chat::class)
            ->call('removeProject', $this->andiTeamExpense->id)
            ->assertForbidden();

        // Form ubah hanya mencari transaksi milik user yang login.
        Livewire::actingAs($this->admin)->test(TransactionForm::class)
            ->call('open', $this->andiTeamExpense->id)
            ->assertNotFound();

        $ubah = app(UbahTransaksiFunction::class);
        $hapus = app(HapusTransaksiFunction::class);
        $ubahArgs = ['transaction_id' => $this->andiTeamExpense->id, 'changes' => ['amount' => 1]];
        $hapusArgs = ['transaction_id' => $this->andiTeamExpense->id];
        $this->assertTrue(Validator::make($ubahArgs, $ubah->rules($this->admin, $ubahArgs))->fails());
        $this->assertTrue(Validator::make($hapusArgs, $hapus->rules($this->admin, $hapusArgs))->fails());

        $report = app(ReimbursementManager::class)->submit($this->andi, [$this->andiTeamExpense->id]);
        $this->assertFalse($this->admin->can('update', $report));

        // Halaman Reimburse hanya mencari pengajuan milik user yang login (batalkan, selesaikan).
        Livewire::actingAs($this->admin)->test(Reimburse::class)
            ->call('cancelReimbursement', $report->id)
            ->assertNotFound();
        Livewire::actingAs($this->admin)->test(Reimburse::class)
            ->call('openSettlement', $report->id)
            ->assertNotFound();

        $this->andiTeamExpense->refresh();
        $this->assertSame(300_000, $this->andiTeamExpense->amount);
        $this->assertNull($this->andiTeamExpense->deleted_at);
        $this->assertFalse(Reimbursement::query()->findOrFail($report->id)->isCancelled());
    }
}
