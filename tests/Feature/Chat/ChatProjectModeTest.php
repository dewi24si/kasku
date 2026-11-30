<?php

namespace Tests\Feature\Chat;

use App\ChatRole;
use App\Livewire\Chat;
use App\Models\Category;
use App\Models\ChatMessage;
use App\Models\Project;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ai\Functions\TambahTransaksiFunction;
use App\Services\Ai\PromptBuilder;
use App\TransactionType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\FakesClaude;
use Tests\TestCase;

class ChatProjectModeTest extends TestCase
{
    use FakesClaude, RefreshDatabase;

    private User $user;

    private Category $transport;

    private Category $income;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->transport = Category::factory()->for($this->user)->create(['type' => TransactionType::Pengeluaran, 'name' => 'Transport']);
        $this->income = Category::factory()->for($this->user)->create(['type' => TransactionType::Pemasukan, 'name' => 'Lainnya']);
        $this->project = Project::factory()->for($this->user)->create(['name' => 'Command Center Lanud', 'code' => 'DEMO-AU-01']);
    }

    public function test_project_mode_puts_new_transactions_into_the_active_project(): void
    {
        $this->fakeClaudeToolUse('tambah_transaksi', ['items' => [
            $this->item('pengeluaran', $this->transport, 45_000, 'Grab ke hanggar'),
            $this->item('pemasukan', $this->income, 2_000_000, 'Uang pegangan'),
        ]]);

        Livewire::actingAs($this->user)->test(Chat::class)
            ->call('selectProject', $this->project->id)
            ->assertSet('activeProjectId', $this->project->id)
            ->assertSee('Proyek: Command Center Lanud')
            ->set('message', 'grab ke hanggar 45rb, terus dapat uang pegangan 2jt')
            ->call('sendMessage')
            ->assertHasNoErrors();

        $expense = Transaction::query()->where('amount', 45_000)->sole();
        $this->assertSame($this->project->id, $expense->project_id);
        $this->assertTrue($expense->is_reimbursable);

        $income = Transaction::query()->where('amount', 2_000_000)->sole();
        $this->assertSame($this->project->id, $income->project_id);
        $this->assertFalse($income->is_reimbursable);

        $userMessage = ChatMessage::query()->where('role', ChatRole::User)->sole();
        $this->assertSame(['type' => 'project_mode', 'project_id' => $this->project->id, 'project_name' => 'Command Center Lanud'], $userMessage->attachment);

        Http::assertSent(fn (Request $request): bool => str_contains($request['system'], "Mode proyek aktif: Command Center Lanud (id {$this->project->id})"));
        $this->assertSame($this->project->id, session(Chat::ACTIVE_PROJECT_SESSION_KEY));
    }

    public function test_project_mode_survives_reload_and_can_be_cleared(): void
    {
        $this->actingAs($this->user)->withSession([Chat::ACTIVE_PROJECT_SESSION_KEY => $this->project->id]);

        Livewire::test(Chat::class)
            ->assertSet('activeProjectId', $this->project->id)
            ->assertSee('Proyek: Command Center Lanud')
            ->call('clearProject')
            ->assertSet('activeProjectId', null)
            ->assertDontSee('Proyek: Command Center Lanud');

        $this->assertNull(session(Chat::ACTIVE_PROJECT_SESSION_KEY));
    }

    public function test_receipt_photo_in_project_mode_goes_into_the_active_project(): void
    {
        Storage::fake('local');
        $this->fakeClaudeToolUse('tambah_transaksi', ['items' => [
            $this->item('pengeluaran', $this->transport, 72_000, 'Taksi Bandara'),
        ]]);

        Livewire::actingAs($this->user)->test(Chat::class)
            ->call('selectProject', $this->project->id)
            ->set('photo', UploadedFile::fake()->image('struk.jpg'))
            ->call('sendMessage')
            ->assertSee('Proyek: Command Center Lanud');

        $transaction = Transaction::query()->sole();
        $this->assertSame($this->project->id, $transaction->project_id);
        $this->assertNotNull($transaction->receipt_path);

        $attachment = ChatMessage::query()->where('role', ChatRole::User)->sole()->attachment;
        $this->assertSame('receipt_photo', $attachment['type']);
        $this->assertSame($this->project->id, $attachment['project_id']);
    }

    public function test_personal_flag_keeps_transaction_out_of_the_active_project(): void
    {
        $this->fakeClaudeToolUse('tambah_transaksi', ['items' => [
            [...$this->item('pengeluaran', $this->transport, 30_000, 'Makan siang'), 'pribadi' => true],
            $this->item('pengeluaran', $this->transport, 38_000, 'Tol'),
        ]]);

        Livewire::actingAs($this->user)->test(Chat::class)
            ->call('selectProject', $this->project->id)
            ->set('message', 'makan siang 30rb pribadi, tol 38rb')
            ->call('sendMessage');

        $personal = Transaction::query()->where('amount', 30_000)->sole();
        $this->assertNull($personal->project_id);
        $this->assertFalse($personal->is_reimbursable);
        $this->assertSame($this->project->id, Transaction::query()->where('amount', 38_000)->sole()->project_id);
    }

    public function test_explicit_other_project_wins_over_project_mode(): void
    {
        $cctv = Project::factory()->for($this->user)->create(['name' => 'Integrasi CCTV Hanggar']);
        $this->fakeClaudeToolUse('tambah_transaksi', ['items' => [
            [...$this->item('pengeluaran', $this->transport, 270_000, 'Kabel LAN'), 'project_id' => $cctv->id],
        ]]);

        Livewire::actingAs($this->user)->test(Chat::class)
            ->call('selectProject', $this->project->id)
            ->set('message', 'kabel LAN 270rb buat proyek CCTV')
            ->call('sendMessage');

        $this->assertSame($cctv->id, Transaction::query()->sole()->project_id);
    }

    public function test_prompt_mentions_project_mode_only_when_active(): void
    {
        $builder = app(PromptBuilder::class);

        $this->assertStringContainsString(
            "Mode proyek aktif: Command Center Lanud (id {$this->project->id}). Semua transaksi baru dari pesan ini masuk ke proyek tersebut (pengeluaran otomatis reimburse, pemasukan sebagai uang masuk proyek), KECUALI pengguna menyebut proyek lain atau menandainya 'pribadi'.",
            $builder->build($this->user, $this->project),
        );
        $this->assertStringNotContainsString('Mode proyek aktif:', $builder->build($this->user));
    }

    public function test_cannot_select_project_of_other_user_or_archived_project(): void
    {
        $otherProject = Project::factory()->create();
        $archived = Project::factory()->for($this->user)->archived()->create();

        Livewire::actingAs($this->user)->test(Chat::class)
            ->call('selectProject', $otherProject->id)
            ->assertForbidden();

        Livewire::actingAs($this->user)->test(Chat::class)
            ->call('selectProject', $archived->id)
            ->assertSet('activeProjectId', null)
            ->assertDispatched('toast', type: 'error');

        $this->assertNull(session(Chat::ACTIVE_PROJECT_SESSION_KEY));
    }

    public function test_tampered_session_project_is_ignored(): void
    {
        $otherProject = Project::factory()->create();
        $this->actingAs($this->user)->withSession([Chat::ACTIVE_PROJECT_SESSION_KEY => $otherProject->id]);

        Livewire::test(Chat::class)->assertSet('activeProjectId', null);

        $this->assertNull(session(Chat::ACTIVE_PROJECT_SESSION_KEY));
    }

    public function test_project_archived_after_selection_is_rejected_on_send(): void
    {
        Http::fake();

        $chat = Livewire::actingAs($this->user)->test(Chat::class)->call('selectProject', $this->project->id);
        $this->project->update(['is_active' => false]);

        $chat->set('message', 'grab 45rb')
            ->call('sendMessage')
            ->assertHasErrors('message')
            ->assertSet('activeProjectId', null);

        Http::assertNothingSent();
        $this->assertSame(0, ChatMessage::query()->count());
    }

    public function test_archived_project_in_stored_message_is_not_applied(): void
    {
        $this->project->update(['is_active' => false]);
        $message = $this->user->chatMessages()->create([
            'role' => ChatRole::User,
            'content' => 'grab 45rb',
            'attachment' => ['type' => 'project_mode', 'project_id' => $this->project->id, 'project_name' => $this->project->name],
        ]);

        app(TambahTransaksiFunction::class)->execute($this->user, ['items' => [
            $this->item('pengeluaran', $this->transport, 45_000, 'Grab'),
        ]], $message);

        $this->assertNull(Transaction::query()->sole()->project_id);
    }

    public function test_project_button_without_projects_links_to_reimburse_page(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(Chat::class)
            ->assertSee('Kamu belum punya proyek.')
            ->assertSee(route('reimburse'));
    }

    public function test_quick_tag_sets_project_without_calling_claude(): void
    {
        Http::fake();
        $transaction = $this->recordedExpense();
        Project::factory()->for($this->user)->archived()->create(['name' => 'Proyek Arsip Lama']);

        $chat = Livewire::actingAs($this->user)->test(Chat::class)
            ->assertSee('Masukkan ke proyek:')
            ->assertDontSee('Proyek Arsip Lama')
            ->call('assignProject', $transaction->id, $this->project->id)
            ->assertDispatched('toast', type: 'success')
            ->assertSee('Masuk ke proyek')
            ->assertDontSee('Masukkan ke proyek:');

        $transaction->refresh();
        $this->assertSame($this->project->id, $transaction->project_id);
        $this->assertTrue($transaction->is_reimbursable);

        $chat->call('removeProject', $transaction->id)->assertSee('Masukkan ke proyek:');

        $transaction->refresh();
        $this->assertNull($transaction->project_id);
        $this->assertFalse($transaction->is_reimbursable);

        Http::assertNothingSent();
        $this->assertSame(0, ChatMessage::query()->where('role', ChatRole::User)->count());
    }

    public function test_quick_tag_shows_at_most_four_chips_then_more(): void
    {
        Project::factory()->for($this->user)->count(4)->create();
        $this->recordedExpense();

        Livewire::actingAs($this->user)->test(Chat::class)->assertSeeHtml('Lainnya&hellip;');
    }

    public function test_quick_tag_is_hidden_and_rejected_for_submitted_transaction(): void
    {
        $transaction = $this->recordedExpense();
        $reimbursement = Reimbursement::factory()->for($this->user)->create();
        $transaction->update(['reimbursement_id' => $reimbursement->id, 'is_reimbursable' => true]);

        Livewire::actingAs($this->user)->test(Chat::class)
            ->assertDontSee('Masukkan ke proyek:')
            ->call('assignProject', $transaction->id, $this->project->id)
            ->assertDispatched('toast', type: 'error')
            ->call('removeProject', $transaction->id)
            ->assertDispatched('toast', type: 'error');

        $this->assertNull($transaction->fresh()->project_id);
        $this->assertSame($reimbursement->id, $transaction->fresh()->reimbursement_id);
    }

    public function test_quick_tag_rejects_other_users_transaction_or_project(): void
    {
        $other = User::factory()->create();
        $othersTransaction = Transaction::factory()->for($other)->expense()->create();
        $othersProject = Project::factory()->for($other)->create();
        $transaction = $this->recordedExpense();

        Livewire::actingAs($this->user)->test(Chat::class)
            ->call('assignProject', $othersTransaction->id, $this->project->id)
            ->assertForbidden();

        Livewire::actingAs($this->user)->test(Chat::class)
            ->call('removeProject', $othersTransaction->id)
            ->assertForbidden();

        Livewire::actingAs($this->user)->test(Chat::class)
            ->call('assignProject', $transaction->id, $othersProject->id)
            ->assertForbidden();

        $this->assertNull($othersTransaction->fresh()->project_id);
        $this->assertNull($transaction->fresh()->project_id);
    }

    public function test_quick_tag_rejects_archived_project(): void
    {
        $archived = Project::factory()->for($this->user)->archived()->create();
        $transaction = $this->recordedExpense();

        Livewire::actingAs($this->user)->test(Chat::class)
            ->call('assignProject', $transaction->id, $archived->id)
            ->assertDispatched('toast', type: 'error');

        $this->assertNull($transaction->fresh()->project_id);
    }

    /**
     * @return array<string, mixed>
     */
    private function item(string $type, Category $category, int $amount, string $description): array
    {
        return [
            'type' => $type,
            'category_id' => $category->id,
            'amount' => $amount,
            'description' => $description,
            'transaction_date' => now()->toDateString(),
        ];
    }

    /**
     * An expense recorded from chat, with its "Dicatat" card in the chat history.
     */
    private function recordedExpense(): Transaction
    {
        $transaction = Transaction::factory()->for($this->user)->for($this->transport)->expense()->create([
            'amount' => 45_000,
            'description' => 'Grab ke hanggar',
            'project_id' => null,
            'is_reimbursable' => false,
        ]);

        $this->user->chatMessages()->create([
            'role' => ChatRole::Assistant,
            'content' => 'Tercatat.',
            'attachment' => [
                'type' => 'transaction',
                'action' => 'created',
                'transactions' => [[
                    'id' => $transaction->id,
                    'type' => 'pengeluaran',
                    'amount' => 45_000,
                    'description' => 'Grab ke hanggar',
                    'transaction_date' => $transaction->transaction_date->toDateString(),
                    'category' => ['id' => $this->transport->id, 'name' => 'Transport', 'icon' => null],
                    'is_reimbursable' => false,
                    'project' => null,
                ]],
            ],
        ]);

        return $transaction;
    }
}
