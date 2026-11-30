<?php

namespace App\Livewire;

use App\Models\Project;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Services\Format\Rupiah;
use App\Services\Reimburse\ReimbursementManager;
use App\SettlementType;
use App\TransactionType;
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

    public ?int $settlingReimbursementId = null;

    public string $settlementChoice = '';

    /**
     * Pemberitahuan privasi proyek tim, ditampilkan sekali saat pertama kali membuka Reimburse sebagai anggota proyek tim.
     */
    public bool $showTeamNotice = false;

    public function mount(): void
    {
        $user = auth()->user();

        if ($user->team_notice_seen_at === null && $user->teamProjects()->exists()) {
            $this->showTeamNotice = true;
            $user->forceFill(['team_notice_seen_at' => now()])->save();
        }
    }

    public function dismissTeamNotice(): void
    {
        $this->showTeamNotice = false;
    }

    /**
     * Semua proyek yang bisa dibaca user (untuk filter dan ekspor): proyek pribadi, proyek tim tempat dia jadi anggota,
     * dan proyek tim yang pernah dia pakai sebelum dikeluarkan.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        return Project::query()
            ->visibleTo(auth()->user())
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();
    }

    /**
     * Proyek pribadi milik user, bisa dikelola sendiri.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function personalProjects(): Collection
    {
        return Project::query()
            ->personalOf(auth()->user())
            ->withCount('transactions')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();
    }

    /**
     * Proyek tim dari admin tempat user jadi anggota. Tidak bisa diubah; jumlah transaksi hanya milik user sendiri.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function teamProjects(): Collection
    {
        return auth()->user()->teamProjects()
            ->withCount(['transactions' => fn ($query) => $query->where('user_id', auth()->id())])
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();
    }

    /**
     * Calon baris laporan yang belum diajukan (pengeluaran reimburse = DEBET, pemasukan proyek = KREDIT), sesuai filter.
     *
     * @return Collection<int, Transaction>
     */
    #[Computed]
    public function unsubmittedTransactions(): Collection
    {
        return Transaction::query()
            ->where('user_id', auth()->id())
            ->unsubmittedReportItems()
            ->when($this->projectFilter === self::FILTER_WITHOUT_PROJECT, fn ($query) => $query->whereNull('project_id'))
            ->when(ctype_digit($this->projectFilter), fn ($query) => $query->where('project_id', (int) $this->projectFilter))
            ->with(['category', 'project'])
            ->orderBy('transaction_date')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Daftar belum diajukan per proyek (tanpa proyek di akhir) dengan Debet, Kredit, sisa periode sebelumnya, dan Sisa.
     *
     * @return Collection<int, array{project: Project|null, transactions: Collection<int, Transaction>, debit: int, credit: int, carried: int, carried_code: string|null, balance: int}>
     */
    #[Computed]
    public function unsubmittedGroups(): Collection
    {
        return $this->unsubmittedTransactions
            ->groupBy(fn (Transaction $transaction): string => (string) ($transaction->project_id ?? ''))
            ->map(function (Collection $transactions): array {
                $project = $transactions->first()->project;
                $carriedFrom = Reimbursement::pendingCarryFor(auth()->user(), $project?->id);
                $carried = $carriedFrom?->balance() ?? 0;
                $debit = (int) $transactions->where('type', TransactionType::Pengeluaran)->sum('amount');
                $credit = (int) $transactions->where('type', TransactionType::Pemasukan)->sum('amount');

                return [
                    'project' => $project,
                    'transactions' => $transactions->values(),
                    'debit' => $debit,
                    'credit' => $credit,
                    'carried' => $carried,
                    'carried_code' => $carriedFrom?->code,
                    'balance' => $carried + $credit - $debit,
                ];
            })
            ->sortBy(fn (array $group): string => $group['project'] === null ? "\u{FFFF}" : mb_strtolower($group['project']->name))
            ->values();
    }

    /**
     * Total pengeluaran (DEBET) yang belum diajukan dan jumlah baris belum diajukan, tanpa filter.
     *
     * @return array{total: int, count: int, credit_count: int}
     */
    #[Computed]
    public function unsubmittedSummary(): array
    {
        $rows = Transaction::query()->where('user_id', auth()->id())->unsubmittedReportItems()->get(['id', 'type', 'amount']);
        $expenses = $rows->where('type', TransactionType::Pengeluaran);

        return ['total' => (int) $expenses->sum('amount'), 'count' => $expenses->count(), 'credit_count' => $rows->count() - $expenses->count()];
    }

    /**
     * Ringkasan baris yang dicentang. mixed = true kalau berasal dari lebih dari satu proyek.
     *
     * @return array{count: int, debit: int, credit: int, mixed: bool}
     */
    #[Computed]
    public function selectedSummary(): array
    {
        $selected = $this->unsubmittedTransactions->whereIn('id', $this->selectedIds());

        return [
            'count' => $selected->count(),
            'debit' => (int) $selected->where('type', TransactionType::Pengeluaran)->sum('amount'),
            'credit' => (int) $selected->where('type', TransactionType::Pemasukan)->sum('amount'),
            'mixed' => $selected->pluck('project_id')->unique()->count() > 1,
        ];
    }

    /**
     * @return Collection<int, Reimbursement>
     */
    #[Computed]
    public function reimbursements(): Collection
    {
        return Reimbursement::query()
            ->where('user_id', auth()->id())
            ->with(['items.project', 'items.category', 'project', 'carriedFrom'])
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

    /**
     * Pengajuan yang sedang dibuka di dialog "Selesaikan", beserta SISA dan pilihan penyelesaiannya.
     *
     * @return array{reimbursement: Reimbursement, balance: int, options: list<SettlementType>}|null
     */
    #[Computed]
    public function settlement(): ?array
    {
        if ($this->settlingReimbursementId === null) {
            return null;
        }

        $reimbursement = Reimbursement::query()->where('user_id', auth()->id())->find($this->settlingReimbursementId);

        if ($reimbursement === null) {
            return null;
        }

        $balance = $reimbursement->balance();

        return ['reimbursement' => $reimbursement, 'balance' => $balance, 'options' => SettlementType::optionsFor($balance)];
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

    public function openSettlement(int $reimbursementId): void
    {
        $reimbursement = $this->findOwnedReimbursement($reimbursementId);
        $this->authorize('update', $reimbursement);

        if ($reimbursement->isSettled() || $reimbursement->isCancelled()) {
            $this->dispatch('toast', message: "Pengajuan {$reimbursement->code} tidak bisa diselesaikan lagi.", type: 'error');

            return;
        }

        $this->settlingReimbursementId = $reimbursement->id;
        $this->settlementChoice = SettlementType::optionsFor($reimbursement->balance())[0]->value;
        unset($this->settlement);
    }

    public function closeSettlement(): void
    {
        $this->settlingReimbursementId = null;
        $this->settlementChoice = '';
    }

    public function settle(ReimbursementManager $manager): void
    {
        $reimbursement = $this->findOwnedReimbursement((int) $this->settlingReimbursementId);
        $this->authorize('update', $reimbursement);

        $type = SettlementType::tryFrom($this->settlementChoice);

        if ($type === null) {
            $this->dispatch('toast', message: 'Pilih cara penyelesaian dulu.', type: 'error');

            return;
        }

        try {
            $created = $manager->settle($reimbursement, $type);
        } catch (InvalidArgumentException $exception) {
            $this->dispatch('toast', message: $exception->getMessage(), type: 'error');

            return;
        }

        $this->closeSettlement();
        $this->refreshLists();
        $this->dispatch('transaction-saved');

        $amount = Rupiah::format((int) $created->sum('amount'));
        $this->dispatch('toast', message: match ($type) {
            SettlementType::Reimbursed => "Laporan {$reimbursement->code} selesai. Penggantian kekurangan {$amount} dicatat sebagai pemasukan.",
            SettlementType::Returned => "Laporan {$reimbursement->code} selesai. Pengembalian sisa {$amount} dicatat sebagai pengeluaran.",
            SettlementType::CarriedForward => "Laporan {$reimbursement->code} selesai. Sisanya akan menjadi baris pembuka laporan berikutnya.",
            SettlementType::Balanced => "Laporan {$reimbursement->code} selesai.",
        }, type: 'success');
    }

    public function unsettle(int $reimbursementId, ReimbursementManager $manager): void
    {
        $reimbursement = $this->findOwnedReimbursement($reimbursementId);
        $this->authorize('update', $reimbursement);

        try {
            $manager->unsettle($reimbursement);
        } catch (InvalidArgumentException $exception) {
            $this->dispatch('toast', message: $exception->getMessage(), type: 'error');

            return;
        }

        $this->refreshLists();
        $this->dispatch('transaction-saved');
        $this->dispatch('toast', message: "Penyelesaian {$reimbursement->code} dibatalkan. Pengajuannya kembali berstatus Diajukan.", type: 'success');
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
            Project::query()->create([...$attributes, 'user_id' => auth()->id(), 'created_by' => auth()->id(), 'is_team' => false]);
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

        unset($this->projects, $this->personalProjects);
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
        unset($this->projects, $this->personalProjects, $this->teamProjects, $this->unsubmittedTransactions, $this->unsubmittedGroups, $this->unsubmittedSummary, $this->selectedSummary, $this->reimbursements, $this->createdReimbursement, $this->settlement);
    }

    /**
     * @return list<int>
     */
    private function selectedIds(): array
    {
        return array_values(array_map('intval', array_filter($this->selectedTransactionIds, fn (mixed $id): bool => ctype_digit((string) $id))));
    }

    /**
     * Hanya proyek pribadi milik user. Proyek tim tidak pernah bisa diubah dari halaman ini, termasuk oleh admin pembuatnya.
     */
    private function findOwnedProject(int $projectId): Project
    {
        return Project::query()->personalOf(auth()->user())->findOrFail($projectId);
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
