@php
    $amount = fn (?int $value): string => $value === null ? '' : ($value < 0 ? '-' : '').number_format(abs($value), 0, ',', '.');
    $fontUrl = fn (string $file): string => 'file://'.str_replace(DIRECTORY_SEPARATOR, '/', resource_path('fonts/'.$file));
    $reimbursement = $report->reimbursement;
    $attachments = $report->receiptAttachments();
    $periodLabel = $report->periodLabel();
    $profile = array_filter([$user->name, $user->position, $user->company_name], 'filled');
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Expense {{ $reimbursement->code }}</title>
    <style>
        @font-face { font-family: 'IBM Plex Sans'; font-weight: normal; font-style: normal; src: url('{{ $fontUrl('IBMPlexSans-Regular.ttf') }}') format('truetype'); }
        @font-face { font-family: 'IBM Plex Sans'; font-weight: bold; font-style: normal; src: url('{{ $fontUrl('IBMPlexSans-Bold.ttf') }}') format('truetype'); }
        @font-face { font-family: 'IBM Plex Mono'; font-weight: normal; font-style: normal; src: url('{{ $fontUrl('IBMPlexMono-Medium.ttf') }}') format('truetype'); }

        @page { margin: 32px 36px; }
        * { font-family: 'IBM Plex Sans', 'DejaVu Sans', sans-serif; }
        body { font-size: 10px; color: #16181d; }
        h1 { font-size: 16px; margin: 0; letter-spacing: 1px; text-align: center; }
        h2 { font-size: 9px; margin: 0 0 8px; color: #5f6368; font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; font-weight: normal; letter-spacing: 1px; }
        .mono, .amount { font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; }
        .muted { color: #5f6368; }
        .header { margin-bottom: 12px; }
        .meta { width: 100%; margin-top: 12px; }
        .meta td { padding: 2px 0; vertical-align: top; }
        .meta .right { text-align: right; }
        .profile { margin-top: 2px; font-size: 9px; }
        table.expense { width: 100%; border-collapse: collapse; }
        table.expense th, table.expense td { border: 1px solid #16181d; padding: 5px 6px; vertical-align: top; }
        table.expense th { font-weight: bold; text-align: center; background: #f6f5f1; }
        table.expense tr.total td { font-weight: bold; }
        .center { text-align: center; }
        .right { text-align: right; }
        .nowrap { white-space: nowrap; }
        .terbilang { margin-top: 8px; padding: 8px 10px; border: 1px dashed #c9c6bd; border-radius: 6px; }
        .shortfall { color: #c0352b; }
        .signatures { width: 100%; margin-top: 32px; page-break-inside: avoid; }
        .signatures td { width: 50%; text-align: center; vertical-align: top; padding: 0 20px; }
        .signature-space { height: 60px; }
        .signature-line { border-top: 1px solid #16181d; padding-top: 4px; font-weight: bold; }
        .signature-blank { border-top: 1px solid #16181d; height: 14px; }
        .attachment { page-break-before: always; }
        .attachment .photo { text-align: center; margin: 10px 0; }
        .attachment .photo img { max-width: 100%; max-height: 520px; border: 1px solid #e4e2db; }
        table.list { width: 100%; border-collapse: collapse; }
        table.list th { border-bottom: 1px solid #16181d; text-align: left; font-size: 8px; color: #5f6368; padding: 6px 8px; font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; font-weight: normal; }
        table.list td { border-bottom: 1px dotted #c9c6bd; padding: 6px 8px; vertical-align: top; }
        .attachment-meta td { padding: 2px 0; }
        .attachment-meta .label { width: 110px; color: #5f6368; font-family: 'IBM Plex Mono', 'DejaVu Sans Mono', monospace; font-size: 8px; padding-top: 3px; }
        .cancelled-stamp { display: inline-block; border: 2px solid #c0352b; color: #c0352b; font-weight: bold; font-size: 16px; letter-spacing: 3px; padding: 3px 12px; margin-top: 6px; }
        .cancelled-note { margin-bottom: 12px; padding: 8px 10px; border: 1px solid #c0352b; color: #c0352b; border-radius: 6px; }
        .footer { position: fixed; bottom: -16px; left: 0; right: 0; font-size: 8px; color: #5f6368; text-align: center; }
    </style>
</head>
<body>
    <div class="footer">ECF {{ $reimbursement->code }}{{ $reimbursement->isCancelled() ? ' (DIBATALKAN)' : '' }} &middot; Dibuat dengan Kasku AI &middot; {{ $generatedAt->translatedFormat('d F Y H:i') }}</div>

    @foreach ($report->sections as $section)
        <div class="section" @if (! $loop->first) style="page-break-before: always;" @endif>
            <div class="header">
                <h1>{{ $report->title($section) }}</h1>
                @if ($reimbursement->isCancelled())
                    <div style="text-align: center;"><div class="cancelled-stamp">DIBATALKAN</div></div>
                @endif

                <table class="meta">
                    <tr>
                        <td>ECF No. : <span class="mono">{{ $reimbursement->code }}</span></td>
                        <td class="right">Date : <span class="mono">{{ ($reimbursement->submitted_at ?? $generatedAt)->format('d-m-y') }}</span></td>
                    </tr>
                    <tr>
                        <td colspan="2">Periode : {{ $periodLabel }}</td>
                    </tr>
                </table>
                @if ($profile !== [])
                    <div class="profile muted">{{ implode(' · ', $profile) }}</div>
                @endif
            </div>

            @if ($loop->first && $reimbursement->isCancelled())
                <div class="cancelled-note">
                    Pengajuan ini DIBATALKAN pada {{ $reimbursement->cancelled_at->translatedFormat('d F Y H:i') }} dan tidak berlaku untuk diajukan. Rincian di bawah adalah isi pengajuan saat dibatalkan.
                </div>
            @endif

            <table class="expense">
                <thead>
                    <tr>
                        <th style="width: 28px;">NO.</th>
                        <th>URAIAN</th>
                        <th style="width: 64px;">TANGGAL</th>
                        <th style="width: 86px;">DEBET</th>
                        <th style="width: 86px;">KREDIT</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($section['rows'] as $row)
                        <tr>
                            <td class="center mono">{{ $row['number'] }}</td>
                            <td>{{ $row['description'] }}</td>
                            <td class="center mono nowrap">{{ $row['date']?->format('d-m-y') }}</td>
                            <td class="right amount nowrap">{{ $amount($row['debit']) }}</td>
                            <td class="right amount nowrap">{{ $amount($row['credit']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="total">
                        <td></td>
                        <td colspan="2" class="center">TOTAL</td>
                        <td class="right amount nowrap">{{ $amount($section['debit']) }}</td>
                        <td class="right amount nowrap">{{ $amount($section['credit']) }}</td>
                    </tr>
                    <tr class="total">
                        <td></td>
                        <td colspan="2" class="center">SISA</td>
                        <td></td>
                        <td @class(['right amount nowrap', 'shortfall' => $section['balance'] < 0])>{{ $amount($section['balance']) }}</td>
                    </tr>
                </tbody>
            </table>

            <div class="terbilang">
                <span class="muted">{{ $section['balance'] < 0 ? 'Kurang' : 'Sisa' }}:</span>
                <em>{{ \App\Services\Format\Terbilang::convert(abs($section['balance'])) }} rupiah</em>
            </div>

            @if ($loop->last)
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
            @endif
        </div>
    @endforeach

    @foreach ($attachments as $attachment)
        @php $transaction = $attachment['transaction']; @endphp
        <div class="attachment">
            <h2>LAMPIRAN {{ $loop->iteration }} &middot; STRUK BARIS NO {{ $attachment['number'] }}{{ $report->sections->count() > 1 ? ' ('.$attachment['section'].')' : '' }}</h2>
            <table class="attachment-meta">
                <tr><td class="label">URAIAN</td><td>{{ $transaction->description ?: $transaction->category?->name ?? '-' }}</td></tr>
                <tr><td class="label">TANGGAL</td><td>{{ $transaction->transaction_date->translatedFormat('d F Y') }}</td></tr>
                @if ($transaction->project)
                    <tr><td class="label">PROYEK</td><td>{{ $transaction->project->name }}</td></tr>
                @endif
                <tr><td class="label">NOMINAL</td><td class="amount">{{ \App\Services\Format\Rupiah::format($transaction->amount) }}</td></tr>
            </table>

            <div class="photo"><img src="{{ $attachment['image'] }}" alt="Foto struk"></div>

            @if ($transaction->items->isNotEmpty())
                <table class="list">
                    <thead>
                        <tr>
                            <th>BARANG</th>
                            <th style="text-align: right;">QTY</th>
                            <th style="text-align: right;">HARGA SATUAN</th>
                            <th style="text-align: right;">SUBTOTAL</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($transaction->items as $item)
                            <tr>
                                <td>{{ $item->name }}</td>
                                <td class="right mono">{{ $item->formattedQuantity() ?? '-' }}</td>
                                <td class="right nowrap amount">{{ $item->unit_price !== null ? \App\Services\Format\Rupiah::format($item->unit_price) : '-' }}</td>
                                <td class="right nowrap amount">{{ \App\Services\Format\Rupiah::format($item->subtotal) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    @endforeach
</body>
</html>
