<?php

namespace Tests\Feature\Admin;

use App\ChatRole;
use App\Livewire\Admin\TeamProjectDetail;
use App\Livewire\Chat;
use App\Livewire\Reimburse;
use App\Livewire\TransactionForm;
use App\Models\Category;
use App\Models\Project;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ai\Functions\TambahTransaksiFunction;
use App\Services\Ai\PromptBuilder;
use App\TransactionType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use Tests\Support\BuildsTeamProject;
use Tests\Support\FakesClaude;
use Tests\TestCase;

class TeamProjectMemberTest extends TestCase
{
    use BuildsTeamProject, FakesClaude, RefreshDatabase;

    private User $outsider;

    private Category $outsiderTransport;

    protected function setUp(): void
    {
        parent::setUp();

        $this->buildTeamProject();
        $this->outsider = User::factory()->create(['name' => 'Citra Luar']);
        $this->outsiderTransport = Category::factory()->for($this->outsider)->create(['type' => TransactionType::Pengeluaran, 'name' => 'Transport']);
    }

    public function test_member_can_put_transaction_into_team_project_from_the_form(): void
    {
        Livewire::actingAs($this->andi)->test(TransactionForm::class)
            ->call('open')
            ->assertSee('Proyek Tim Hanggar (tim)')
            ->set('type', 'pengeluaran')
            ->set('categoryId', $this->andiTransport->id)
            ->set('amount', 65_000)
            ->set('description', 'Ojek ke hanggar')
            ->set('projectId', $this->teamProject->id)
            ->call('save')
            ->assertHasNoErrors();

        $transaction = Transaction::query()->where('description', 'Ojek ke hanggar')->sole();
        $this->assertSame($this->teamProject->id, $transaction->project_id);
        $this->assertTrue($transaction->is_reimbursable);
    }

    public function test_non_member_is_rejected_by_the_form(): void
    {
        Livewire::actingAs($this->outsider)->test(TransactionForm::class)
            ->call('open')
            ->assertDontSee('Proyek Tim Hanggar')
            ->set('type', 'pengeluaran')
            ->set('categoryId', $this->outsiderTransport->id)
            ->set('amount', 65_000)
            ->set('projectId', $this->teamProject->id)
            ->call('save')
            ->assertHasErrors('projectId');

        $this->assertSame(0, Transaction::query()->where('user_id', $this->outsider->id)->count());
    }

    public function test_member_can_use_team_project_in_project_mode_and_quick_tag_chip(): void
    {
        $expense = $this->recordedExpenseFor($this->andi, $this->andiTransport);

        Livewire::actingAs($this->andi)->test(Chat::class)
            ->assertSee('Proyek Tim Hanggar (tim)')
            ->call('selectProject', $this->teamProject->id)
            ->assertSet('activeProjectId', $this->teamProject->id)
            ->assertSee('Proyek: Proyek Tim Hanggar (tim)')
            ->call('assignProject', $expense->id, $this->teamProject->id)
            ->assertDispatched('toast', type: 'success');

        $this->assertSame($this->teamProject->id, $expense->refresh()->project_id);
    }

    public function test_non_member_cannot_use_team_project_in_project_mode_or_chip(): void
    {
        $expense = $this->recordedExpenseFor($this->outsider, $this->outsiderTransport);

        Livewire::actingAs($this->outsider)->test(Chat::class)
            ->assertDontSee('Proyek Tim Hanggar')
            ->call('selectProject', $this->teamProject->id)
            ->assertForbidden();

        Livewire::actingAs($this->outsider)->test(Chat::class)
            ->call('assignProject', $expense->id, $this->teamProject->id)
            ->assertForbidden();

        $this->assertNull($expense->refresh()->project_id);
    }

    public function test_super_admin_who_is_not_a_member_cannot_use_team_project_for_own_transactions(): void
    {
        Livewire::actingAs($this->admin)->test(Chat::class)
            ->call('selectProject', $this->teamProject->id)
            ->assertForbidden();
    }

