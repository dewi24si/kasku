@php
    $formatRupiah = fn (int $amount): string => \App\Services\Format\Rupiah::format($amount);
    $unsubmitted = $this->unsubmittedSummary;
    $selected = $this->selectedSummary;
    $visibleIds = $this->unsubmittedTransactions->modelKeys();
@endphp

<div class="space-y-4 lg:space-y-6">
    <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
        <div>
            <a href="{{ route('riwayat') }}" class="mb-2 inline-flex items-center gap-1 text-xs text-neutral hover:text-base-content lg:hidden">
                <i data-lucide="chevron-left" class="size-3.5"></i>
                Riwayat
            </a>
            <h1 class="text-xl font-bold tracking-tight lg:text-2xl">Reimburse</h1>
            <p class="text-sm text-neutral">Kumpulkan pengeluaran kantor yang kamu talangi, lalu buat laporan untuk diajukan.</p>
        </div>

        <button type="button" wire:click="openExportForm" class="btn btn-outline btn-primary btn-sm">
            <i data-lucide="file-spreadsheet" class="size-4"></i>
            Ekspor Excel
        </button>
    </div>

    @if ($showTeamNotice)
        <div class="flex items-start gap-3 rounded-box border border-primary/40 bg-primary/5 p-3 text-sm" role="status" data-team-notice>
            <i data-lucide="users" class="mt-0.5 size-4 shrink-0"></i>
            <p class="flex-1">Transaksi yang kamu masukkan ke proyek tim bisa dilihat oleh admin proyek. Transaksi pribadi, chat, dan budget-mu tetap tidak terlihat.</p>
            <button type="button" wire:click="dismissTeamNotice" class="btn btn-ghost btn-xs btn-square" aria-label="Tutup pemberitahuan">
                <i data-lucide="x" class="size-3.5"></i>
            </button>
        </div>
    @endif

    @if ($report = $this->createdReimbursement)
        <div class="card border border-primary/40 bg-base-100" role="status">
            <div class="card-body gap-3">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <p class="label-struk text-primary">Laporan dibuat</p>
                        <p class="mt-1 font-semibold">{{ $report->code }}</p>
                        <p class="text-xs text-neutral">Unduh laporannya, lalu serahkan ke kantor untuk disetujui.</p>
                    </div>
                    <button type="button" wire:click="dismissCreatedReport" class="btn btn-ghost btn-sm btn-square text-neutral" aria-label="Tutup">
                        <i data-lucide="x" class="size-4"></i>
                    </button>
                </div>
                <div class="grid grid-cols-2 gap-2 sm:flex">
                    <a href="{{ route('reimburse.pdf', $report) }}" class="btn btn-primary btn-sm" download>
                        <i data-lucide="file-text" class="size-4"></i>
                        Unduh PDF
                    </a>
                    <a href="{{ route('reimburse.excel', $report) }}" class="btn btn-outline btn-primary btn-sm" download>
                        <i data-lucide="file-spreadsheet" class="size-4"></i>
                        Unduh Excel
                    </a>
                </div>
            </div>
        </div>
    @endif

    <div class="space-y-4 lg:grid lg:grid-cols-5 lg:items-start lg:gap-6 lg:space-y-0">
        {{-- Belum diajukan --}}
        <section class="card border border-base-300 bg-base-100 lg:col-span-3" aria-labelledby="belum-diajukan-title">
            <div class="card-body gap-3">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <p id="belum-diajukan-title" class="label-struk">Belum diajukan</p>
                        <p class="rupiah mt-1 text-lg font-semibold">{{ $formatRupiah($unsubmitted['total']) }}</p>
                        <p class="text-xs text-neutral">
                            {{ $unsubmitted['count'] }} pengeluaran
                            @if ($unsubmitted['credit_count'] > 0)
                                &middot; {{ $unsubmitted['credit_count'] }} uang masuk
                            @endif
                        </p>
                    </div>
                    <i data-lucide="receipt" class="size-4 text-neutral"></i>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <select wire:model.live="projectFilter" class="select select-sm min-w-0 flex-1" aria-label="Filter proyek">
                        <option value="">Semua proyek</option>
                        @foreach ($this->projects as $project)
                            <option value="{{ $project->id }}">{{ $project->optionLabel() }}{{ $project->is_active ? '' : ' (arsip)' }}</option>
                        @endforeach
                        <option value="{{ \App\Livewire\Reimburse::FILTER_WITHOUT_PROJECT }}">Tanpa proyek</option>
                    </select>

                    @if ($visibleIds !== [])
                        <button type="button" wire:click="toggleSelectAll" class="btn btn-ghost btn-sm text-neutral">
                            <i data-lucide="check" class="size-4"></i>
                            {{ array_diff($visibleIds, array_map('intval', $selectedTransactionIds)) === [] ? 'Batal pilih' : 'Pilih semua' }}
                        </button>
                    @endif
                </div>

                @if ($this->unsubmittedGroups->isEmpty())
                    <div class="flex flex-col items-center gap-2 rounded-field border border-dashed border-base-300 py-10 text-center text-neutral">
                        <i data-lucide="inbox" class="size-8"></i>
                        <p class="text-sm">Belum ada transaksi reimburse{{ $projectFilter !== '' ? ' di filter ini' : '' }}.</p>
                        <p class="max-w-64 text-xs">Tandai pengeluaran "Untuk reimburse kantor" atau beri proyek pada uang pegangan dari kantor. Bisa juga lewat chat: "dapat uang pegangan proyek X 2jt".</p>
                    </div>
                @else
                    <div class="space-y-5">
                        @foreach ($this->unsubmittedGroups as $group)
                            <div wire:key="group-{{ $group['project']?->id ?? 'tanpa' }}">
                                {{-- grow-0: .card-body daisyUI memberi flex-grow ke semua <p>, sehingga nominal tidak rata kanan. --}}
                                <div class="mb-1.5 border-b border-base-300 pb-1.5">
                                    <div class="flex w-full items-baseline gap-2">
                                        <p class="label-struk min-w-0 grow-0 truncate">{{ $group['project']?->name ?? 'Tanpa proyek' }}</p>
                                        <x-ledger-leader />
                                        <p @class([
                                            'rupiah shrink-0 grow-0 text-right text-xs font-semibold',
                                            'text-error' => $group['balance'] < 0,
                                            'text-success' => $group['balance'] > 0,
                                        ])>Sisa {{ $formatRupiah($group['balance']) }}</p>
                                    </div>
                                    <p class="rupiah grow-0 text-right text-xs text-neutral">
                                        Debet {{ $formatRupiah($group['debit']) }} &middot; Kredit {{ $formatRupiah($group['credit'] + $group['carried']) }}
                                    </p>
                                </div>

                                <div class="divide-y divide-base-300">
                                    @if ($group['carried'] > 0)
                                        <div class="flex items-center gap-3 py-2.5" title="Baris otomatis dari laporan sebelumnya">
                                            <span class="flex size-5 shrink-0 items-center justify-center text-success" aria-hidden="true">
                                                <i data-lucide="repeat" class="size-4"></i>
                                            </span>
                                            <div class="min-w-0 flex-1">
                                                <div class="flex w-full items-baseline gap-2">
                                                    <p class="min-w-0 grow-0 truncate text-sm font-medium">Sisa uang periode sebelumnya</p>
                                                    <x-ledger-leader />
                                                    <p class="rupiah shrink-0 grow-0 text-right text-sm text-success">+{{ $formatRupiah($group['carried']) }}</p>
                                                </div>
                                                <p class="truncate text-xs text-neutral">Otomatis jadi baris pertama laporan berikutnya &middot; ECF {{ $group['carried_code'] }}</p>
                                            </div>
                                        </div>
                                    @endif

                                    @foreach ($group['transactions'] as $transaction)
                                        @php $isCredit = $transaction->type === \App\TransactionType::Pemasukan; @endphp
                                        <label wire:key="unsubmitted-{{ $transaction->id }}" class="flex cursor-pointer items-center gap-3 py-2.5 hover:bg-base-200/60">
                                            <input type="checkbox" wire:model.live="selectedTransactionIds" value="{{ $transaction->id }}" class="checkbox checkbox-primary checkbox-sm shrink-0" aria-label="Pilih {{ $transaction->description ?: $transaction->category->name }}">
                                            <div class="min-w-0 flex-1">
                                                <div class="flex w-full items-baseline gap-2">
                                                    <p class="min-w-0 grow-0 truncate text-sm font-medium">{{ $transaction->description ?: $transaction->category->name }}</p>
                                                    @if (! $isCredit && $transaction->hasReceiptPhoto())
                                                        <x-receipt-indicator />
                                                    @endif
                                                    <x-ledger-leader />
                                                    <p @class(['rupiah shrink-0 grow-0 text-right text-sm', 'text-success' => $isCredit, 'text-error' => ! $isCredit])>{{ $isCredit ? '+' : '-' }}{{ $formatRupiah($transaction->amount) }}</p>
                                                </div>
                                                <p class="truncate text-xs text-neutral">
                                                    @if ($isCredit)
                                                        <span class="font-semibold text-success">Uang masuk</span> &middot; Kredit
                                                    @else
                                                        Debet
                                                    @endif
                                                    &middot; {{ $transaction->category->name }} &middot; {{ $transaction->transaction_date->translatedFormat('d M Y') }}
                                                    @if (! $isCredit && ! $transaction->hasReceiptPhoto())
                                                        &middot; no struk
                                                    @endif
                                                </p>
                                            </div>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        @endforeach
                    </div>

                    {{-- Gaya Buku Kas tanpa bayangan: di HP menempel di atas dock dengan border-t saja, di desktop berupa kotak bergaris. --}}
                    <div data-selected-summary class="sticky bottom-16 z-10 border-t border-base-300 bg-base-100 py-3 lg:bottom-4 lg:rounded-box lg:border lg:px-4">
                        <div class="flex items-center justify-between gap-3">
                            <div class="min-w-0">
                                <p class="label-struk">Dipilih &middot; {{ $selected['count'] }}</p>
                                <p class="rupiah text-sm font-semibold">
                                    D {{ $formatRupiah($selected['debit']) }}
                                    <span class="text-neutral">&middot;</span>
                                    K {{ $formatRupiah($selected['credit']) }}
                                </p>
                            </div>
                            <button
                                type="button"
                                wire:click="createReport"
                                wire:confirm="Buat laporan reimburse dari {{ $selected['count'] }} transaksi terpilih?"
                                class="btn btn-primary btn-sm"
                                @disabled($selected['count'] === 0 || $selected['mixed'])
                                wire:loading.attr="disabled"
                                wire:target="createReport"
                            >
                                <span wire:loading.remove wire:target="createReport" class="inline-flex items-center gap-1.5">
                                    <i data-lucide="file-text" class="size-4"></i>
                                    Buat Laporan
                                </span>
                                <span wire:loading wire:target="createReport" class="loading loading-spinner loading-sm"></span>
                            </button>
                        </div>
                        @if ($selected['mixed'])
                            <p class="mt-2 flex items-center gap-1.5 text-xs text-warning" role="alert">
                                <i data-lucide="triangle-alert" class="size-3.5 shrink-0"></i>
                                {{ \App\Services\Reimburse\ReimbursementManager::MIXED_PROJECTS_MESSAGE }}
                            </p>
                        @endif
                    </div>
                @endif
            </div>
        </section>

        <div class="space-y-4 lg:col-span-2 lg:space-y-6">
            {{-- Proyek Saya --}}
            <section class="card border border-base-300 bg-base-100" aria-labelledby="proyek-saya-title">
                <div class="card-body gap-3">
                    <div class="flex items-center justify-between">
                        <p id="proyek-saya-title" class="flex items-center gap-2 text-sm font-semibold">
                            <i data-lucide="briefcase" class="size-4"></i>
                            Proyek Saya
                        </p>
                        <button type="button" wire:click="openProjectForm" class="btn btn-ghost btn-xs">
                            <i data-lucide="plus" class="size-3.5"></i>
                            Tambah
                        </button>
                    </div>

                    @if ($this->teamProjects->isNotEmpty())
                        <div data-team-projects>
                            <p class="label-struk mb-1.5">Proyek Tim</p>
                            <div class="divide-y divide-base-300">
                                @foreach ($this->teamProjects as $project)
                                    <div wire:key="team-project-{{ $project->id }}" class="flex items-center gap-2 py-2.5 first:pt-0">
                                        <div class="min-w-0 flex-1">
                                            <div class="flex items-center gap-2">
                                                <p @class(['truncate text-sm font-medium', 'text-neutral' => ! $project->is_active])>{{ $project->name }}</p>
                                                <span class="label-struk shrink-0 rounded-selector border border-primary/40 bg-primary/10 px-1.5 text-[0.625rem] text-primary">Tim</span>
                                                @unless ($project->is_active)
                                                    <span class="label-struk shrink-0 rounded-selector border border-base-300 px-1.5 text-[0.625rem]">Arsip</span>
                                                @endunless
                                            </div>
                                            <p class="truncate text-xs text-neutral">
                                                {{ $project->clientAndCode() ?? 'Tanpa client/kode' }} &middot; {{ $project->transactions_count }} transaksimu
                                            </p>
                                        </div>
                                        <span class="shrink-0 text-neutral" title="Dikelola admin">
                                            <i data-lucide="lock-keyhole" class="size-3.5"></i>
                                            <span class="sr-only">Dikelola admin</span>
                                        </span>
                                    </div>
                                @endforeach
                            </div>
                            <p class="mt-1 text-[0.6875rem] text-neutral">Dari admin, tidak bisa diubah. Transaksi yang kamu masukkan ke proyek tim bisa dilihat admin proyek.</p>
                        </div>
                    @endif

                    @if ($this->teamProjects->isNotEmpty())
                        <p class="label-struk -mb-1.5">Proyek Pribadi</p>
                    @endif

                    @if ($this->personalProjects->isEmpty())
                        <p class="rounded-field border border-dashed border-base-300 p-4 text-center text-xs text-neutral">
                            Belum ada proyek pribadi. Tambahkan proyek kantor supaya pengeluaran reimburse bisa dikelompokkan.
                        </p>
                    @else
                        <div class="divide-y divide-base-300" data-personal-projects>
                            @foreach ($this->personalProjects as $project)
                                <div wire:key="project-{{ $project->id }}" class="flex items-center gap-2 py-2.5 first:pt-0 last:pb-0">
                                    <div class="min-w-0 flex-1">
                                        <div class="flex items-center gap-2">
                                            <p @class(['truncate text-sm font-medium', 'text-neutral' => ! $project->is_active])>{{ $project->name }}</p>
                                            @unless ($project->is_active)
                                                <span class="label-struk rounded-selector border border-base-300 px-1.5 text-[0.625rem]">Arsip</span>
                                            @endunless
                                        </div>
                                        <p class="truncate text-xs text-neutral">
                                            {{ $project->clientAndCode() ?? 'Tanpa client/kode' }} &middot; {{ $project->transactions_count }} transaksi
                                        </p>
                                    </div>
                                    <button type="button" wire:click="openProjectForm({{ $project->id }})" class="btn btn-ghost btn-xs btn-square text-neutral" aria-label="Ubah proyek {{ $project->name }}">
                                        <i data-lucide="pencil" class="size-3.5"></i>
                                    </button>
                                    <button
                                        type="button"
                                        wire:click="toggleArchiveProject({{ $project->id }})"
                                        class="btn btn-ghost btn-xs btn-square text-neutral"
                                        aria-label="{{ $project->is_active ? 'Arsipkan' : 'Aktifkan' }} proyek {{ $project->name }}"
                                        title="{{ $project->is_active ? 'Arsipkan' : 'Aktifkan lagi' }}"
                                    >
                                        <i data-lucide="{{ $project->is_active ? 'archive' : 'archive-arrow-up' }}" class="size-3.5"></i>
                                    </button>
                                    <button
                                        type="button"
                                        wire:click="deleteProject({{ $project->id }})"
                                        wire:confirm="Hapus proyek {{ $project->name }}?"
                                        class="btn btn-ghost btn-xs btn-square text-error"
                                        aria-label="Hapus proyek {{ $project->name }}"
                                    >
                                        <i data-lucide="trash-2" class="size-3.5"></i>
                                    </button>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>

            {{-- Riwayat pengajuan --}}
            <section class="card border border-base-300 bg-base-100" aria-labelledby="riwayat-pengajuan-title">
                <div class="card-body gap-3">
                    <p id="riwayat-pengajuan-title" class="flex items-center gap-2 text-sm font-semibold">
                        <i data-lucide="history" class="size-4"></i>
                        Riwayat pengajuan
                    </p>

                    @if ($this->reimbursements->isEmpty())
                        <p class="rounded-field border border-dashed border-base-300 p-4 text-center text-xs text-neutral">
                            Belum ada pengajuan. Pilih pengeluaran di daftar "Belum diajukan", lalu tekan Buat Laporan.
                        </p>
                    @else
                        <div class="space-y-3">
                            @foreach ($this->reimbursements as $reimbursement)
                                @php
                                    $isSettled = $reimbursement->isSettled();
                                    $isCancelled = $reimbursement->isCancelled();
                                    $history = $reimbursement->historySummary();
                                    $projectNames = collect($history['projects']);
                                @endphp
                                <div wire:key="reimbursement-{{ $reimbursement->id }}" @class(['rounded-field border border-base-300 p-3', 'bg-base-200/60 text-neutral' => $isCancelled])>
                                    <div class="flex items-start justify-between gap-2">
                                        <div class="min-w-0">
                                            <p @class(['rupiah text-sm font-semibold', 'line-through' => $isCancelled])>{{ $reimbursement->code }}</p>
                                            <p class="text-xs text-neutral">Diajukan {{ $reimbursement->submitted_at?->translatedFormat('d M Y') ?? '-' }}</p>
                                        </div>
                                        <span @class([
                                            'shrink-0 rounded-selector border px-2 py-0.5 text-xs font-medium',
                                            'border-base-300 bg-base-200 text-neutral' => $isCancelled,
                                            'border-success/50 text-success' => ! $isCancelled && $isSettled,
                                            'border-warning/50 text-warning' => ! $isCancelled && ! $isSettled,
                                        ])>{{ $reimbursement->status()->label() }}</span>
                                    </div>

                                    <p class="mt-2 truncate text-xs text-neutral" title="{{ $projectNames->implode(', ') }}">
                                        <i data-lucide="briefcase" class="inline size-3"></i>
                                        {{ $projectNames->implode(', ') ?: '-' }}
                                    </p>

                                    <div class="mt-1 space-y-0.5 text-sm">
                                        <div class="flex items-baseline gap-2">
                                            <p class="shrink-0 grow-0 text-neutral">Debet &middot; {{ $history['count'] }} baris</p>
                                            <x-ledger-leader />
                                            <p class="rupiah shrink-0 grow-0 text-right">{{ $formatRupiah($history['debit']) }}</p>
                                        </div>
                                        <div class="flex items-baseline gap-2">
                                            <p class="shrink-0 grow-0 text-neutral">Kredit{{ $history['carried_in'] > 0 ? ' (termasuk sisa sebelumnya)' : '' }}</p>
                                            <x-ledger-leader />
                                            <p class="rupiah shrink-0 grow-0 text-right">{{ $formatRupiah($history['credit'] + $history['carried_in']) }}</p>
                                        </div>
                                        <div class="flex items-baseline gap-2">
                                            <p class="shrink-0 grow-0 font-semibold">Sisa</p>
                                            <x-ledger-leader />
                                            <p @class([
                                                'rupiah shrink-0 grow-0 text-right font-semibold',
                                                'text-error' => ! $isCancelled && $history['balance'] < 0,
                                                'text-success' => ! $isCancelled && $history['balance'] > 0,
                                            ])>{{ $formatRupiah($history['balance']) }}</p>
                                        </div>
                                    </div>

                                    @if ($isCancelled)
                                        <p class="mt-1 text-xs">Dibatalkan {{ $reimbursement->cancelled_at->translatedFormat('d M Y') }}. Transaksinya sudah kembali ke daftar belum diajukan.</p>
                                    @elseif ($isSettled)
                                        <p class="mt-1 text-xs text-success">Selesai {{ $reimbursement->settled_at->translatedFormat('d M Y') }} &middot; {{ $reimbursement->settlementLabel() }}</p>
                                    @endif

                                    <div class="mt-3 grid grid-cols-2 gap-2 border-t border-dashed border-base-content/30 pt-3">
                                        <a href="{{ route('reimburse.pdf', $reimbursement) }}" class="btn btn-outline btn-xs border-base-300" download>
                                            <i data-lucide="file-text" class="size-3.5"></i>
                                            Unduh PDF
                                        </a>
                                        <a href="{{ route('reimburse.excel', $reimbursement) }}" class="btn btn-outline btn-xs border-base-300" download>
                                            <i data-lucide="file-spreadsheet" class="size-3.5"></i>
                                            Unduh Excel
                                        </a>

                                        @if ($isCancelled)
                                            {{-- Pengajuan dibatalkan hanya bisa diunduh untuk arsip, tanpa aksi lain. --}}
                                        @elseif ($isSettled)
                                            <button
                                                type="button"
                                                wire:click="unsettle({{ $reimbursement->id }})"
                                                wire:confirm="Batalkan penyelesaian {{ $reimbursement->code }}? Transaksi penyelesaiannya akan dihapus."
                                                class="btn btn-ghost btn-xs col-span-2 text-neutral"
                                            >
                                                <i data-lucide="rotate-ccw" class="size-3.5"></i>
                                                Batalkan penyelesaian
                                            </button>
                                        @else
                                            <button type="button" wire:click="openSettlement({{ $reimbursement->id }})" class="btn btn-primary btn-xs">
                                                <i data-lucide="circle-check" class="size-3.5"></i>
                                                Selesaikan
                                            </button>
                                            <button
                                                type="button"
                                                wire:click="cancelReimbursement({{ $reimbursement->id }})"
                                                wire:confirm="Batalkan pengajuan {{ $reimbursement->code }}? Transaksinya kembali ke daftar belum diajukan."
                                                class="btn btn-ghost btn-xs text-error"
                                            >
                                                <i data-lucide="x" class="size-3.5"></i>
                                                Batalkan pengajuan
                                            </button>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>
        </div>
    </div>

    @if ($settlement = $this->settlement)
        @php
            $settling = $settlement['reimbursement'];
            $settlingBalance = $settlement['balance'];
            $optionDescriptions = [
                'reimbursed' => 'Dicatat pemasukan "Penggantian kekurangan ECF '.$settling->code.'" senilai '.$formatRupiah(abs($settlingBalance)).'.',
                'returned' => 'Dicatat pengeluaran "Pengembalian sisa uang pegangan ECF '.$settling->code.'" senilai '.$formatRupiah($settlingBalance).'.',
                'carried_forward' => 'Tidak ada transaksi baru. Sisa '.$formatRupiah($settlingBalance).' jadi baris pembuka laporan berikutnya untuk proyek yang sama.',
                'balanced' => 'Debet dan kredit sudah seimbang, laporan langsung selesai.',
            ];
            $optionLabels = [
                'reimbursed' => 'Kantor mengganti kekurangan',
                'returned' => 'Dikembalikan ke kantor',
                'carried_forward' => 'Dibawa ke periode berikutnya',
                'balanced' => 'Selesai (sisa nol)',
            ];
        @endphp
        <div class="fixed inset-0 z-40 flex items-end justify-center bg-black/40 sm:items-center" wire:click.self="closeSettlement">
            <div class="max-h-[90vh] w-full max-w-sm overflow-y-auto rounded-t-box border border-base-300 bg-base-100 p-5 sm:rounded-box" role="dialog" aria-labelledby="settlement-title">
                <div class="mb-4 flex items-start justify-between gap-2">
                    <div>
                        <p class="label-struk">Selesaikan laporan</p>
                        <h2 id="settlement-title" class="mt-1 text-lg font-semibold">{{ $settling->code }}</h2>
                    </div>
                    <button type="button" wire:click="closeSettlement" class="btn btn-ghost btn-sm btn-square text-neutral" aria-label="Tutup">
                        <i data-lucide="x" class="size-4"></i>
                    </button>
                </div>

                <div class="mb-4 flex items-baseline gap-2 rounded-field border border-base-300 p-3">
                    <p class="label-struk shrink-0">{{ $settlingBalance < 0 ? 'Kurang' : 'Sisa' }}</p>
                    <x-ledger-leader />
                    <p @class(['rupiah shrink-0 text-lg font-semibold', 'text-error' => $settlingBalance < 0, 'text-success' => $settlingBalance > 0])>{{ $formatRupiah($settlingBalance) }}</p>
                </div>

                <form wire:submit="settle" class="space-y-3">
                    <fieldset class="space-y-2">
                        <legend class="sr-only">Cara penyelesaian</legend>
                        @foreach ($settlement['options'] as $option)
                            <label class="flex cursor-pointer items-start gap-3 rounded-field border border-base-300 p-3 has-checked:border-primary">
                                <input type="radio" wire:model="settlementChoice" value="{{ $option->value }}" class="radio radio-primary radio-sm mt-0.5">
                                <span>
                                    <span class="block text-sm font-medium">{{ $optionLabels[$option->value] }}</span>
                                    <span class="block text-xs text-neutral">{{ $optionDescriptions[$option->value] }}</span>
                                </span>
                            </label>
                        @endforeach
                    </fieldset>

                    <div class="flex gap-2 border-t border-base-300 pt-4">
                        <button type="button" wire:click="closeSettlement" class="btn btn-outline flex-1 border-base-300">Batal</button>
                        <button type="submit" class="btn btn-primary flex-1" wire:loading.attr="disabled" wire:target="settle">
                            <span wire:loading.remove wire:target="settle">Selesaikan</span>
                            <span wire:loading wire:target="settle" class="loading loading-spinner loading-sm"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if ($showProjectForm)
        <div class="fixed inset-0 z-40 flex items-end justify-center bg-black/40 sm:items-center" wire:click.self="closeProjectForm">
            <div class="max-h-[90vh] w-full max-w-sm overflow-y-auto rounded-t-box border border-base-300 bg-base-100 p-5 sm:rounded-box">
                <div class="mb-4 flex items-start justify-between gap-2">
                    <div>
                        <p class="label-struk">{{ $editingProjectId ? 'Ubah proyek' : 'Proyek baru' }}</p>
                        <h2 class="mt-1 text-lg font-semibold">{{ $editingProjectId ? 'Ubah' : 'Tambah' }} Proyek</h2>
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

    @if ($showExportForm)
        <div class="fixed inset-0 z-40 flex items-end justify-center bg-black/40 sm:items-center" wire:click.self="closeExportForm">
            <div class="max-h-[90vh] w-full max-w-sm overflow-y-auto rounded-t-box border border-base-300 bg-base-100 p-5 sm:rounded-box">
                <div class="mb-4 flex items-start justify-between gap-2">
                    <div>
                        <p class="label-struk">Ekspor Excel</p>
                        <h2 class="mt-1 text-lg font-semibold">Rekap Proyek</h2>
                        <p class="text-xs text-neutral">Pemasukan dan pengeluaran proyek dipisah per sheet.</p>
                    </div>
                    <button type="button" wire:click="closeExportForm" class="btn btn-ghost btn-sm btn-square text-neutral" aria-label="Tutup">
                        <i data-lucide="x" class="size-4"></i>
                    </button>
                </div>

                <form method="GET" action="{{ route('reimburse.ekspor-excel') }}" class="space-y-3" x-on:submit="$wire.closeExportForm()">
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend">Proyek</legend>
                        <select name="project_id" wire:model="exportProjectId" class="select w-full">
                            <option value="">Semua proyek</option>
                            @foreach ($this->projects as $project)
                                <option value="{{ $project->id }}">{{ $project->optionLabel() }}{{ $project->is_active ? '' : ' (arsip)' }}</option>
                            @endforeach
                        </select>
                    </fieldset>

                    <div class="grid grid-cols-2 gap-2">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend">Dari tanggal</legend>
                            <input type="date" name="start_date" wire:model="exportStartDate" class="input w-full" required>
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend">Sampai tanggal</legend>
                            <input type="date" name="end_date" wire:model="exportEndDate" class="input w-full" required>
                        </fieldset>
                    </div>

                    <div class="flex gap-2 border-t border-base-300 pt-4">
                        <button type="button" wire:click="closeExportForm" class="btn btn-outline flex-1 border-base-300">Batal</button>
                        <button type="submit" class="btn btn-primary flex-1">
                            <i data-lucide="download" class="size-4"></i>
                            Unduh
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

</div>
