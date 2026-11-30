<?php

namespace App\Livewire\Admin;

use App\Models\Project;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Reimburse\TeamProjectReport;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Detail proyek tim untuk super admin: ringkasan per anggota, transaksi proyek semua anggota, pengajuan, dan anggota.
 * READ-ONLY terhadap transaksi dan pengajuan anggota: tidak ada aksi ubah, hapus, ajukan, atau selesaikan di sini.
 */
#[Layout('components.layouts.app')]
#[Title('Detail Proyek Tim - Kasku')]
class TeamProjectDetail extends Component
{
    use WithPagination;

    #[Locked]
    public int $projectId;

    /**
     * Filter anggota: '' = semua, atau ID pengguna.
     */
    #[Url(as: 'anggota', except: '')]
    public string $memberFilter = '';

    #[Url(as: 'dari', except: '')]
    public string $startDate = '';

    #[Url(as: 'sampai', except: '')]
    public string $endDate = '';

    public string $memberEmail = '';

    /**
     * Dicek di setiap request Livewire, bukan hanya saat halaman pertama dibuka.
     */
    public function boot(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
    }

    public function mount(Project $project): void
    {
        $this->authorize('viewTeamReport', $project);
        $this->projectId = $project->id;
    }

    #[Computed]
    public function project(): Project
    {
        return Project::query()->team()->findOrFail($this->projectId);
    }

    #[Computed]
    public function report(): TeamProjectReport
    {
        return TeamProjectReport::for($this->project, self::parsedDate($this->startDate), self::parsedDate($this->endDate));
    }

    /**
     * @return Collection<int, array{user: User, is_member: bool, credit: int, debit: int, balance: int, count: int}>
     */
    #[Computed]
    public function summaries(): Collection
    {
        return $this->report->memberSummaries();
    }

    /**
     * @return array{credit: int, debit: int, balance: int, count: int}
     */
    #[Computed]
    public function totals(): array
    {
        return $this->report->teamTotals($this->summaries);
    }

    /**
     * @return Collection<int, User>
     */
    #[Computed]
    public function members(): Collection
    {
        return $this->project->members()->orderBy('name')->get(['users.id', 'users.name', 'users.email']);
    }

    #[Computed]
    public function transactions(): LengthAwarePaginator
    {
        return $this->report
            ->transactionsQuery($this->memberFilterId())
            ->with(['user:id,name', 'category:id,name', 'reimbursement'])
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->paginate(20);
    }

    /**
     * Pengajuan semua anggota untuk proyek tim ini (mengikuti filter anggota).
     *
     * @return Collection<int, Reimbursement>
     */
    #[Computed]
    public function reimbursements(): Collection
    {
        return Reimbursement::query()
            ->where('project_id', $this->project->id)
            ->when($this->memberFilterId() !== null, fn ($query) => $query->where('user_id', $this->memberFilterId()))
            ->with(['user:id,name', 'items.project', 'items.category', 'project', 'carriedFrom'])
            ->latest('submitted_at')
            ->latest('id')
            ->get();
    }

    public function statusLabel(Transaction $transaction): string
    {
        return TeamProjectReport::statusLabelFor($transaction);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['memberFilter', 'startDate', 'endDate'], true)) {
            $this->resetPage();
            $this->refreshReport();
        }
    }

    public function resetFilters(): void
    {
        $this->memberFilter = '';
        $this->startDate = '';
        $this->endDate = '';
        $this->resetPage();
        $this->refreshReport();
    }

    public function addMember(): void
    {
        $this->authorize('update', $this->project);

        $this->validate(['memberEmail' => ['required', 'email', 'max:255']], [], ['memberEmail' => 'email']);

        $user = User::query()->where('email', trim($this->memberEmail))->first();

        if ($user === null) {
            $this->addError('memberEmail', 'Email ini belum punya akun Kasku.');

            return;
        }

        if ($this->project->members()->whereKey($user->id)->exists()) {
            $this->addError('memberEmail', "{$user->name} sudah menjadi anggota proyek ini.");

            return;
        }

        $this->project->members()->attach($user->id);
        $this->memberEmail = '';
        $this->refreshReport();
        $this->dispatch('toast', message: "{$user->name} ditambahkan sebagai anggota.", type: 'success');
    }

    /**
     * Keluarkan anggota. Transaksi lamanya tetap tercatat dan tetap muncul di rekap proyek.
     */
    public function removeMember(int $userId): void
    {
        $this->authorize('update', $this->project);

        $user = $this->project->members()->whereKey($userId)->first(['users.id', 'users.name']);

        if ($user === null) {
            return;
        }

        $this->project->members()->detach($user->id);
        $this->refreshReport();
        $this->dispatch('toast', message: "{$user->name} dikeluarkan dari proyek. Transaksi lamanya tetap ada di rekap.", type: 'success');
    }

    private function memberFilterId(): ?int
    {
        return ctype_digit($this->memberFilter) ? (int) $this->memberFilter : null;
    }

    private function refreshReport(): void
    {
        unset($this->members, $this->report, $this->summaries, $this->totals, $this->transactions, $this->reimbursements);
    }

    private static function parsedDate(string $value): ?Carbon
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1 || ! checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
    }

    public function render(): View
    {
        return view('livewire.admin.team-project-detail');
    }
}
