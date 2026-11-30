<?php

namespace App\Services\Reimburse;

use App\Models\Project;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Services\Format\IndonesianPeriod;
use App\TransactionType;
use finfo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Data laporan EXPENSE satu pengajuan untuk PDF/Excel. Satu bagian (sheet) per proyek: pengajuan baru selalu satu
 * proyek, pengajuan lama bisa berisi beberapa proyek. Baris sisa periode sebelumnya (virtual) selalu paling atas.
 *
 * @phpstan-type ReportRow array{number: int, description: string, date: Carbon|null, debit: int|null, credit: int|null, transaction: Transaction|null}
 * @phpstan-type ReportSection array{project: Project|null, label: string, rows: list<ReportRow>, debit: int, credit: int, balance: int}
 */
final readonly class ReimbursementReport
{
    public const NO_RECEIPT_SUFFIX = ' ( no struk )';

    /**
     * Batas sisi terpanjang foto struk di lampiran PDF, supaya file tetap kecil dan foto muat di satu halaman.
     */
    private const MAX_PHOTO_SIDE = 1400;

    /**
     * @param  Collection<int, Transaction>  $transactions
     * @param  Collection<int, ReportSection>  $sections
     */
    private function __construct(
        public Reimbursement $reimbursement,
        public Collection $transactions,
        public Collection $sections,
    ) {}

    public static function for(Reimbursement $reimbursement): self
    {
        $transactions = $reimbursement->reportTransactions();
        $groups = self::groupByProject($transactions);

        if ($groups->isEmpty()) {
            $groups->push([
                'project' => $reimbursement->project,
                'label' => $reimbursement->project?->name ?? 'Tanpa proyek',
                'transactions' => new Collection,
                'subtotal' => 0,
                'credit' => 0,
            ]);
        }

        $sections = $groups->values()->map(function (array $group, int $index) use ($reimbursement): array {
            $rows = [];

            if ($index === 0 && $reimbursement->carried_in_amount > 0) {
                $previousCode = $reimbursement->carriedFrom?->code;
                $rows[] = [
                    'description' => 'Sisa uang periode sebelumnya'.($previousCode ? " (ECF {$previousCode})" : ''),
                    'date' => null,
                    'debit' => null,
                    'credit' => $reimbursement->carried_in_amount,
                    'transaction' => null,
                ];
            }

            foreach ($group['transactions'] as $transaction) {
                $rows[] = self::rowFor($transaction);
            }

            $rows = array_map(fn (array $row, int $number): array => ['number' => $number + 1, ...$row], $rows, array_keys($rows));
            $debit = (int) array_sum(array_column($rows, 'debit'));
            $credit = (int) array_sum(array_column($rows, 'credit'));

            return [
                'project' => $group['project'],
                'label' => $group['label'],
                'rows' => $rows,
                'debit' => $debit,
                'credit' => $credit,
                'balance' => $credit - $debit,
            ];
        });

        return new self($reimbursement, $transactions, $sections);
    }

    /**
     * Kelompokkan transaksi per proyek, urut nama proyek, "Tanpa proyek" di akhir.
     * subtotal = total DEBET (pengeluaran), credit = total KREDIT (pemasukan).
     *
     * @param  Collection<int, Transaction>  $transactions
     * @return Collection<int, array{project: Project|null, label: string, transactions: Collection<int, Transaction>, subtotal: int, credit: int}>
     */
    public static function groupByProject(Collection $transactions): Collection
    {
        return $transactions
            ->groupBy(fn (Transaction $transaction): string => (string) ($transaction->project_id ?? ''))
            ->map(fn (Collection $items): array => [
                'project' => $items->first()->project,
                'label' => $items->first()->project?->name ?? 'Tanpa proyek',
                'transactions' => $items->values(),
                'subtotal' => (int) $items->where('type', TransactionType::Pengeluaran)->sum('amount'),
                'credit' => (int) $items->where('type', TransactionType::Pemasukan)->sum('amount'),
            ])
            ->sortBy(fn (array $group): string => $group['project'] === null ? "\u{FFFF}" : mb_strtolower($group['label']))
            ->values();
    }

    /**
     * Uraian baris laporan: deskripsi transaksi, ditambah " ( no struk )" untuk pengeluaran tanpa foto struk.
     */
    public static function descriptionFor(Transaction $transaction): string
    {
        $description = $transaction->description ?: ($transaction->category?->name ?? '-');

        if ($transaction->type === TransactionType::Pengeluaran && ! $transaction->hasReceiptPhoto()) {
            $description .= self::NO_RECEIPT_SUFFIX;
        }

        return $description;
    }

    public function title(array $section): string
    {
        return 'EXPENSE '.mb_strtoupper($section['label']).($this->reimbursement->isCancelled() ? ' (DIBATALKAN)' : '');
    }

    /**
     * Nama file tanpa ekstensi: EXPENSE_<NAMA_PROYEK>_<kode>, ditambah _DIBATALKAN untuk pengajuan yang dibatalkan.
     */
    public function fileBaseName(): string
    {
        $projectName = $this->sections->count() > 1 ? 'MULTI PROYEK' : $this->sections->first()['label'];
        $slug = trim((string) preg_replace('/[^A-Z0-9]+/', '_', mb_strtoupper($projectName)), '_') ?: 'TANPA_PROYEK';

        return 'EXPENSE_'.$slug.'_'.$this->reimbursement->code.($this->reimbursement->isCancelled() ? '_DIBATALKAN' : '');
    }

    /**
     * Periode bulan dari tanggal baris laporan, misalnya "Juni sd Juli 2026".
     */
    public function periodLabel(): string
    {
        $dates = $this->transactions->pluck('transaction_date')->filter();

        if ($dates->isEmpty()) {
            $date = $this->reimbursement->submitted_at ?? Carbon::now();

            return IndonesianPeriod::between($date, $date);
        }

        return IndonesianPeriod::between($dates->min(), $dates->max());
    }

    /**
     * SISA seluruh laporan = total KREDIT - total DEBET (termasuk sisa periode sebelumnya).
     */
    public function balance(): int
    {
        return (int) $this->sections->sum('balance');
    }

    /**
     * Lampiran foto struk: satu entri per transaksi yang punya foto yang masih ada di disk privat.
     *
     * @return Collection<int, array{number: int, section: string, transaction: Transaction, image: string}>
     */
    public function receiptAttachments(): Collection
    {
        return $this->sections
            ->flatMap(fn (array $section): array => array_map(fn (array $row): array => [...$row, 'section' => $section['label']], $section['rows']))
            ->filter(fn (array $row): bool => $row['transaction']?->hasReceiptPhoto() ?? false)
            ->map(fn (array $row): array => [
                'number' => $row['number'],
                'section' => $row['section'],
                'transaction' => $row['transaction'],
                'image' => $this->photoDataUri($row['transaction']->receipt_path),
            ])
            ->filter(fn (array $attachment): bool => $attachment['image'] !== null)
            ->values();
    }

    /**
     * @return array{description: string, date: Carbon, debit: int|null, credit: int|null, transaction: Transaction}
     */
    private static function rowFor(Transaction $transaction): array
    {
        $isExpense = $transaction->type === TransactionType::Pengeluaran;

        return [
            'description' => self::descriptionFor($transaction),
            'date' => $transaction->transaction_date,
            'debit' => $isExpense ? $transaction->amount : null,
            'credit' => $isExpense ? null : $transaction->amount,
            'transaction' => $transaction,
        ];
    }

    /**
     * Foto struk dibaca langsung dari disk privat (bukan lewat URL), diperkecil, lalu disematkan sebagai data URI JPEG.
     */
    private function photoDataUri(string $path): ?string
    {
        $disk = Storage::disk(Transaction::RECEIPT_DISK);

        if (! $disk->exists($path)) {
            return null;
        }

        $bytes = $disk->get($path);

        if ($bytes === null || $bytes === '') {
            return null;
        }

        $image = function_exists('imagecreatefromstring') ? @imagecreatefromstring($bytes) : false;

        if ($image === false) {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

            return in_array($mime, ['image/jpeg', 'image/png'], true) ? "data:{$mime};base64,".base64_encode($bytes) : null;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::MAX_PHOTO_SIDE / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        // Kanvas putih supaya foto PNG transparan tidak jadi hitam saat diubah ke JPEG.
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagejpeg($canvas, null, 75);
        $jpeg = (string) ob_get_clean();

        return 'data:image/jpeg;base64,'.base64_encode($jpeg);
    }
}
