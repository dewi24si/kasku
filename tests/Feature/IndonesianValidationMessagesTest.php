<?php

namespace Tests\Feature;

use App\Livewire\Profile;
use App\Livewire\RecurringTransactions;
use App\Livewire\Reimburse;
use App\Livewire\TransactionForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;
use Tests\TestCase;

class IndonesianValidationMessagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_app_locale_is_indonesian(): void
    {
        $this->assertSame('id', app()->getLocale());
        $this->assertSame('id', config('app.locale'));
    }

    public function test_core_validation_messages_are_indonesian(): void
    {
        $validator = Validator::make(
            ['amount' => 'abc', 'email' => 'bukan-email'],
            ['amount' => ['required', 'integer'], 'categoryId' => ['required'], 'email' => ['email']],
        );

        $errors = $validator->errors();
        $this->assertSame('Jumlah harus berupa bilangan bulat.', $errors->first('amount'));
        $this->assertSame('Kategori wajib diisi.', $errors->first('categoryId'));
        $this->assertSame('Email harus berupa alamat email yang valid.', $errors->first('email'));
    }

    public function test_english_validation_messages_are_not_used(): void
    {
        $validator = Validator::make([], ['amount' => ['required']]);

        $this->assertStringNotContainsString('field is required', $validator->errors()->first('amount'));
    }

    public function test_transaction_form_empty_amount_shows_indonesian_message(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(TransactionForm::class)
            ->call('open')
            ->set('amount', null)
            ->call('save')
            ->assertHasErrors(['amount' => 'required', 'categoryId' => 'required'])
            ->assertSee('Jumlah wajib diisi.')
            ->assertSee('Kategori wajib diisi.')
            ->assertDontSee('The jumlah field is required.');
    }

    public function test_transaction_form_negative_amount_shows_indonesian_message(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(TransactionForm::class)
            ->call('open')
            ->set('amount', 0)
            ->call('save')
            ->assertHasErrors(['amount' => 'min'])
            ->assertSee('Jumlah minimal 1.');
    }

    public function test_recurring_transaction_form_shows_indonesian_messages(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(RecurringTransactions::class)
            ->call('openCreateForm')
            ->set('dayOfMonth', 40)
            ->call('save')
            ->assertHasErrors(['categoryId', 'amount', 'description', 'dayOfMonth'])
            ->assertSee('Pilih kategori.')
            ->assertSee('Jumlah wajib diisi.')
            ->assertSee('Tanggal harus antara 1 dan 31.');
    }

    public function test_category_form_shows_indonesian_messages(): void
    {
        $user = User::factory()->create();

        Livewire::actingAs($user)->test(Profile::class)
            ->call('openCategoryForm')
            ->set('categoryName', '')
            ->call('addCategory')
            ->assertHasErrors(['categoryName' => 'required'])
            ->assertSee('Nama kategori wajib diisi.');
    }

    public function test_profile_form_shows_indonesian_messages(): void
    {
        $user = User::factory()->create();

        $component = Livewire::actingAs($user)->test(Profile::class)
            ->set('name', '')
            ->set('email', 'bukan-email')
            ->call('updateProfile')
            ->assertHasErrors(['name' => 'required', 'email' => 'email']);

        $this->assertSame('Nama wajib diisi.', $component->errors()->first('name'));
        $this->assertSame('Email harus berupa alamat email yang valid.', $component->errors()->first('email'));
    }

    public function test_password_change_shows_indonesian_messages(): void
    {
        $user = User::factory()->create();

        $component = Livewire::actingAs($user)->test(Profile::class)
            ->set('current_password', 'salah-total')
            ->set('password', 'rahasia-baru-123')
            ->set('password_confirmation', 'beda')
            ->call('updatePassword')
            ->assertHasErrors(['current_password', 'password']);

        $this->assertSame('Kata sandi salah.', $component->errors()->first('current_password'));
        $this->assertSame('Konfirmasi kata sandi baru tidak cocok.', $component->errors()->first('password'));
    }

    public function test_project_form_shows_indonesian_messages(): void
    {
        $user = User::factory()->create();

        $component = Livewire::actingAs($user)->test(Reimburse::class)
            ->call('openProjectForm')
            ->set('projectName', '')
            ->call('saveProject')
            ->assertHasErrors(['projectName' => 'required']);

        $this->assertSame('Nama proyek wajib diisi.', $component->errors()->first('projectName'));
    }

    public function test_login_form_shows_indonesian_messages(): void
    {
        $this->post('/login', ['email' => '', 'password' => ''])
            ->assertSessionHasErrors([
                'email' => 'Email wajib diisi.',
                'password' => 'Kata sandi wajib diisi.',
            ]);
    }

    public function test_register_form_shows_indonesian_messages(): void
    {
        $this->post('/register', [
            'name' => '',
            'email' => 'bukan-email',
            'password' => 'rahasia123',
            'password_confirmation' => 'beda',
        ])->assertSessionHasErrors([
            'name' => 'Nama wajib diisi.',
            'email' => 'Email harus berupa alamat email yang valid.',
            'password' => 'Konfirmasi kata sandi tidak cocok.',
        ]);
    }
}
