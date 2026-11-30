<?php

namespace Tests\Feature\Admin;

use App\Livewire\Chat;
use App\Livewire\TransactionForm;
use App\Models\Category;
use App\Models\Project;
use App\Models\Transaction;
use App\Models\User;
use App\TransactionType;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class TeamProjectMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_schema_has_role_team_columns_and_member_table(): void
    {
        $this->assertTrue(Schema::hasColumn('users', 'role'));
        $this->assertTrue(Schema::hasColumns('projects', ['is_team', 'created_by']));
        $this->assertTrue(Schema::hasColumns('project_members', ['project_id', 'user_id', 'created_at', 'updated_at']));

        $user = User::factory()->create();
        DB::table('project_members')->insert(['project_id' => Project::factory()->team()->create()->id, 'user_id' => $user->id]);

        $this->expectException(QueryException::class);
        DB::table('project_members')->insert(['project_id' => DB::table('project_members')->value('project_id'), 'user_id' => $user->id]);
    }

    public function test_existing_projects_become_personal_projects_of_their_owner_and_stay_usable(): void
    {
        $owner = User::factory()->create();
        $category = Category::factory()->for($owner)->create(['type' => TransactionType::Pengeluaran]);

        // Baris lama: dibuat seperti sebelum migration (tanpa is_team dan created_by).
        $legacyProjectId = DB::table('projects')->insertGetId([
            'user_id' => $owner->id, 'name' => 'Proyek Lama', 'client' => null, 'code' => 'LAMA-01', 'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $legacyTransaction = Transaction::factory()->for($owner)->for($category)->expense()->create([
            'project_id' => $legacyProjectId, 'amount' => 123_000, 'description' => 'Transaksi lama',
        ]);
        $transactionsBefore = DB::table('transactions')->orderBy('id')->get()->toJson();

        $migration = require database_path('migrations/2026_11_30_150017_add_team_columns_to_projects_table.php');
        $migration->backfillExistingProjects();
        $migration->backfillExistingProjects();

        $legacyProject = Project::query()->findOrFail($legacyProjectId);
        $this->assertFalse($legacyProject->is_team);
        $this->assertSame($owner->id, $legacyProject->created_by);
        $this->assertSame(0, $legacyProject->members()->count());
        $this->assertSame($transactionsBefore, DB::table('transactions')->orderBy('id')->get()->toJson());
        $this->assertSame($legacyProjectId, $legacyTransaction->refresh()->project_id);

        $this->assertTrue(Project::query()->usableBy($owner)->whereKey($legacyProjectId)->exists());
        $this->assertTrue($owner->can('update', $legacyProject));

        $admin = User::factory()->superAdmin()->create();
        $this->assertFalse($admin->can('view', $legacyProject));
        $this->assertFalse($admin->can('view', $legacyTransaction));

        Livewire::actingAs($owner)->test(TransactionForm::class)
            ->call('open')
            ->set('type', 'pengeluaran')
            ->set('categoryId', $category->id)
            ->set('amount', 10_000)
            ->set('projectId', $legacyProjectId)
            ->call('save')
            ->assertHasNoErrors();

        Livewire::actingAs($owner)->test(Chat::class)
            ->call('selectProject', $legacyProjectId)
            ->assertSet('activeProjectId', $legacyProjectId);
    }
}
