<?php

namespace App\Livewire\Admin;

use App\Models\Project;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Daftar proyek tim untuk super admin: tambah, ubah, arsipkan. Anggota dikelola di halaman detail proyek.
 */
#[Layout('components.layouts.app')]
#[Title('Admin - Kasku')]
class TeamProjects extends Component
{
    public bool $showProjectForm = false;

    public ?int $editingProjectId = null;

    public string $projectName = '';

    public string $projectClient = '';

    public string $projectCode = '';

    /**
     * Dicek di setiap request Livewire, bukan hanya saat halaman pertama dibuka.
     */
    public function boot(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
    }

    /**
     * @return Collection<int, Project>
     */
    #[Computed]
    public function teamProjects(): Collection
    {
        return Project::query()
            ->team()
            ->withCount('members')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();
    }

    public function openProjectForm(?int $projectId = null): void
    {
        $this->resetValidation();

        if ($projectId === null) {
            $this->authorize('createTeam', Project::class);
            $this->editingProjectId = null;
            $this->projectName = '';
            $this->projectClient = '';
            $this->projectCode = '';
        } else {
            $project = $this->findTeamProject($projectId);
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
        $project = $this->editingProjectId ? $this->findTeamProject($this->editingProjectId) : null;
        $this->authorize($project ? 'update' : 'createTeam', $project ?? Project::class);

        $validated = $this->validate([
            'projectName' => [
                'required', 'string', 'max:100',
                Rule::unique('projects', 'name')
                    ->where(fn ($query) => $query->where('is_team', true)->orWhere('user_id', $project?->user_id ?? auth()->id()))
                    ->ignore($project?->id),
            ],
            'projectClient' => ['nullable', 'string', 'max:100'],
            'projectCode' => ['nullable', 'string', 'max:50'],
        ], [
            'projectName.unique' => 'Sudah ada proyek tim (atau proyek pribadimu) dengan nama ini.',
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
            Project::query()->create([
                ...$attributes,
                'user_id' => auth()->id(),
                'created_by' => auth()->id(),
                'is_team' => true,
                'is_active' => true,
            ]);
        }

        $this->showProjectForm = false;
        unset($this->teamProjects);
        $this->dispatch('toast', message: $project ? 'Proyek tim diperbarui.' : 'Proyek tim ditambahkan. Tambahkan anggotanya di halaman detail.', type: 'success');
    }

    public function toggleArchiveProject(int $projectId): void
    {
        $project = $this->findTeamProject($projectId);
        $this->authorize('update', $project);

        $project->update(['is_active' => ! $project->is_active]);

        unset($this->teamProjects);
        $this->dispatch('toast', message: $project->is_active
            ? "Proyek tim {$project->name} diaktifkan lagi."
            : "Proyek tim {$project->name} diarsipkan. Anggota tidak bisa memilihnya lagi untuk transaksi baru.", type: 'success');
    }

    private function findTeamProject(int $projectId): Project
    {
        return Project::query()->team()->findOrFail($projectId);
    }

    public function render(): View
    {
        return view('livewire.admin.team-projects');
    }
}
