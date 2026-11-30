<?php

namespace App\Livewire;

use App\Models\Project;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Services\Format\Rupiah;
use App\Services\Reimburse\ReimbursementManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('components.layouts.app')]
#[Title('Reimburse - Kasku')]
class Reimburse extends Component
{
    /**
     * Nilai filter "Tanpa proyek" di daftar belum diajukan.
     */
    public const FILTER_WITHOUT_PROJECT = 'tanpa';

    public bool $showProjectForm = false;

    public ?int $editingProjectId = null;

    public string $projectName = '';

    public string $projectClient = '';

    public string $projectCode = '';

    /**
     * Filter daftar belum diajukan: '' = semua proyek, 'tanpa' = tanpa proyek, atau ID proyek.
     */
    #[Url(as: 'proyek', except: '')]
    public string $projectFilter = '';

    /**
     * @var list<int|string>
     */
    public array $selectedTransactionIds = [];

    public ?int $createdReimbursementId = null;

    public bool $showExportForm = false;

    public string $exportProjectId = '';

    public string $exportStartDate = '';

    public string $exportEndDate = '';

    /**
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        return Project::query()
            ->where('user_id', auth()->id())
            ->withCount('transactions')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();
    }

    /**
     * Pengeluaran reimburse yang belum diajukan, sesuai filter proyek.
     *
     * @return Collection<int, Transaction>
     */
    #[Computed]
    public function unsubmittedTransactions(): Collection
    {
        return Transaction::query()
            ->where('user_id', auth()->id())
            ->unsubmittedReimbursable()
            ->when($this->projectFilter === self::FILTER_WITHOUT_PROJECT, fn ($query) => $query->whereNull('project_id'))
            ->when(ctype_digit($this->projectFilter), fn ($query) => $query->where('project_id', (int) $this->projectFilter))
            ->with(['category', 'project'])
            ->orderBy('transaction_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Daftar belum diajukan dikelompokkan per proyek (tanpa proyek di akhir), beserta subtotalnya.
     *
     * @return Collection<int, array{project: Project|null, transactions: Collection<int, Transaction>, subtotal: int}>
     */
    #[Computed]
    public function unsubmittedGroups(): Collection
    {
        return $this->unsubmittedTransactions
            ->groupBy(fn (Transaction $transaction): string => (string) ($transaction->project_id ?? ''))
            ->map(fn (Collection $transactions): array => [
                'project' => $transactions->first()->project,
                'transactions' => $transactions->values(),
                'subtotal' => (int) $transactions->sum('amount'),
            ])
            ->sortBy(fn (array $group): string => $group['project'] === null ? "\u{FFFF}" : mb_strtolower($group['project']->name))
            ->values();
    }

    /**
     * @return array{total: int, count: int}
     */
    #[Computed]
    public function unsubmittedSummary(): array
    {
        $query = Transaction::query()->where('user_id', auth()->id())->unsubmittedReimbursable();

        return ['total' => (int) (clone $query)->sum('amount'), 'count' => $query->count()];
    }

    /**
     * Total dan jumlah transaksi yang sedang dicentang (hanya yang masih belum diajukan).
     *
     * @return array{total: int, count: int}
     */
    #[Computed]
    public function selectedSummary(): array
    {
        $selected = $this->unsubmittedTransactions->whereIn('id', $this->selectedIds());

        return ['total' => (int) $selected->sum('amount'), 'count' => $selected->count()];
    }

    /**
     * @return Collection<int, Reimbursement>
     */
    #[Computed]
    public function reimbursements(): Collection
    {
        return Reimbursement::query()
            ->where('user_id', auth()->id())
            ->with(['transactions.project'])
            ->latest('submitted_at')
            ->latest('id')
            ->get();
    }

    #[Computed]
    public function createdReimbursement(): ?Reimbursement
    {
        if ($this->createdReimbursementId === null) {
            return null;
        }

        return Reimbursement::query()->where('user_id', auth()->id())->find($this->createdReimbursementId);
    }

    public function updatedProjectFilter(): void
    {
        $this->selectedTransactionIds = [];
        $this->refreshLists();
    }

    public function updatedSelectedTransactionIds(): void
    {
        unset($this->selectedSummary);
    }

    /**
     * Centang semua transaksi di filter yang sedang aktif, atau kosongkan kalau semuanya sudah tercentang.
     */
    public function toggleSelectAll(): void
    {
        $visibleIds = $this->unsubmittedTransactions->modelKeys();
        $allSelected = $visibleIds !== [] && array_diff($visibleIds, $this->selectedIds()) === [];

        $this->selectedTransactionIds = $allSelected ? [] : array_map('strval', $visibleIds);
        unset($this->selectedSummary);
    }

    public function createReport(ReimbursementManager $manager): void
    {
        $this->authorize('create', Reimbursement::class);

        $visibleSelected = array_values(array_intersect($this->selectedIds(), $this->unsubmittedTransactions->modelKeys()));

        try {
            $reimbursement = $manager->submit(auth()->user(), $visibleSelected);
        } catch (InvalidArgumentException $exception) {
            $this->dispatch('toast', message: $exception->getMessage(), type: 'error');

            return;
        }

        $this->selectedTransactionIds = [];
        $this->createdReimbursementId = $reimbursement->id;
        $this->refreshLists();

        $this->dispatch('toast', message: "Laporan {$reimbursement->code} dibuat. Unduh PDF atau Excel untuk diserahkan ke kantor.", type: 'success');
    }

    public function dismissCreatedReport(): void
    {
        $this->createdReimbursementId = null;
    }

    public function cancelReimbursement(int $reimbursementId, ReimbursementManager $manager): void
    {
        $reimbursement = $this->findOwnedReimbursement($reimbursementId);
        $this->authorize('update', $reimbursement);

        try {
            $manager->cancel($reimbursement);
        } catch (InvalidArgumentException $exception) {
            $this->dispatch('toast', message: $exception->getMessage(), type: 'error');

            return;
        }

        if ($this->createdReimbursementId === $reimbursementId) {
            $this->createdReimbursementId = null;
        }

        $this->refreshLists();
        $this->dispatch('toast', message: "Pengajuan {$reimbursement->code} dibatalkan. Transaksinya kembali ke daftar belum diajukan.", type: 'success');
    }

    public function markReimbursed(int $reimbursementId, ReimbursementManager $manager): void
    {
        $reimbursement = $this->findOwnedReimbursement($reimbursementId);
        $this->authorize('update', $reimbursement);

        try {
            $incomes = $manager->markReimbursed($reimbursement);
        } catch (InvalidArgumentException $exception) {
            $this->dispatch('toast', message: $exception->getMessage(), type: 'error');

            return;
        }

        $this->refreshLists();
        $this->dispatch('transaction-saved');
        $this->dispatch('toast', message: "Pengajuan {$reimbursement->code} sudah diganti. Pemasukan ".Rupiah::format((int) $incomes->sum('amount')).' dicatat'.($incomes->count() > 1 ? " ({$incomes->count()} proyek)." : '.'), type: 'success');
    }

    public function unmarkReimbursed(int $reimbursementId, ReimbursementManager $manager): void
    {
        $reimbursement = $this->findOwnedReimbursement($reimbursementId);
        $this->authorize('update', $reimbursement);

        if (! $reimbursement->isReimbursed()) {
            return;
        }

        $manager->unmarkReimbursed($reimbursement);

        $this->refreshLists();
        $this->dispatch('transaction-saved');
        $this->dispatch('toast', message: "Status sudah diganti {$reimbursement->code} dibatalkan. Semua pemasukan penggantiannya dihapus.", type: 'success');
    }

    public function openProjectForm(?int $projectId = null): void
    {
        $this->resetValidation();

        if ($projectId === null) {
            $this->authorize('create', Project::class);
            $this->editingProjectId = null;
            $this->projectName = '';
            $this->projectClient = '';
            $this->projectCode = '';
        } else {
            $project = $this->findOwnedProject($projectId);
            $this->authorize('update', $project);
            $this->editingProjectId = $project->id;
            $this->projectName = $project->name;
            $this->projectClient = $project->client ?? '';
            $this->projectCode = $project->code ?? '';
        }

        $this->showProjectForm = true;
    }

    public function closeProjectForm(): void
    {
        $this->showProjectForm = false;
    }

    public function saveProject(): void
    {
        $project = $this->editingProjectId ? $this->findOwnedProject($this->editingProjectId) : null;
        $this->authorize($project ? 'update' : 'create', $project ?? Project::class);

        $validated = $this->validate([
            'projectName' => [
                'required', 'string', 'max:100',
                Rule::unique('projects', 'name')->where('user_id', auth()->id())->ignore($project?->id),
            ],
            'projectClient' => ['nullable', 'string', 'max:100'],
            'projectCode' => ['nullable', 'string', 'max:50'],
        ], [
            'projectName.unique' => 'Kamu sudah punya proyek dengan nama ini.',
        ], [
            'projectName' => 'nama proyek',
            'projectClient' => 'client',
            'projectCode' => 'kode proyek',
        ]);

        $attributes = [
            'name' => trim($validated['projectName']),
            'client' => filled($validated['projectClient']) ? trim($validated['projectClient']) : null,
            'code' => filled($validated['projectCode']) ? trim($validated['projectCode']) : null,
        ];

        if ($project) {
            $project->update($attributes);
        } else {
            Project::query()->create([...$attributes, 'user_id' => auth()->id()]);
        }

        $this->showProjectForm = false;
        $this->refreshLists();
        $this->dispatch('toast', message: $project ? 'Proyek diperbarui.' : 'Proyek ditambahkan.', type: 'success');
    }

    public function toggleArchiveProject(int $projectId): void
    {
        $project = $this->findOwnedProject($projectId);
        $this->authorize('update', $project);

        $project->update(['is_active' => ! $project->is_active]);

        unset($this->projects);
        $this->dispatch('toast', message: $project->is_active
            ? "Proyek {$project->name} diaktifkan lagi."
            : "Proyek {$project->name} diarsipkan. Proyek ini tidak muncul lagi di pilihan transaksi baru.", type: 'success');
    }

    public function deleteProject(int $projectId): void
    {
        $project = $this->findOwnedProject($projectId);
        $this->authorize('delete', $project);

        if ($project->transactions()->exists()) {
            $this->dispatch('toast', message: "Proyek {$project->name} sudah dipakai transaksi, jadi tidak bisa dihapus. Arsipkan saja supaya tidak muncul di pilihan transaksi baru.", type: 'error');

            return;
        }

        $project->delete();

        if ($this->projectFilter === (string) $projectId) {
            $this->projectFilter = '';
        }

        $this->refreshLists();
        $this->dispatch('toast', message: 'Proyek dihapus.', type: 'success');
    }

    public function openExportForm(): void
    {
        $this->resetValidation();
        $this->exportProjectId = ctype_digit($this->projectFilter) ? $this->projectFilter : '';
        $this->exportStartDate = Carbon::today()->startOfMonth()->toDateString();
        $this->exportEndDate = Carbon::today()->toDateString();
        $this->showExportForm = true;
    }

    public function closeExportForm(): void
    {
        $this->showExportForm = false;
    }

    #[On('transaction-saved')]
    public function refreshLists(): void
    {
        unset($this->projects, $this->unsubmittedTransactions, $this->unsubmittedGroups, $this->unsubmittedSummary, $this->selectedSummary, $this->reimbursements, $this->createdReimbursement);
    }

    /**
     * @return list<int>
     */
    private function selectedIds(): array
    {
        return array_values(array_map('intval', array_filter($this->selectedTransactionIds, fn (mixed $id): bool => ctype_digit((string) $id))));
    }

    private function findOwnedProject(int $projectId): Project
    {
        return Project::query()->where('user_id', auth()->id())->findOrFail($projectId);
    }

    private function findOwnedReimbursement(int $reimbursementId): Reimbursement
    {
        return Reimbursement::query()->where('user_id', auth()->id())->findOrFail($reimbursementId);
    }

    public function render(): View
    {
        return view('livewire.reimburse');
    }
}
