<div class="space-y-4 lg:space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="label-struk text-primary">Super Admin</p>
            <h1 class="text-xl font-bold tracking-tight lg:text-2xl">Proyek Tim</h1>
            <p class="text-sm text-neutral">Kelola proyek tim dan anggotanya. Admin hanya melihat transaksi yang dimasukkan anggota ke proyek tim, tidak pernah transaksi pribadi, chat, atau budget mereka.</p>
        </div>

        <button type="button" wire:click="openProjectForm" class="btn btn-primary btn-sm">
            <i data-lucide="plus" class="size-4"></i>
            Tambah Proyek Tim
        </button>
    </div>

    <section class="card border border-base-300 bg-base-100" aria-labelledby="proyek-tim-title">
        <div class="card-body gap-3">
            <p id="proyek-tim-title" class="flex items-center gap-2 text-sm font-semibold">
                <i data-lucide="users" class="size-4"></i>
                Daftar proyek tim
            </p>

            @if ($this->teamProjects->isEmpty())
                <div class="flex flex-col items-center gap-2 rounded-field border border-dashed border-base-300 py-10 text-center text-neutral">
                    <i data-lucide="folder-plus" class="size-8"></i>
                    <p class="text-sm">Belum ada proyek tim.</p>
                    <p class="max-w-72 text-xs">Tambahkan proyek tim, lalu undang anggota dengan email akun Kasku mereka.</p>
                </div>
            @else
                {{-- Desktop: tabel --}}
                <div class="hidden overflow-x-auto md:block">
                    <table class="table table-sm">
                        <thead>
                            <tr class="label-struk">
                                <th>Nama</th>
                                <th>Client</th>
                                <th>Kode</th>
                                <th class="text-right">Anggota</th>
                                <th>Status</th>
                                <th class="text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($this->teamProjects as $project)
                                <tr wire:key="team-row-{{ $project->id }}" @class(['text-neutral' => ! $project->is_active])>
                                    <td class="font-medium">
                                        <a href="{{ route('admin.proyek.detail', $project) }}" wire:navigate class="link link-hover">{{ $project->name }}</a>
                                    </td>
                                    <td>{{ $project->client ?? '-' }}</td>
                                    <td class="font-mono text-xs">{{ $project->code ?? '-' }}</td>
                                    <td class="rupiah text-right">{{ $project->members_count }}</td>
                                    <td>
                                        <span @class([
                                            'rounded-selector border px-2 py-0.5 text-xs font-medium',
                                            'border-success/50 text-success' => $project->is_active,
                                            'border-base-300 text-neutral' => ! $project->is_active,
                                        ])>{{ $project->is_active ? 'Aktif' : 'Arsip' }}</span>
                                    </td>
                                    <td>
                                        <div class="flex justify-end gap-1">
                                            <a href="{{ route('admin.proyek.detail', $project) }}" wire:navigate class="btn btn-ghost btn-xs">
                                                <i data-lucide="eye" class="size-3.5"></i>
                                                Detail
                                            </a>
                                            <button type="button" wire:click="openProjectForm({{ $project->id }})" class="btn btn-ghost btn-xs btn-square text-neutral" aria-label="Ubah proyek {{ $project->name }}">
                                                <i data-lucide="pencil" class="size-3.5"></i>
                                            </button>
                                            <button type="button" wire:click="toggleArchiveProject({{ $project->id }})" class="btn btn-ghost btn-xs btn-square text-neutral" aria-label="{{ $project->is_active ? 'Arsipkan' : 'Aktifkan' }} proyek {{ $project->name }}" title="{{ $project->is_active ? 'Arsipkan' : 'Aktifkan lagi' }}">
                                                <i data-lucide="{{ $project->is_active ? 'archive' : 'archive-arrow-up' }}" class="size-3.5"></i>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                {{-- HP: kartu --}}
                <div class="divide-y divide-base-300 md:hidden">
                    @foreach ($this->teamProjects as $project)
                        <div wire:key="team-card-{{ $project->id }}" class="flex items-center gap-2 py-3 first:pt-0 last:pb-0">
                            <a href="{{ route('admin.proyek.detail', $project) }}" wire:navigate class="min-w-0 flex-1">
                                <div class="flex items-center gap-2">
                                    <p @class(['truncate text-sm font-medium', 'text-neutral' => ! $project->is_active])>{{ $project->name }}</p>
                                    @unless ($project->is_active)
                                        <span class="label-struk shrink-0 rounded-selector border border-base-300 px-1.5 text-[0.625rem]">Arsip</span>
                                    @endunless
                                </div>
                                <p class="text-xs text-neutral [overflow-wrap:anywhere]">{{ $project->clientAndCode() ?? 'Tanpa client/kode' }} &middot; <span class="whitespace-nowrap">{{ $project->members_count }} anggota</span></p>
                            </a>
                            <button type="button" wire:click="openProjectForm({{ $project->id }})" class="btn btn-ghost btn-xs btn-square text-neutral" aria-label="Ubah proyek {{ $project->name }}">
                                <i data-lucide="pencil" class="size-3.5"></i>
                            </button>
                            <button type="button" wire:click="toggleArchiveProject({{ $project->id }})" class="btn btn-ghost btn-xs btn-square text-neutral" aria-label="{{ $project->is_active ? 'Arsipkan' : 'Aktifkan' }} proyek {{ $project->name }}">
                                <i data-lucide="{{ $project->is_active ? 'archive' : 'archive-arrow-up' }}" class="size-3.5"></i>
                            </button>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    @if ($showProjectForm)
        <div class="fixed inset-0 z-40 flex items-end justify-center bg-black/40 sm:items-center" wire:click.self="closeProjectForm">
            <div class="max-h-[90vh] w-full max-w-sm overflow-y-auto rounded-t-box border border-base-300 bg-base-100 p-5 sm:rounded-box" role="dialog" aria-labelledby="team-project-form-title">
                <div class="mb-4 flex items-start justify-between gap-2">
                    <div>
                        <p class="label-struk">{{ $editingProjectId ? 'Ubah proyek tim' : 'Proyek tim baru' }}</p>
                        <h2 id="team-project-form-title" class="mt-1 text-lg font-semibold">{{ $editingProjectId ? 'Ubah' : 'Tambah' }} Proyek Tim</h2>
                    </div>
                    <button type="button" wire:click="closeProjectForm" class="btn btn-ghost btn-sm btn-square text-neutral" aria-label="Tutup">
                        <i data-lucide="x" class="size-4"></i>
                    </button>
                </div>

                <form wire:submit="saveProject" class="space-y-3">
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend">Nama proyek</legend>
                        <input type="text" wire:model="projectName" maxlength="100" class="input w-full" placeholder="Command Center Lanud">
                        @error('projectName')
                            <p class="fieldset-label text-error">{{ $message }}</p>
                        @enderror
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend">Client (opsional)</legend>
                        <input type="text" wire:model="projectClient" maxlength="100" class="input w-full" placeholder="Nama klien">
                        @error('projectClient')
                            <p class="fieldset-label text-error">{{ $message }}</p>
                        @enderror
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend">Kode proyek kantor (opsional)</legend>
                        <input type="text" wire:model="projectCode" maxlength="50" class="input w-full" placeholder="DEMO-01">
                        @error('projectCode')
                            <p class="fieldset-label text-error">{{ $message }}</p>
                        @enderror
                    </fieldset>

                    <div class="flex gap-2 border-t border-base-300 pt-4">
                        <button type="button" wire:click="closeProjectForm" class="btn btn-outline flex-1 border-base-300">Batal</button>
                        <button type="submit" class="btn btn-primary flex-1" wire:loading.attr="disabled" wire:target="saveProject">
                            <span wire:loading.remove wire:target="saveProject">Simpan</span>
                            <span wire:loading wire:target="saveProject" class="loading loading-spinner loading-sm"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
