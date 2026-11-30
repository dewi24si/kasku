<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_jadikan_admin_asks_for_confirmation_then_promotes(): void
    {
        $user = User::factory()->create(['name' => 'Sari Manajer', 'email' => 'sari@contoh.test']);

        $this->artisan('kasku:jadikan-admin', ['email' => 'sari@contoh.test'])
            ->expectsConfirmation('Jadikan akun ini Super Admin?', 'yes')
            ->expectsOutputToContain('Sari Manajer sekarang Super Admin.')
            ->assertSuccessful();

        $this->assertSame(UserRole::SuperAdmin, $user->refresh()->role);
    }

    public function test_jadikan_admin_does_nothing_when_confirmation_is_declined(): void
    {
        $user = User::factory()->create(['email' => 'sari@contoh.test']);

        $this->artisan('kasku:jadikan-admin', ['email' => 'sari@contoh.test'])
            ->expectsConfirmation('Jadikan akun ini Super Admin?', 'no')
            ->expectsOutputToContain('Dibatalkan')
            ->assertFailed();

        $this->assertFalse($user->refresh()->isSuperAdmin());
    }

    public function test_jadikan_admin_reports_unknown_email(): void
    {
        $this->artisan('kasku:jadikan-admin', ['email' => 'tidak-ada@contoh.test'])
            ->expectsOutputToContain('Akun dengan email tidak-ada@contoh.test tidak ditemukan.')
            ->assertFailed();
    }

    public function test_jadikan_admin_is_idempotent_for_existing_admin(): void
    {
        User::factory()->superAdmin()->create(['email' => 'admin@contoh.test']);

        $this->artisan('kasku:jadikan-admin', ['email' => 'admin@contoh.test'])
            ->expectsOutputToContain('sudah menjadi Super Admin')
            ->assertSuccessful();
    }

    public function test_cabut_admin_asks_for_confirmation_then_demotes(): void
    {
        $admin = User::factory()->superAdmin()->create(['name' => 'Sari Manajer', 'email' => 'sari@contoh.test']);

        $this->artisan('kasku:cabut-admin', ['email' => 'sari@contoh.test'])
            ->expectsConfirmation('Cabut peran Super Admin dari akun ini?', 'yes')
            ->expectsOutputToContain('Peran Super Admin Sari Manajer sudah dicabut.')
            ->assertSuccessful();

        $this->assertSame(UserRole::User, $admin->refresh()->role);
        $this->actingAs($admin)->get(route('admin.proyek'))->assertForbidden();
    }

    public function test_cabut_admin_declined_or_not_admin(): void
    {
        $admin = User::factory()->superAdmin()->create(['email' => 'sari@contoh.test']);
        User::factory()->create(['email' => 'biasa@contoh.test']);

        $this->artisan('kasku:cabut-admin', ['email' => 'sari@contoh.test'])
            ->expectsConfirmation('Cabut peran Super Admin dari akun ini?', 'no')
            ->assertFailed();
        $this->assertTrue($admin->refresh()->isSuperAdmin());

        $this->artisan('kasku:cabut-admin', ['email' => 'biasa@contoh.test'])
            ->expectsOutputToContain('bukan Super Admin')
            ->assertSuccessful();

        $this->artisan('kasku:cabut-admin', ['email' => 'tidak-ada@contoh.test'])
            ->expectsOutputToContain('tidak ditemukan')
            ->assertFailed();
    }

    public function test_force_option_skips_confirmation(): void
    {
        $user = User::factory()->create(['email' => 'sari@contoh.test']);

        $this->artisan('kasku:jadikan-admin', ['email' => 'sari@contoh.test', '--force' => true])->assertSuccessful();
        $this->assertTrue($user->refresh()->isSuperAdmin());
    }
}
