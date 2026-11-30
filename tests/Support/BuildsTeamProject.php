<?php

namespace Tests\Support;

use App\ChatRole;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Project;
use App\Models\Transaction;
use App\Models\User;
use App\TransactionType;
use Illuminate\Support\Facades\Storage;

/**
 * Satu proyek tim dengan admin, dua anggota, dan data pribadi anggota yang tidak boleh pernah terlihat admin.
 *
 * Andi: KREDIT 2.000.000, DEBET 450.000 (300.000 dengan struk, 150.000 tanpa struk), SISA 1.550.000.
 * Budi: DEBET 500.000, SISA -500.000. Total tim: KREDIT 2.000.000, DEBET 950.000, SISA 1.050.000.
 */
trait BuildsTeamProject
{
    protected User $admin;

    protected User $andi;

    protected User $budi;

    protected Project $teamProject;

    protected Project $andiPersonalProject;

    protected Transaction $andiTeamExpense;

    protected Transaction $andiPersonalExpense;

    protected Transaction $andiPrivateProjectExpense;

    protected Category $andiTransport;

    protected Category $andiIncome;

    protected Category $budiTransport;

    protected function buildTeamProject(): void
    {
        Storage::fake(Transaction::RECEIPT_DISK);

        $this->admin = User::factory()->superAdmin()->create(['name' => 'Admin Kantor']);
        $this->andi = User::factory()->create(['name' => 'Andi Anggota', 'email' => 'andi@contoh.test']);
        $this->budi = User::factory()->create(['name' => 'Budi Anggota', 'email' => 'budi@contoh.test']);

        $this->teamProject = Project::factory()->team($this->admin)->create(['name' => 'Proyek Tim Hanggar', 'client' => 'Klien Contoh', 'code' => 'TIM-01']);
        $this->teamProject->members()->attach([$this->andi->id, $this->budi->id]);

        $this->andiTransport = Category::factory()->for($this->andi)->create(['type' => TransactionType::Pengeluaran, 'name' => 'Transport']);
        $this->andiIncome = Category::factory()->for($this->andi)->create(['type' => TransactionType::Pemasukan, 'name' => 'Lainnya']);
        $this->budiTransport = Category::factory()->for($this->budi)->create(['type' => TransactionType::Pengeluaran, 'name' => 'Transport']);

        Transaction::factory()->for($this->andi)->for($this->andiIncome)->income()->create([
            'project_id' => $this->teamProject->id, 'amount' => 2_000_000, 'description' => 'Uang pegangan tim', 'transaction_date' => '2026-11-02',
        ]);
        $this->andiTeamExpense = Transaction::factory()->for($this->andi)->for($this->andiTransport)->expense()->create([
            'project_id' => $this->teamProject->id, 'amount' => 300_000, 'description' => 'Sewa mobil tim', 'transaction_date' => '2026-11-05',
            'receipt_path' => 'receipts/'.$this->andi->id.'/tim.jpg',
        ]);
        Transaction::factory()->for($this->andi)->for($this->andiTransport)->expense()->create([
            'project_id' => $this->teamProject->id, 'amount' => 150_000, 'description' => 'Parkir tim', 'transaction_date' => '2026-11-06',
        ]);
        Transaction::factory()->for($this->budi)->for($this->budiTransport)->expense()->create([
            'project_id' => $this->teamProject->id, 'amount' => 500_000, 'description' => 'Bensin tim Budi', 'transaction_date' => '2026-11-07',
        ]);

        $this->andiPersonalExpense = Transaction::factory()->for($this->andi)->for($this->andiTransport)->expense()->create([
            'amount' => 77_000, 'description' => 'Jajan rahasia Andi', 'transaction_date' => '2026-11-05',
            'receipt_path' => 'receipts/'.$this->andi->id.'/pribadi.jpg',
        ]);
        $this->andiPersonalProject = Project::factory()->for($this->andi)->create(['name' => 'Proyek Pribadi Andi']);
        $this->andiPrivateProjectExpense = Transaction::factory()->for($this->andi)->for($this->andiTransport)->expense()->create([
            'project_id' => $this->andiPersonalProject->id, 'amount' => 88_000, 'description' => 'Belanja proyek pribadi rahasia', 'transaction_date' => '2026-11-05',
            'receipt_path' => 'receipts/'.$this->andi->id.'/proyek-pribadi.jpg',
        ]);

        Budget::factory()->for($this->andi)->for($this->andiTransport)->create(['amount' => 987_654, 'period' => '2026-11']);
        $this->andi->chatMessages()->create(['role' => ChatRole::User, 'content' => 'Pesan chat rahasia Andi']);

        foreach (['tim.jpg', 'pribadi.jpg', 'proyek-pribadi.jpg'] as $file) {
            Storage::disk(Transaction::RECEIPT_DISK)->put('receipts/'.$this->andi->id.'/'.$file, 'foto-'.$file);
        }
    }
}
