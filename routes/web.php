<?php

use App\Http\Controllers\ReceiptPhotoController;
use App\Http\Controllers\ReimbursementExportController;
use App\Http\Controllers\TeamProjectExportController;
use App\Http\Controllers\TransactionExportController;
use App\Livewire\Admin\TeamProjectDetail;
use App\Livewire\Admin\TeamProjects;
use App\Livewire\Budget;
use App\Livewire\Chat;
use App\Livewire\Dashboard;
use App\Livewire\Profile;
use App\Livewire\Reimburse;
use App\Livewire\TransactionHistory;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route(auth()->check() ? 'dashboard' : 'login');
});

Route::livewire('/dashboard', Dashboard::class)
    ->middleware('auth')
    ->name('dashboard');

Route::livewire('/chat', Chat::class)
    ->middleware('auth')
    ->name('chat');

Route::livewire('/budget', Budget::class)
    ->middleware('auth')
    ->name('budget');

Route::livewire('/profil', Profile::class)
    ->middleware('auth')
    ->name('profil');

Route::livewire('/riwayat', TransactionHistory::class)
    ->middleware('auth')
    ->name('riwayat');

Route::livewire('/reimburse', Reimburse::class)
    ->middleware('auth')
    ->name('reimburse');

Route::middleware(['auth', 'throttle:10,1'])->controller(TransactionExportController::class)->group(function (): void {
    Route::get('/riwayat/ekspor', 'csv')->name('riwayat.ekspor');
    Route::get('/riwayat/ekspor-pdf', 'pdf')->name('riwayat.ekspor-pdf');
    Route::get('/riwayat/ekspor-excel', 'excel')->name('riwayat.ekspor-excel');
});

Route::middleware(['auth', 'throttle:10,1'])->controller(ReimbursementExportController::class)->group(function (): void {
    Route::get('/reimburse/ekspor-excel', 'projectExcel')->name('reimburse.ekspor-excel');
    Route::get('/reimburse/{reimbursement}/pdf', 'pdf')->name('reimburse.pdf');
    Route::get('/reimburse/{reimbursement}/excel', 'excel')->name('reimburse.excel');
});

Route::middleware('auth')->controller(ReceiptPhotoController::class)->group(function (): void {
    Route::get('/struk/foto/{chatMessage}', 'chatMessage')->name('struk.foto-chat');
    Route::get('/struk/{transaction}', 'transaction')->name('struk.foto');
});

/*
 * Halaman Admin: hanya super admin (403 untuk pengguna biasa). Read-only terhadap transaksi anggota.
 */
Route::middleware(['auth', 'can:access-admin'])->prefix('admin')->name('admin.')->group(function (): void {
    Route::livewire('/', TeamProjects::class)->name('proyek');
    Route::livewire('/proyek/{project}', TeamProjectDetail::class)->name('proyek.detail');
    Route::get('/proyek/{project}/rekap-excel', [TeamProjectExportController::class, 'excel'])
        ->middleware('throttle:10,1')
        ->name('proyek.rekap-excel');
});

require __DIR__.'/auth.php';
