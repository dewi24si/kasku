<?php

namespace Tests\Feature\Reimburse;

use App\AiFunctionStatus;
use App\Livewire\Chat;
use App\Livewire\TransactionForm;
use App\Models\AiFunctionLog;
use App\Models\Category;
use App\Models\ChatMessage;
use App\Models\Project;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ai\PromptBuilder;
use App\TransactionType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\FakesClaude;
use Tests\TestCase;

class ReimburseMarkingTest extends TestCase
{
    use FakesClaude, RefreshDatabase;

    public function test_form_marks_expense_as_reimbursable_with_project(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->create(['type' => TransactionType::Pengeluaran]);
        $project = Project::factory()->for($user)->create(['name' => 'BPBD']);

        Livewire::actingAs($user)->test(TransactionForm::class)
            ->call('open')
            ->set('categoryId', $category->id)
            ->set('amount', 45000)
            ->set('projectId', $project->id)
            ->assertSet('isReimbursable', true)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('transactions', [
            'user_id' => $user->id,
            'amount' => 45000,
            'project_id' => $project->id,
            'is_reimbursable' => true,
        ]);
    }

    public function test_form_toggle_marks_expense_without_project(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->create(['type' => TransactionType::Pengeluaran]);

        Livewire::actingAs($user)->test(TransactionForm::class)
            ->call('open')
            ->set('categoryId', $category->id)
            ->set('amount', 15000)
            ->set('isReimbursable', true)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('transactions', ['amount' => 15000, 'project_id' => null, 'is_reimbursable' => true]);
    }

