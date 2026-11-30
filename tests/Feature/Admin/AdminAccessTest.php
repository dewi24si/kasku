<?php

namespace Tests\Feature\Admin;

use App\Livewire\Profile;
use App\Models\Project;
use App\Models\User;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_regular_user_gets_403_on_every_admin_page(): void
    {
        $user = User::factory()->create();
        $teamProject = Project::factory()->team()->create();
        $teamProject->members()->attach($user->id);

        $this->actingAs($user)->get(route('admin.proyek'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.proyek.detail', $teamProject))->assertForbidden();
        $this->actingAs($user)->get(route('admin.proyek.rekap-excel', $teamProject))->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.proyek'))->assertRedirect(route('login'));
    }

    public function test_super_admin_can_open_admin_page_and_sees_admin_menu(): void
    {
        $admin = User::factory()->superAdmin()->create();
        Project::factory()->team($admin)->create(['name' => 'Proyek Tim Satu']);
        Project::factory()->create(['name' => 'Proyek Pribadi Orang Lain']);

        $this->actingAs($admin)->get(route('admin.proyek'))
            ->assertOk()
            ->assertSee('Proyek Tim Satu')
            ->assertDontSee('Proyek Pribadi Orang Lain')
            ->assertSee(route('admin.proyek'), false);

        Livewire::actingAs($admin)->test(Profile::class)->assertSee('Halaman Admin');
    }

    public function test_regular_user_does_not_see_admin_menu_or_profile_link(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertDontSee(route('admin.proyek'), false);
        Livewire::actingAs($user)->test(Profile::class)->assertDontSee('Halaman Admin');
    }

    public function test_role_cannot_be_set_through_registration_or_mass_assignment(): void
    {
        $this->post(route('register'), [
            'name' => 'Penyusup',
            'email' => 'penyusup@contoh.test',
            'password' => 'password-rahasia-123',
            'password_confirmation' => 'password-rahasia-123',
            'role' => 'super_admin',
        ]);

        $registered = User::query()->where('email', 'penyusup@contoh.test')->first();
        $this->assertNotNull($registered);
        $this->assertSame(UserRole::User, $registered->role);
        $this->assertFalse($registered->isSuperAdmin());

        $user = User::factory()->create();
        $user->update(['role' => 'super_admin']);
        $this->assertFalse($user->refresh()->isSuperAdmin());
    }

    public function test_regular_user_cannot_create_team_project(): void
    {
        $user = User::factory()->create();

        $this->assertFalse($user->can('createTeam', Project::class));
    }
}
