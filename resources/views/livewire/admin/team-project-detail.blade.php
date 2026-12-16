@php
    $formatRupiah = fn (int $amount): string => \App\Services\Format\Rupiah::format($amount);
    $project = $this->project;
    $summaries = $this->summaries;
    $totals = $this->totals;
    $people = $summaries->pluck('user');
    $exportQuery = array_filter(['dari' => $startDate, 'sampai' => $endDate], 'filled');
    $hasFilters = $memberFilter !== '' || $startDate !== '' || $endDate !== '';
@endphp

<div class="space-y-4 lg:space-y-6">
    <div class="flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
        <div class="min-w-0">
            <a href="{{ route('admin.proyek') }}" wire:navigate class="mb-2 inline-flex items-center gap-1 text-xs text-neutral hover:text-base-content">
                <i data-lucide="chevron-left" class="size-3.5"></i>
                Proyek Tim
            </a>
            <div class="flex flex-wrap items-center gap-2">
                <h1 class="text-xl font-bold tracking-tight lg:text-2xl">{{ $project->name }}</h1>
                <span class="label-struk rounded-selector border border-primary/40 bg-primary/10 px-1.5 text-[0.625rem] text-primary">Tim</span>
                @unless ($project->is_active)
                    <span class="label-struk rounded-selector border border-base-300 px-1.5 text-[0.625rem]">Arsip</span>
                @endunless
            </div>
            <p class="text-sm text-neutral">{{ $project->clientAndCode() ?? 'Tanpa client/kode' }} &middot; hanya-baca, transaksi anggota tidak bisa diubah dari sini.</p>
        </div>

        <a href="{{ route('admin.proyek.rekap-excel', [$project, ...$exportQuery]) }}" class="btn btn-primary btn-sm" download>
            <i data-lucide="file-spreadsheet" class="size-4"></i>
            Unduh Rekap Excel
        </a>
    </div>

    {{-- Filter --}}
    <div class="grid grid-cols-2 gap-2 rounded-box border border-base-300 bg-base-100 p-3 lg:flex lg:flex-wrap lg:items-end lg:p-4">
        <label class="col-span-2 lg:w-56">
            <span class="label-struk mb-1 block">Anggota</span>
            <select wire:model.live="memberFilter" class="select select-sm w-full" aria-label="Filter anggota">
                <option value="">Semua anggota</option>
                @foreach ($people as $person)
                    <option value="{{ $person->id }}">{{ $person->name }}{{ $person->getAttribute('is_member') ? '' : ' (dikeluarkan)' }}</option>
                @endforeach
            </select>
        </label>
        <label>
            <span class="label-struk mb-1 block">Dari tanggal</span>
            <input type="date" wire:model.live="startDate" class="input input-sm w-full" aria-label="Dari tanggal">
        </label>
        <label>
            <span class="label-struk mb-1 block">Sampai tanggal</span>
            <input type="date" wire:model.live="endDate" class="input input-sm w-full" aria-label="Sampai tanggal">
        </label>
        @if ($hasFilters)
            <button type="button" wire:click="resetFilters" class="btn btn-ghost btn-sm col-span-2 text-neutral lg:col-span-1">
                <i data-lucide="x" class="size-4"></i>
                Reset filter
            </button>
        @endif
        <p class="col-span-2 text-xs text-neutral lg:ml-auto lg:self-center">Periode: {{ $this->report->rangeLabel() }}</p>
    </div>

    <div class="space-y-4 lg:grid lg:grid-cols-5 lg:items-start lg:gap-6 lg:space-y-0">
        <div class="space-y-4 lg:col-span-3 lg:space-y-6">
            {{-- Ringkasan per anggota --}}
            <section class="card border border-base-300 bg-base-100" aria-labelledby="ringkasan-title" data-team-summary>
                <div class="card-body gap-3">
                    <p id="ringkasan-title" class="flex items-center gap-2 text-sm font-semibold">
                        <i data-lucide="wallet" class="size-4"></i>
                        Ringkasan per anggota
                    </p>

                    <div class="grid grid-cols-1 gap-1.5 sm:grid-cols-3 sm:gap-2 sm:text-center" data-team-totals>
                        <div class="flex min-w-0 items-baseline justify-between gap-2 rounded-field border border-base-300 px-3 py-2 sm:block sm:p-2">
                            <p class="label-struk grow-0">Kredit</p>
                            <p class="rupiah grow-0 text-sm font-semibold sm:whitespace-normal sm:[overflow-wrap:anywhere] text-success">{{ $formatRupiah($totals['credit']) }}</p>
                        </div>
                        <div class="flex min-w-0 items-baseline justify-between gap-2 rounded-field border border-base-300 px-3 py-2 sm:block sm:p-2">
                            <p class="label-struk grow-0">Debet</p>
                            <p class="rupiah grow-0 text-sm font-semibold sm:whitespace-normal sm:[overflow-wrap:anywhere] text-error">{{ $formatRupiah($totals['debit']) }}</p>
                        </div>
                        <div class="flex min-w-0 items-baseline justify-between gap-2 rounded-field border border-base-300 px-3 py-2 sm:block sm:p-2">
                            <p class="label-struk grow-0">Sisa tim</p>
                            <p @class(['rupiah grow-0 text-sm font-semibold sm:whitespace-normal sm:[overflow-wrap:anywhere]', 'text-error' => $totals['balance'] < 0, 'text-success' => $totals['balance'] > 0])>{{ $formatRupiah($totals['balance']) }}</p>
                        </div>
                    </div>

                    @if ($summaries->isEmpty())
                        <p class="rounded-field border border-dashed border-base-300 p-4 text-center text-xs text-neutral">Belum ada anggota. Tambahkan anggota dengan email akun Kasku mereka.</p>
                    @else
                        <div class="divide-y divide-base-300">
                            @foreach ($summaries as $summary)
                                <div wire:key="summary-{{ $summary['user']->id }}" class="py-2.5 first:pt-0 last:pb-0" data-member-summary="{{ $summary['user']->id }}">
                                    <div class="flex w-full items-baseline gap-2">
                                        <p class="min-w-0 grow-0 truncate text-sm font-medium">
                                            {{ $summary['user']->name }}
                                            @unless ($summary['is_member'])
                                                <span class="label-struk ml-1 rounded-selector border border-base-300 px-1.5 text-[0.625rem]">Dikeluarkan</span>
                                            @endunless
                                        </p>
                                        <x-ledger-leader />
                                        <p @class([
                                            'rupiah shrink-0 grow-0 text-right text-sm font-semibold',
                                            'text-error' => $summary['balance'] < 0,
                                            'text-success' => $summary['balance'] > 0,
                                        ])>Sisa {{ $formatRupiah($summary['balance']) }}</p>
                                    </div>
                                    <p class="mt-0.5 flex flex-wrap justify-end gap-x-1.5 text-right text-xs text-neutral" data-member-breakdown>
                                        <span class="rupiah">Kredit {{ $formatRupiah($summary['credit']) }}</span>
                                        <span aria-hidden="true">&middot;</span>
                                        <span class="rupiah">Debet {{ $formatRupiah($summary['debit']) }}</span>
                                        <span aria-hidden="true">&middot;</span>
                                        <span>{{ $summary['count'] }} transaksi</span>
                                    </p>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>

            {{-- Transaksi proyek --}}
            <section class="card border border-base-300 bg-base-100" aria-labelledby="transaksi-title">
                <div class="card-body gap-3">
                    <p id="transaksi-title" class="flex items-center gap-2 text-sm font-semibold">
                        <i data-lucide="receipt" class="size-4"></i>
                        Transaksi proyek
                    </p>

                    @if ($this->transactions->isEmpty())
                        <div class="flex flex-col items-center gap-2 rounded-field border border-dashed border-base-300 py-10 text-center text-neutral">
                            <i data-lucide="inbox" class="size-8"></i>
                            <p class="text-sm">Belum ada transaksi proyek{{ $hasFilters ? ' di filter ini' : '' }}.</p>
                        </div>
                    @else
                        <div class="divide-y divide-base-300">
                            @foreach ($this->transactions as $transaction)
                                @php
                                    $isExpense = $transaction->type === \App\TransactionType::Pengeluaran;
                                    $status = $this->statusLabel($transaction);
                                @endphp
                                <div wire:key="trx-{{ $transaction->id }}" class="py-2.5" data-admin-transaction="{{ $transaction->id }}">
                                    <div class="flex w-full items-baseline gap-2">
                                        <p class="min-w-0 grow-0 truncate text-sm font-medium">{{ $transaction->description ?: $transaction->category?->name }}</p>
                                        <x-ledger-leader />
                                        <p @class(['rupiah shrink-0 grow-0 text-right text-sm', 'text-error' => $isExpense, 'text-success' => ! $isExpense])>
                                            {{ $isExpense ? 'Debet' : 'Kredit' }} {{ $formatRupiah($transaction->amount) }}
                                        </p>
                                    </div>
                                    <div class="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-neutral">
                                        <span>{{ $transaction->transaction_date->translatedFormat('d M Y') }}</span>
                                        <span>&middot; {{ $transaction->user?->name }}</span>
                                        <span @class([
                                            'rounded-selector border px-1.5 py-0.5 text-[0.6875rem] font-medium',
                                            'border-warning/50 text-warning' => $status === 'Diajukan',
                                            'border-success/50 text-success' => $status === 'Selesai',
                                            'border-base-300 text-neutral' => ! in_array($status, ['Diajukan', 'Selesai'], true),
                                        ])>{{ $status }}</span>
                                        @if ($isExpense && ! $transaction->hasReceiptPhoto())
                                            <span class="rounded-selector border border-warning/50 px-1.5 py-0.5 text-[0.6875rem] font-medium text-warning">no struk</span>
                                        @endif
                                        @if ($transaction->hasReceiptPhoto())
                                            <a href="{{ route('struk.foto', $transaction) }}" target="_blank" rel="noopener" class="link link-primary inline-flex items-center gap-1 font-medium">
                                                <i data-lucide="image" class="size-3"></i>
                                                Lihat struk
                                            </a>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        <div>{{ $this->transactions->links() }}</div>
                    @endif
                </div>
            </section>
        </div>

        <div class="space-y-4 lg:col-span-2 lg:space-y-6">
            {{-- Pengajuan --}}
            <section class="card border border-base-300 bg-base-100" aria-labelledby="pengajuan-title">
                <div class="card-body gap-3">
                    <p id="pengajuan-title" class="flex items-center gap-2 text-sm font-semibold">
                        <i data-lucide="file-text" class="size-4"></i>
                        Pengajuan anggota
                    </p>

                    @if ($this->reimbursements->isEmpty())
                        <p class="rounded-field border border-dashed border-base-300 p-4 text-center text-xs text-neutral">Belum ada pengajuan untuk proyek ini.</p>
                    @else
                        <div class="space-y-3">
                            @foreach ($this->reimbursements as $reimbursement)
                                @php
                                    $history = $reimbursement->historySummary();
                                    $isCancelled = $reimbursement->isCancelled();
                                @endphp
                                <div wire:key="reimbursement-{{ $reimbursement->id }}" @class(['rounded-field border border-base-300 p-3', 'bg-base-200/60 text-neutral' => $isCancelled]) data-admin-reimbursement="{{ $reimbursement->id }}">
                                    <div class="flex items-start justify-between gap-2">
                                        <div class="min-w-0">
                                            <p @class(['rupiah text-sm font-semibold', 'line-through' => $isCancelled])>{{ $reimbursement->code }}</p>
                                            <p class="truncate text-xs text-neutral">{{ $reimbursement->user?->name }} &middot; {{ $reimbursement->submitted_at?->translatedFormat('d M Y') ?? '-' }}</p>
                                        </div>
                                        <span @class([
                                            'shrink-0 rounded-selector border px-2 py-0.5 text-xs font-medium',
                                            'border-base-300 bg-base-200 text-neutral' => $isCancelled,
                                            'border-success/50 text-success' => ! $isCancelled && $reimbursement->isSettled(),
                                            'border-warning/50 text-warning' => ! $isCancelled && ! $reimbursement->isSettled(),
                                        ])>{{ $reimbursement->status()->label() }}</span>
                                    </div>
                                    <div class="mt-2 flex w-full items-baseline gap-2 text-xs">
                                        <p class="label-struk shrink-0 grow-0">Total debet</p>
                                        <x-ledger-leader />
                                        <p class="rupiah shrink-0 grow-0 text-right font-semibold">{{ $formatRupiah($history['debit']) }}</p>
                                    </div>
                                    <div class="flex w-full items-baseline gap-2 text-xs text-neutral">
                                        <p class="shrink-0 grow-0">Sisa</p>
                                        <x-ledger-leader />
                                        <p class="rupiah shrink-0 grow-0 text-right">{{ $formatRupiah($history['balance']) }}</p>
                                    </div>
                                    <div class="mt-3 grid grid-cols-2 gap-2 border-t border-dashed border-base-content/30 pt-3">
                                        <a href="{{ route('reimburse.excel', $reimbursement) }}" class="btn btn-outline btn-xs border-base-300" download>
                                            <i data-lucide="file-spreadsheet" class="size-3.5"></i>
                                            Unduh Excel
                                        </a>
                                        <a href="{{ route('reimburse.pdf', $reimbursement) }}" class="btn btn-outline btn-xs border-base-300" download>
                                            <i data-lucide="file-text" class="size-3.5"></i>
                                            Unduh PDF
                                        </a>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>

            {{-- Anggota --}}
            <section class="card border border-base-300 bg-base-100" aria-labelledby="anggota-title">
                <div class="card-body gap-3">
                    <p id="anggota-title" class="flex items-center gap-2 text-sm font-semibold">
                        <i data-lucide="users" class="size-4"></i>
                        Anggota ({{ $this->members->count() }})
                    </p>

                    <form wire:submit="addMember" class="space-y-1">
                        <div class="flex gap-2">
                            <input type="email" wire:model="memberEmail" maxlength="255" class="input input-sm min-w-0 flex-1" placeholder="Email akun Kasku" aria-label="Email anggota baru">
                            <button type="submit" class="btn btn-primary btn-sm" wire:loading.attr="disabled" wire:target="addMember">
                                <i data-lucide="user-plus" class="size-4"></i>
                                Tambah
                            </button>
                        </div>
                        @error('memberEmail')
                            <p class="text-xs text-error">{{ $message }}</p>
                        @enderror
                    </form>

                    @if ($this->members->isEmpty())
                        <p class="rounded-field border border-dashed border-base-300 p-4 text-center text-xs text-neutral">Belum ada anggota.</p>
                    @else
                        <div class="divide-y divide-base-300">
                            @foreach ($this->members as $member)
                                <div wire:key="member-{{ $member->id }}" class="flex items-center gap-2 py-2.5 first:pt-0 last:pb-0">
                                    <div class="min-w-0 flex-1">
                                        <p class="truncate text-sm font-medium">{{ $member->name }}</p>
                                        <p class="truncate text-xs text-neutral">{{ $member->email }}</p>
                                    </div>
                                    <button
                                        type="button"
                                        wire:click="removeMember({{ $member->id }})"
                                        wire:confirm="Keluarkan {{ $member->name }} dari proyek ini? Transaksi lamanya tetap ada di rekap."
                                        class="btn btn-ghost btn-xs btn-square text-error"
                                        aria-label="Keluarkan {{ $member->name }}"
                                    >
                                        <i data-lucide="user-minus" class="size-3.5"></i>
                                    </button>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </section>
        </div>
    </div>
</div>
