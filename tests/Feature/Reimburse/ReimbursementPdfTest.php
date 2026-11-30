<?php

namespace Tests\Feature\Reimburse;

use App\Models\Category;
use App\Models\Project;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use App\Services\Reimburse\ReimbursementManager;
use App\TransactionType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

class ReimbursementPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_download_pdf(): void
    {
        $reimbursement = Reimbursement::factory()->create();

        $this->get(route('reimburse.pdf', $reimbursement))->assertRedirect(route('login'));
    }

    public function test_other_user_cannot_download_pdf(): void
    {
        $reimbursement = Reimbursement::factory()->create();

        $this->actingAs(User::factory()->create())
            ->get(route('reimburse.pdf', $reimbursement))
            ->assertForbidden();
    }

    public function test_owner_downloads_pdf(): void
    {
        [$user, $reimbursement] = $this->reimbursementWithTwoProjects();

        $response = $this->actingAs($user)->get(route('reimburse.pdf', $reimbursement));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');
        $this->assertStringContainsString('Kasku-Reimburse-RB-202611-001-2026-11.pdf', $response->headers->get('content-disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_pdf_groups_per_project_with_subtotals_and_terbilang(): void
    {
        [$user, $reimbursement] = $this->reimbursementWithTwoProjects();
        $html = $this->renderedHtml($user, $reimbursement);

        $this->assertStringContainsString('LAPORAN REIMBURSE', $html);
        $this->assertStringContainsString('RB-202611-001', $html);
        $this->assertStringContainsString('Pengguna Contoh', $html);
        $this->assertStringContainsString('Staf IT', $html);
        $this->assertStringContainsString('PT Maju Bersama', $html);
        $this->assertStringContainsString('<th>PROYEK</th>', $html);
        $this->assertStringContainsString('Subtotal BPBD', $html);
        $this->assertStringContainsString('Rp75.000', $html);
        $this->assertStringContainsString('Subtotal Dinas PU', $html);
        $this->assertStringContainsString('Rp12.500', $html);
        $this->assertStringContainsString('Rp87.500', $html);
        $this->assertStringContainsString('Delapan puluh tujuh ribu lima ratus rupiah', $html);
        $this->assertStringContainsString('Diajukan oleh', $html);
        $this->assertStringContainsString('Disetujui oleh', $html);
        $this->assertStringContainsString('Bapak Pembimbing', $html);
        $this->assertStringNotContainsString($user->email, $html);
        $this->assertLessThan(strpos($html, 'Subtotal Dinas PU'), strpos($html, 'Subtotal BPBD'));
    }

    public function test_cancelled_reimbursement_pdf_is_downloadable_with_cancelled_mark(): void
    {
        [$user, $reimbursement] = $this->reimbursementWithTwoProjects();
        app(ReimbursementManager::class)->cancel($reimbursement);

        $response = $this->actingAs($user)->get(route('reimburse.pdf', $reimbursement));
        $response->assertOk();
        $this->assertStringContainsString('Kasku-Reimburse-RB-202611-001-2026-11-DIBATALKAN.pdf', $response->headers->get('content-disposition'));

        $html = $this->renderedHtml($user, $reimbursement);
        $this->assertStringContainsString('<div class="cancelled-stamp">DIBATALKAN</div>', $html);
        $this->assertStringContainsString('Pengajuan ini DIBATALKAN pada 20 November 2026', $html);
        $this->assertStringContainsString('Subtotal BPBD', $html);
        $this->assertStringContainsString('Rp87.500', $html);
        $this->assertStringContainsString('Delapan puluh tujuh ribu lima ratus rupiah', $html);

        $this->actingAs(User::factory()->create())->get(route('reimburse.pdf', $reimbursement))->assertForbidden();
    }

    public function test_active_reimbursement_pdf_has_no_cancelled_mark(): void
    {
        [$user, $reimbursement] = $this->reimbursementWithTwoProjects();

        $this->assertStringNotContainsString('cancelled-stamp">DIBATALKAN', $this->renderedHtml($user, $reimbursement));
    }

    public function test_single_project_shows_project_in_header_without_project_column(): void
    {
        $user = User::factory()->create(['supervisor_name' => null]);
        $project = Project::factory()->for($user)->create(['name' => 'BPBD', 'client' => 'BPBD Riau', 'code' => 'PRJ-07']);
        $reimbursement = Reimbursement::factory()->for($user)->create();
        Transaction::factory()->for($user)->reimbursable()->create(['reimbursement_id' => $reimbursement->id, 'project_id' => $project->id, 'amount' => 45000]);

        $html = $this->renderedHtml($user, $reimbursement);

        $this->assertStringContainsString('BPBD Riau · PRJ-07', $html);
        $this->assertStringNotContainsString('<th>PROYEK</th>', $html);
        $this->assertStringNotContainsString('Subtotal', $html);
        $this->assertStringContainsString('signature-blank', $html);
        $this->assertStringContainsString('Empat puluh lima ribu rupiah', $html);
    }

    public function test_receipt_photo_is_attached_from_private_disk_with_items(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $path = UploadedFile::fake()->image('struk.jpg', 600, 900)->store("receipts/{$user->id}", 'local');
        $reimbursement = Reimbursement::factory()->for($user)->create();
        $transaction = Transaction::factory()->for($user)->reimbursable()->create([
            'reimbursement_id' => $reimbursement->id,
            'receipt_path' => $path,
            'description' => 'ATK rapat',
        ]);
        TransactionItem::factory()->for($transaction)->create(['name' => 'Spidol whiteboard', 'subtotal' => 24000]);
        Transaction::factory()->for($user)->reimbursable()->create(['reimbursement_id' => $reimbursement->id, 'receipt_path' => null]);

        $html = $this->renderedHtml($user, $reimbursement);

        $this->assertSame(1, substr_count($html, 'class="attachment"'));
        $this->assertStringContainsString('src="data:image/jpeg;base64,', $html);
        $this->assertStringNotContainsString(route('struk.foto', $transaction), $html);
        $this->assertStringContainsString('Spidol whiteboard', $html);

        $this->actingAs($user)->get(route('reimburse.pdf', $reimbursement))->assertOk();
    }

    public function test_missing_receipt_file_is_skipped(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $reimbursement = Reimbursement::factory()->for($user)->create();
        Transaction::factory()->for($user)->reimbursable()->create(['reimbursement_id' => $reimbursement->id, 'receipt_path' => 'receipts/hilang.jpg']);

        $this->assertStringNotContainsString('class="attachment"', $this->renderedHtml($user, $reimbursement));
    }

    /**
     * @return array{0: User, 1: Reimbursement}
     */
    private function reimbursementWithTwoProjects(): array
    {
        $this->travelTo('2026-11-20 09:00:00');
        $user = User::factory()->create([
            'name' => 'Pengguna Contoh',
            'position' => 'Staf IT',
            'company_name' => 'PT Maju Bersama',
            'supervisor_name' => 'Bapak Pembimbing',
        ]);
        $category = Category::factory()->for($user)->create(['type' => TransactionType::Pengeluaran, 'name' => 'Transport']);
        $bpbd = Project::factory()->for($user)->create(['name' => 'BPBD']);
        $dinas = Project::factory()->for($user)->create(['name' => 'Dinas PU']);
        $reimbursement = Reimbursement::factory()->for($user)->create(['code' => 'RB-202611-001', 'submitted_at' => now()]);

        foreach ([[$bpbd, 45000], [$bpbd, 30000], [$dinas, 12500]] as [$project, $amount]) {
            Transaction::factory()->for($user)->for($category)->reimbursable()->create([
                'reimbursement_id' => $reimbursement->id,
                'project_id' => $project->id,
                'amount' => $amount,
            ]);
        }

        Transaction::factory()->for($user)->reimbursable()->create(['project_id' => $bpbd->id, 'amount' => 99000]);

        return [$user, $reimbursement];
    }

    private function renderedHtml(User $user, Reimbursement $reimbursement): string
    {
        $captured = null;

        View::composer('exports.reimbursement-pdf', function ($view) use (&$captured): void {
            $captured = $view->getData();
        });

        $this->actingAs($user)->get(route('reimburse.pdf', $reimbursement))->assertOk();

        return view('exports.reimbursement-pdf', $captured)->render();
    }
}
