<?php

namespace Tests\Feature\Reimburse;

use App\Models\Project;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\User;
use App\ReimburseStatus;
use App\SettlementType;
use App\TransactionType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ReimburseDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_expense_with_project_is_automatically_reimbursable(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();

        $transaction = Transaction::factory()->for($user)->expense()->create([
            'project_id' => $project->id,
            'is_reimbursable' => false,
        ]);

        $this->assertTrue($transaction->fresh()->is_reimbursable);
    }

    public function test_income_is_never_reimbursable_but_can_have_project(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();

        $transaction = Transaction::factory()->for($user)->income()->create([
            'project_id' => $project->id,
            'is_reimbursable' => true,
        ]);

        $transaction->refresh();
        $this->assertFalse($transaction->is_reimbursable);
        $this->assertSame($project->id, $transaction->project_id);
    }

    public function test_reimburse_status_is_derived_from_data(): void
    {
        $user = User::factory()->create();
        $transaction = Transaction::factory()->for($user)->reimbursable()->create();

        $this->assertSame(ReimburseStatus::BelumDiajukan, $transaction->reimburseStatus());

        $reimbursement = Reimbursement::factory()->for($user)->create();
        $transaction->update(['reimbursement_id' => $reimbursement->id]);
        $this->assertSame(ReimburseStatus::Diajukan, $transaction->fresh()->reimburseStatus());

        $reimbursement->update(['settled_at' => now(), 'settlement_type' => SettlementType::Reimbursed]);
        $this->assertSame(ReimburseStatus::Selesai, $transaction->fresh()->reimburseStatus());

        $regularExpense = Transaction::factory()->for($user)->create(['type' => TransactionType::Pengeluaran]);
        $this->assertNull($regularExpense->reimburseStatus());
    }

    public function test_next_code_is_sequential_per_user_per_month(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $date = Carbon::create(2026, 11, 15);

        $this->assertSame('RB-202611-001', Reimbursement::nextCodeFor($user, $date));

        Reimbursement::factory()->for($user)->create(['code' => 'RB-202611-001']);
        Reimbursement::factory()->for($user)->create(['code' => 'RB-202610-007']);
        Reimbursement::factory()->for($otherUser)->create(['code' => 'RB-202611-005']);

        $this->assertSame('RB-202611-002', Reimbursement::nextCodeFor($user, $date));
        $this->assertSame('RB-202611-006', Reimbursement::nextCodeFor($otherUser, $date));
    }

    public function test_policies_only_allow_owner(): void
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();
        $project = Project::factory()->for($owner)->create();
        $reimbursement = Reimbursement::factory()->for($owner)->create();

        $this->assertTrue($owner->can('update', $project));
        $this->assertFalse($otherUser->can('view', $project));
        $this->assertTrue($owner->can('view', $reimbursement));
        $this->assertFalse($otherUser->can('update', $reimbursement));
    }

    public function test_deleting_project_nulls_transaction_project(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $transaction = Transaction::factory()->for($user)->income()->create(['project_id' => $project->id]);

        $project->delete();

        $this->assertNull($transaction->fresh()->project_id);
    }
}
