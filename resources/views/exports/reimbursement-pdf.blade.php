@php
    $rupiah = fn (int $amount): string => \App\Services\Format\Rupiah::format($amount);
    $fontUrl = fn (string $file): string => 'file://'.str_replace(DIRECTORY_SEPARATOR, '/', resource_path('fonts/'.$file));
    $reimbursement = $report->reimbursement;
    $singleProject = $report->singleProject();
    $showProject = $report->showsProjectColumn();
    $attachments = $report->receiptAttachments();
    $columnCount = $showProject ? 6 : 5;
    $rowNumber = 0;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Laporan Reimburse {{ $reimbursement->code }}</title>
    <style>
        @font-face { font-family: 'IBM Plex Sans'; font-weight: normal; font-style: normal; src: url('{{ $fontUrl('IBMPlexSans-Regular.ttf') }}') format('truetype'); }
        @font-face { font-family: 'IBM Plex Sans'; font-weight: bold; font-style: normal; src: url('{{ $fontUrl('IBMPlexSans-Bold.ttf') }}') format('truetype'); }
        @font-face { font-family: 'IBM Plex Mono'; font-weight: normal; font-style: normal; src: url('{{ $fontUrl('IBMPlexMono-Medium.ttf') }}') format('truetype'); }

        @page { margin: 32px 36px; }
        * { font-family: 'IBM Plex Sans', 'DejaVu Sans', sans-serif; }
        body { font-size: 10px; color: #16181d; }
        h1 { font-size: 18px; margin: 0; letter-spacing: 1px; }
        h2 { font-size: 9px; margin: 20px 0 8px; color: #5f6368; font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; font-weight: normal; letter-spacing: 1px; }
        .mono, .amount { font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; }
        .muted { color: #5f6368; }
        .header { border-bottom: 1px solid #16181d; padding-bottom: 10px; margin-bottom: 14px; }
        .header table, .meta, .signatures { width: 100%; }
        .meta td { padding: 2px 0; vertical-align: top; }
        .meta .label { width: 110px; color: #5f6368; font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; font-size: 8px; padding-top: 3px; }
        table.list { width: 100%; border-collapse: collapse; }
        table.list th { border-bottom: 1px solid #16181d; text-align: left; font-size: 8px; color: #5f6368; padding: 6px 8px; font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; font-weight: normal; }
        table.list td { border-bottom: 1px dotted #c9c6bd; padding: 6px 8px; vertical-align: top; }
        table.list tr.group td { border-bottom: 1px solid #e4e2db; background: #f6f5f1; font-weight: bold; padding-top: 8px; }
        table.list tr.subtotal td { border-bottom: 1px solid #c9c6bd; color: #5f6368; }
        table.list tr.total td { border-top: 1px solid #16181d; border-bottom: 3px double #16181d; font-weight: bold; font-size: 11px; padding: 8px; }
        .right, table.list th.right { text-align: right; }
        .nowrap { white-space: nowrap; }
        .terbilang { margin-top: 8px; padding: 8px 10px; border: 1px dashed #c9c6bd; border-radius: 6px; }
        .signatures { margin-top: 36px; page-break-inside: avoid; }
        .signatures td { width: 50%; text-align: center; vertical-align: top; padding: 0 20px; }
        .signature-space { height: 64px; }
        .signature-line { border-top: 1px solid #16181d; padding-top: 4px; font-weight: bold; }
        .signature-blank { border-top: 1px solid #16181d; height: 14px; }
        .attachment { page-break-before: always; }
        .attachment .photo { text-align: center; margin: 10px 0; }
        .attachment .photo img { max-width: 100%; max-height: 520px; border: 1px solid #e4e2db; }
        .cancelled-stamp { display: inline-block; border: 2px solid #c0352b; color: #c0352b; font-weight: bold; font-size: 16px; letter-spacing: 3px; padding: 3px 12px; margin-top: 6px; }
        .cancelled-note { margin-bottom: 12px; padding: 8px 10px; border: 1px solid #c0352b; color: #c0352b; border-radius: 6px; }
        .footer { position: fixed; bottom: -16px; left: 0; right: 0; font-size: 8px; color: #5f6368; text-align: center; }
    </style>
</head>
<body>
    <div class="footer">{{ $reimbursement->code }}{{ $reimbursement->isCancelled() ? ' (DIBATALKAN)' : '' }} &middot; Dibuat dengan Kasku AI &middot; {{ $generatedAt->translatedFormat('d F Y H:i') }}</div>

    <div class="header">
        <table>
            <tr>
                <td>
                    <h1>LAPORAN REIMBURSE</h1>
                    <div class="mono muted" style="margin-top: 2px;">{{ $reimbursement->code }}</div>
                    @if ($reimbursement->isCancelled())
                        <div class="cancelled-stamp">DIBATALKAN</div>
                    @endif
                </td>
                <td class="right muted" style="vertical-align: top;">
                    Tanggal pengajuan<br>
                    <span style="color: #16181d;">{{ $reimbursement->submitted_at?->translatedFormat('d F Y') ?? '-' }}</span>
                </td>
            </tr>
        </table>
    </div>

    @if ($reimbursement->isCancelled())
        <div class="cancelled-note">
            Pengajuan ini DIBATALKAN pada {{ $reimbursement->cancelled_at->translatedFormat('d F Y H:i') }} dan tidak berlaku untuk diajukan. Rincian di bawah adalah isi pengajuan saat dibatalkan.
        </div>
    @endif

    <table class="meta">
        <tr><td class="label">NAMA</td><td>{{ $user->name }}</td></tr>
        <tr><td class="label">JABATAN/DIVISI</td><td>{{ $user->position ?: '-' }}</td></tr>
        <tr><td class="label">PERUSAHAAN</td><td>{{ $user->company_name ?: '-' }}</td></tr>
        @if ($singleProject)
            <tr>
                <td class="label">PROYEK</td>
                <td>{{ $singleProject->name }}@if ($singleProject->clientAndCode()) <span class="muted">({{ $singleProject->clientAndCode() }})</span>@endif</td>
            </tr>
        @endif
    </table>

    <h2>RINCIAN PENGELUARAN ({{ $report->transactions()->count() }} TRANSAKSI)</h2>

    <table class="list">
        <thead>
            <tr>
                <th style="width: 24px;">NO</th>
                <th>TANGGAL</th>
                @if ($showProject)
                    <th>PROYEK</th>
                @endif
                <th>KEPERLUAN</th>
                <th>KATEGORI</th>
                <th class="right">NOMINAL</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($report->groups as $group)
                @if ($showProject)
                    <tr class="group">
                        <td colspan="{{ $columnCount }}">
                            {{ $group['label'] }}@if ($group['project']?->clientAndCode()) <span class="muted" style="font-weight: normal;">&middot; {{ $group['project']->clientAndCode() }}</span>@endif
                        </td>
                    </tr>
                @endif
                @foreach ($group['transactions'] as $transaction)
                    @php $rowNumber++; @endphp
                    <tr>
                        <td class="mono">{{ $rowNumber }}</td>
                        <td class="nowrap mono">{{ $transaction->transaction_date->translatedFormat('d M Y') }}</td>
                        @if ($showProject)
                            <td>{{ $group['label'] }}</td>
                        @endif
                        <td>{{ $transaction->description ?: $transaction->category?->name ?? '-' }}@if ($transaction->hasReceiptPhoto()) <span class="muted">(struk terlampir)</span>@endif</td>
                        <td>{{ $transaction->category?->name ?? '-' }}</td>
                        <td class="right nowrap amount">{{ $rupiah($transaction->amount) }}</td>
                    </tr>
                @endforeach
                @if ($showProject)
                    <tr class="subtotal">
                        <td colspan="{{ $columnCount - 1 }}" class="right">Subtotal {{ $group['label'] }}</td>
                        <td class="right nowrap amount">{{ $rupiah($group['subtotal']) }}</td>
                    </tr>
                @endif
            @endforeach
            <tr class="total">
                <td colspan="{{ $columnCount - 1 }}" class="right">TOTAL KESELURUHAN</td>
                <td class="right nowrap amount">{{ $rupiah($report->total) }}</td>
            </tr>
        </tbody>
    </table>

    <div class="terbilang"><span class="muted">Terbilang:</span> <em>{{ \App\Services\Format\Terbilang::rupiah($report->total) }}</em></div>

    @if (filled($reimbursement->note))
        <p class="muted" style="margin-top: 10px;">Catatan: {{ $reimbursement->note }}</p>
    @endif

    <table class="signatures">
        <tr>
            <td>
                <div class="muted">Diajukan oleh</div>
                <div class="signature-space"></div>
                <div class="signature-line">{{ $user->name }}</div>
                @if ($user->position)
                    <div class="muted">{{ $user->position }}</div>
                @endif
            </td>
            <td>
                <div class="muted">Disetujui oleh</div>
                <div class="signature-space"></div>
                @if (filled($user->supervisor_name))
                    <div class="signature-line">{{ $user->supervisor_name }}</div>
                @else
                    <div class="signature-blank"></div>
                @endif
            </td>
        </tr>
    </table>

    @foreach ($attachments as $attachment)
        @php $transaction = $attachment['transaction']; @endphp
        <div class="attachment">
            <h2 style="margin-top: 0;">LAMPIRAN {{ $loop->iteration }} &middot; STRUK TRANSAKSI NO {{ $attachment['number'] }}</h2>
            <table class="meta">
                <tr><td class="label">KEPERLUAN</td><td>{{ $transaction->description ?: $transaction->category?->name ?? '-' }}</td></tr>
                <tr><td class="label">TANGGAL</td><td>{{ $transaction->transaction_date->translatedFormat('d F Y') }}</td></tr>
                @if ($transaction->project)
                    <tr><td class="label">PROYEK</td><td>{{ $transaction->project->name }}</td></tr>
                @endif
                <tr><td class="label">NOMINAL</td><td class="amount">{{ $rupiah($transaction->amount) }}</td></tr>
            </table>

            <div class="photo"><img src="{{ $attachment['image'] }}" alt="Foto struk"></div>

            @if ($transaction->items->isNotEmpty())
                <table class="list">
                    <thead>
                        <tr>
                            <th>BARANG</th>
                            <th class="right">QTY</th>
                            <th class="right">HARGA SATUAN</th>
                            <th class="right">SUBTOTAL</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($transaction->items as $item)
                            <tr>
                                <td>{{ $item->name }}</td>
                                <td class="right mono">{{ $item->formattedQuantity() ?? '-' }}</td>
                                <td class="right nowrap amount">{{ $item->unit_price !== null ? $rupiah($item->unit_price) : '-' }}</td>
                                <td class="right nowrap amount">{{ $rupiah($item->subtotal) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    @endforeach
</body>
</html>