    public function test_ai_can_put_member_transaction_into_team_project_and_rejects_non_member(): void
    {
        $this->fakeClaudeToolUse('tambah_transaksi', ['items' => [[
            'type' => 'pengeluaran', 'category_id' => $this->andiTransport->id, 'amount' => 45_000,
            'description' => 'Grab ke hanggar', 'transaction_date' => now()->toDateString(), 'project_id' => $this->teamProject->id,
        ]]]);

        Livewire::actingAs($this->andi)->test(Chat::class)
            ->set('message', 'grab ke hanggar 45rb proyek tim hanggar')
            ->call('sendMessage')
            ->assertHasNoErrors();

        $this->assertSame($this->teamProject->id, Transaction::query()->where('description', 'Grab ke hanggar')->sole()->project_id);

        $prompt = app(PromptBuilder::class)->build($this->andi);
        $this->assertStringContainsString('Proyek Tim Hanggar (tim)', $prompt);
        $this->assertStringNotContainsString('Proyek Tim Hanggar', app(PromptBuilder::class)->build($this->outsider));

        $function = app(TambahTransaksiFunction::class);
        $args = ['items' => [[
            'type' => 'pengeluaran', 'category_id' => $this->outsiderTransport->id, 'amount' => 45_000,
            'description' => 'Coba pakai proyek orang', 'transaction_date' => now()->toDateString(), 'project_id' => $this->teamProject->id,
        ]]];
        $this->assertTrue(Validator::make($args, $function->rules($this->outsider, $args))->fails());
    }

    public function test_removed_member_cannot_use_project_but_old_transactions_stay_in_the_report(): void
    {
        Livewire::actingAs($this->admin)->test(TeamProjectDetail::class, ['project' => $this->teamProject])
            ->call('removeMember', $this->budi->id)
            ->assertDispatched('toast', type: 'success');

        $this->assertFalse($this->teamProject->hasMember($this->budi));

        $oldTransaction = Transaction::query()->where('description', 'Bensin tim Budi')->sole();
        $this->assertSame($this->teamProject->id, $oldTransaction->project_id);

        Livewire::actingAs($this->budi)->test(TransactionForm::class)
            ->call('open')
            ->assertDontSee('Proyek Tim Hanggar')
            ->set('type', 'pengeluaran')
            ->set('categoryId', $this->budiTransport->id)
            ->set('amount', 20_000)
            ->set('projectId', $this->teamProject->id)
            ->call('save')
            ->assertHasErrors('projectId');

        Livewire::actingAs($this->budi)->test(Chat::class)
            ->call('selectProject', $this->teamProject->id)
            ->assertForbidden();

        $this->actingAs($this->budi)->withSession([Chat::ACTIVE_PROJECT_SESSION_KEY => $this->teamProject->id]);
        Livewire::test(Chat::class)->assertSet('activeProjectId', null);

        $function = app(TambahTransaksiFunction::class);
        $args = ['items' => [[
            'type' => 'pengeluaran', 'category_id' => $this->budiTransport->id, 'amount' => 20_000,
            'description' => 'Setelah dikeluarkan', 'transaction_date' => now()->toDateString(), 'project_id' => $this->teamProject->id,
        ]]];
        $this->assertTrue(Validator::make($args, $function->rules($this->budi, $args))->fails());

        // Mengubah transaksi lama tetap boleh, proyeknya tetap terpasang.
        Livewire::actingAs($this->budi)->test(TransactionForm::class)
            ->call('open', $oldTransaction->id)
            ->set('description', 'Bensin tim Budi (revisi)')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame($this->teamProject->id, $oldTransaction->refresh()->project_id);

        $budiSummary = Livewire::actingAs($this->admin)->test(TeamProjectDetail::class, ['project' => $this->teamProject])
            ->assertSee('Bensin tim Budi (revisi)')
            ->assertSee('Dikeluarkan')
            ->instance()->summaries->firstWhere(fn (array $summary): bool => $summary['user']->is($this->budi));

        $this->assertFalse($budiSummary['is_member']);
        $this->assertSame(500_000, $budiSummary['debit']);
    }