    public function test_form_income_with_project_is_not_reimbursable(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->create(['type' => TransactionType::Pemasukan]);
        $project = Project::factory()->for($user)->create();

        Livewire::actingAs($user)->test(TransactionForm::class)
            ->call('open')
            ->set('type', 'pemasukan')
            ->set('categoryId', $category->id)
            ->set('amount', 1000000)
            ->set('isReimbursable', true)
            ->set('projectId', $project->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('transactions', ['amount' => 1000000, 'project_id' => $project->id, 'is_reimbursable' => false]);
    }

    public function test_form_rejects_other_users_and_archived_projects(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->create(['type' => TransactionType::Pengeluaran]);
        $otherProject = Project::factory()->create();
        $archivedProject = Project::factory()->for($user)->archived()->create();

        foreach ([$otherProject, $archivedProject] as $project) {
            Livewire::actingAs($user)->test(TransactionForm::class)
                ->call('open')
                ->set('categoryId', $category->id)
                ->set('amount', 10000)
                ->set('projectId', $project->id)
                ->call('save')
                ->assertHasErrors(['projectId']);
        }

        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_form_lists_only_active_projects_of_user(): void
    {
        $user = User::factory()->create();
        Project::factory()->for($user)->create(['name' => 'Proyek Aktif']);
        Project::factory()->for($user)->archived()->create(['name' => 'Proyek Lama']);
        Project::factory()->create(['name' => 'Proyek Orang Lain']);

        Livewire::actingAs($user)->test(TransactionForm::class)
            ->call('open')
            ->assertSee('Proyek Aktif')
            ->assertDontSee('Proyek Lama')
            ->assertDontSee('Proyek Orang Lain')
            ->assertSee('Untuk reimburse kantor');
    }

    public function test_ai_records_reimbursable_expense_with_project(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->create(['type' => TransactionType::Pengeluaran, 'name' => 'Transport']);
        $project = Project::factory()->for($user)->create(['name' => 'BPBD']);

        $this->fakeClaudeToolUse('tambah_transaksi', ['items' => [[
            'type' => 'pengeluaran', 'category_id' => $category->id, 'amount' => 45000,
            'description' => 'Grab ke BPBD', 'transaction_date' => now()->toDateString(),
            'reimbursable' => true, 'project_id' => $project->id,
        ]]]);

        Livewire::actingAs($user)->test(Chat::class)
            ->set('message', 'grab ke BPBD 45rb, reimburse proyek BPBD')
            ->call('sendMessage')
            ->assertSee('Reimburse')
            ->assertSee('BPBD');

        $this->assertDatabaseHas('transactions', ['amount' => 45000, 'project_id' => $project->id, 'is_reimbursable' => true]);
        $card = ChatMessage::query()->whereNotNull('attachment')->latest('id')->first()->attachment['transactions'][0];
        $this->assertTrue($card['is_reimbursable']);
        $this->assertSame('BPBD', $card['project']['name']);
    }

    public function test_ai_expense_with_project_is_reimbursable_even_without_flag(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->create(['type' => TransactionType::Pengeluaran]);
        $project = Project::factory()->for($user)->create();

        $this->fakeClaudeToolUse('tambah_transaksi', ['items' => [[
            'type' => 'pengeluaran', 'category_id' => $category->id, 'amount' => 20000,
            'transaction_date' => now()->toDateString(), 'project_id' => $project->id,
        ]]]);

        Livewire::actingAs($user)->test(Chat::class)->set('message', 'parkir 20rb proyek itu')->call('sendMessage');

        $this->assertDatabaseHas('transactions', ['amount' => 20000, 'is_reimbursable' => true]);
    }

    public function test_ai_rejects_project_of_other_user_or_missing_project(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->create(['type' => TransactionType::Pengeluaran]);
        $otherProject = Project::factory()->create();

        $this->fakeClaudeToolUseSequence(array_map(fn (int $projectId): array => ['tambah_transaksi', ['items' => [[
            'type' => 'pengeluaran', 'category_id' => $category->id, 'amount' => 20000,
            'transaction_date' => now()->toDateString(), 'project_id' => $projectId,
        ]]]], [$otherProject->id, 999999]));

        $chat = Livewire::actingAs($user)->test(Chat::class);

        foreach (['parkir 20rb proyek orang', 'parkir 20rb proyek ngarang'] as $message) {
            $chat->set('message', $message)->call('sendMessage')->assertSee('Proyek itu tidak ada di daftar proyek aktifmu');
        }

        $this->assertDatabaseCount('transactions', 0);
        $this->assertSame(2, AiFunctionLog::query()->where('status', AiFunctionStatus::Failed)->count());
    }

    public function test_ai_ubah_can_set_and_release_project(): void
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->create(['type' => TransactionType::Pengeluaran]);
        $project = Project::factory()->for($user)->create();
        $transaction = Transaction::factory()->for($user)->for($category)->expense()->create();

        $this->fakeClaudeToolUseSequence([
            ['ubah_transaksi', ['transaction_id' => $transaction->id, 'changes' => ['project_id' => $project->id]]],
            ['ubah_transaksi', ['transaction_id' => $transaction->id, 'changes' => ['project_id' => 0, 'reimbursable' => false]]],
        ]);

        $chat = Livewire::actingAs($user)->test(Chat::class);
        $chat->set('message', 'masukkan ke proyek')->call('sendMessage');
        $chat->call('confirmFunction', AiFunctionLog::query()->latest('id')->first()->id);

        $transaction->refresh();
        $this->assertSame($project->id, $transaction->project_id);
        $this->assertTrue($transaction->is_reimbursable);

        $chat->set('message', 'lepas proyeknya')->call('sendMessage');
        $chat->call('confirmFunction', AiFunctionLog::query()->latest('id')->first()->id);

        $transaction->refresh();
        $this->assertNull($transaction->project_id);
        $this->assertFalse($transaction->is_reimbursable);
    }

    public function test_prompt_lists_only_active_projects_of_user(): void
    {
        $user = User::factory()->create();
        Project::factory()->for($user)->create(['name' => 'BPBD', 'client' => 'BPBD Riau', 'code' => 'PRJ-07']);
        Project::factory()->for($user)->archived()->create(['name' => 'Proyek Arsip']);
        Project::factory()->create(['name' => 'Proyek Orang Lain']);

        $prompt = app(PromptBuilder::class)->build($user);

        $this->assertStringContainsString('"name":"BPBD","client":"BPBD Riau","code":"PRJ-07"', $prompt);
        $this->assertStringNotContainsString('Proyek Arsip', $prompt);
        $this->assertStringNotContainsString('Proyek Orang Lain', $prompt);
        $this->assertStringContainsString('reimbursable = true', $prompt);
    }

    public function test_submitted_transaction_cannot_change_amount_or_project_via_form(): void
    {
        [$user, $transaction] = $this->submittedExpense();
        $newProject = Project::factory()->for($user)->create();

        Livewire::actingAs($user)->test(TransactionForm::class)
            ->call('open', $transaction->id)
            ->assertSee('Batalkan dulu pengajuannya')
            ->set('amount', 99000)
            ->call('save')
            ->assertHasErrors(['amount'])
            ->assertDispatched('toast', type: 'error');

        Livewire::actingAs($user)->test(TransactionForm::class)
            ->call('open', $transaction->id)
            ->set('projectId', $newProject->id)
            ->call('save')
            ->assertHasErrors(['amount']);

        $transaction->refresh();
        $this->assertSame(45000, $transaction->amount);
        $this->assertNotSame($newProject->id, $transaction->project_id);
    }

    public function test_submitted_transaction_description_can_still_change(): void
    {
        [$user, $transaction] = $this->submittedExpense();

        Livewire::actingAs($user)->test(TransactionForm::class)
            ->call('open', $transaction->id)
            ->set('description', 'Grab ke kantor BPBD')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Grab ke kantor BPBD', $transaction->refresh()->description);
    }

    public function test_submitted_transaction_cannot_be_deleted_via_form(): void
    {
        [$user, $transaction] = $this->submittedExpense();

        Livewire::actingAs($user)->test(TransactionForm::class)
            ->call('open', $transaction->id)
            ->call('delete')
            ->assertDispatched('toast', type: 'error');

        $this->assertNotSoftDeleted($transaction);
    }

    public function test_submitted_transaction_cannot_be_changed_or_deleted_via_ai(): void
    {
        [$user, $transaction] = $this->submittedExpense(reimbursed: true);

        $this->fakeClaudeToolUseSequence([
            ['ubah_transaksi', ['transaction_id' => $transaction->id, 'changes' => ['amount' => 99000]]],
            ['hapus_transaksi', ['transaction_id' => $transaction->id]],
        ]);

        $chat = Livewire::actingAs($user)->test(Chat::class);
        $chat->set('message', 'ubah jadi 99rb')->call('sendMessage')->assertSee('sudah diselesaikan lewat laporan reimburse');
        $chat->set('message', 'hapus aja')->call('sendMessage');

        $this->assertDatabaseMissing('ai_function_logs', ['status' => AiFunctionStatus::PendingConfirmation->value]);
        $this->assertSame(45000, $transaction->refresh()->amount);
        $this->assertNotSoftDeleted($transaction);
    }

    public function test_pending_ai_change_fails_if_transaction_was_submitted_meanwhile(): void
    {
        $user = User::factory()->create();
        $transaction = Transaction::factory()->for($user)->reimbursable()->create(['amount' => 45000]);

        $this->fakeClaudeToolUse('ubah_transaksi', ['transaction_id' => $transaction->id, 'changes' => ['amount' => 99000]]);
        $chat = Livewire::actingAs($user)->test(Chat::class);
        $chat->set('message', 'ubah jadi 99rb')->call('sendMessage');
        $log = AiFunctionLog::query()->latest('id')->first();
        $this->assertSame(AiFunctionStatus::PendingConfirmation, $log->status);

        $transaction->update(['reimbursement_id' => Reimbursement::factory()->for($user)->create()->id]);
        $chat->call('confirmFunction', $log->id);

        $this->assertSame(AiFunctionStatus::Failed, $log->refresh()->status);
        $this->assertSame(45000, $transaction->refresh()->amount);
    }

    /**
     * @return array{0: User, 1: Transaction}
     */
    private function submittedExpense(bool $reimbursed = false): array
    {
        $user = User::factory()->create();
        $category = Category::factory()->for($user)->create(['type' => TransactionType::Pengeluaran]);
        $project = Project::factory()->for($user)->create();
        $reimbursement = $reimbursed ? Reimbursement::factory()->for($user)->settled()->create() : Reimbursement::factory()->for($user)->create();
        $transaction = Transaction::factory()->for($user)->for($category)->reimbursable()->create([
            'amount' => 45000,
            'project_id' => $project->id,
            'reimbursement_id' => $reimbursement->id,
        ]);

        return [$user, $transaction];
    }
}