    public function test_admin_adds_member_by_registered_email_only(): void
    {
        Livewire::actingAs($this->admin)->test(TeamProjectDetail::class, ['project' => $this->teamProject])
            ->set('memberEmail', 'belum-daftar@contoh.test')
            ->call('addMember')
            ->assertHasErrors('memberEmail')
            ->assertSee('Email ini belum punya akun Kasku')
            ->set('memberEmail', $this->outsider->email)
            ->call('addMember')
            ->assertHasNoErrors()
            ->assertSee('Citra Luar');

        $this->assertTrue($this->teamProject->hasMember($this->outsider));
    }

    public function test_reimburse_page_groups_team_and_personal_projects_and_shows_notice_once(): void
    {
        Livewire::actingAs($this->andi)->test(Reimburse::class)
            ->assertSee('Proyek Tim')
            ->assertSee('Proyek Pribadi')
            ->assertSee('Proyek Tim Hanggar')
            ->assertSee('Proyek Pribadi Andi')
            ->assertSee('Transaksi yang kamu masukkan ke proyek tim bisa dilihat oleh admin proyek. Transaksi pribadi, chat, dan budget-mu tetap tidak terlihat.')
            ->assertDontSeeHtml('wire:click="openProjectForm('.$this->teamProject->id.')"')
            ->assertSeeHtml('wire:click="openProjectForm('.$this->andiPersonalProject->id.')"');

        $this->assertNotNull($this->andi->refresh()->team_notice_seen_at);

        Livewire::actingAs($this->andi)->test(Reimburse::class)
            ->assertDontSee('Transaksi yang kamu masukkan ke proyek tim bisa dilihat oleh admin proyek.');

        Livewire::actingAs($this->outsider)->test(Reimburse::class)
            ->assertDontSee('Transaksi yang kamu masukkan ke proyek tim bisa dilihat oleh admin proyek.')
            ->assertDontSee('Proyek Tim Hanggar');
    }

    public function test_member_cannot_edit_archive_or_delete_team_project(): void
    {
        $this->assertFalse($this->andi->can('update', $this->teamProject));
        $this->assertFalse($this->andi->can('delete', $this->teamProject));
        $this->assertTrue($this->andi->can('view', $this->teamProject));
        $this->assertFalse($this->outsider->can('view', $this->teamProject));

        Livewire::actingAs($this->andi)->test(Reimburse::class)
            ->call('toggleArchiveProject', $this->teamProject->id)
            ->assertNotFound();

        $this->assertTrue($this->teamProject->refresh()->is_active);
    }

    public function test_archived_team_project_is_not_offered_for_new_transactions(): void
    {
        $this->teamProject->update(['is_active' => false]);

        $this->assertFalse(Project::query()->usableBy($this->andi)->active()->whereKey($this->teamProject->id)->exists());
        Livewire::actingAs($this->andi)->test(Chat::class)->assertDontSee('Proyek Tim Hanggar');
    }

    private function recordedExpenseFor(User $user, Category $category): Transaction
    {
        $transaction = Transaction::factory()->for($user)->for($category)->expense()->create([
            'amount' => 45_000, 'description' => 'Grab dari chat', 'project_id' => null, 'is_reimbursable' => false,
        ]);

        $user->chatMessages()->create([
            'role' => ChatRole::Assistant,
            'content' => 'Tercatat.',
            'attachment' => ['type' => 'transaction', 'action' => 'created', 'transactions' => [[
                'id' => $transaction->id, 'type' => 'pengeluaran', 'amount' => 45_000, 'description' => 'Grab dari chat',
                'transaction_date' => $transaction->transaction_date->toDateString(),
                'category' => ['id' => $category->id, 'name' => 'Transport', 'icon' => null],
                'is_reimbursable' => false, 'project' => null,
            ]]],
        ]);

        return $transaction;
    }
}
