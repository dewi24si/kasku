<?php

namespace App\Services\Reimburse;

use App\Models\Project;
use App\Models\Reimbursement;
use App\Models\Transaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Data laporan satu pengajuan reimburse untuk PDF/Excel: transaksi dikelompokkan per proyek beserta subtotal.
 */
final readonly class ReimbursementReport
{
    /**
     * Batas sisi terpanjang foto struk di lampiran PDF, supaya file tetap kecil dan foto muat di satu halaman.
     */
    private const MAX_PHOTO_SIDE = 1400;

    /**
     * @param  Collection<int, array{project: Project|null, label: string, transactions: Collection<int, Transaction>, subtotal: int}>  $groups
     */
    private function __construct(
        public Reimbursement $reimbursement,
        public Collection $groups,
        public int $total,
    ) {}

    public static function for(Reimbursement $reimbursement): self
    {
        $transactions = $reimbursement->reportTransactions();

        $groups = self::groupByProject($transactions);

        return new self($reimbursement, $groups, (int) $transactions->sum('amount'));
    }

    /**
     * Kelompokkan transaksi per proyek, urut nama proyek, "Tanpa proyek" di akhir.
     *
     * @param  Collection<int, Transaction>  $transactions
     * @return Collection<int, array{project: Project|null, label: string, transactions: Collection<int, Transaction>, subtotal: int}>
     */
    public static function groupByProject(Collection $transactions): Collection
    {
        return $transactions
            ->groupBy(fn (Transaction $transaction): string => (string) ($transaction->project_id ?? ''))
            ->map(fn (Collection $items): array => [
                'project' => $items->first()->project,
                'label' => $items->first()->project?->name ?? 'Tanpa proyek',
                'transactions' => $items->values(),
                'subtotal' => (int) $items->sum('amount'),
            ])
            ->sortBy(fn (array $group): string => $group['project'] === null ? "\u{FFFF}" : mb_strtolower($group['label']))
            ->values();
    }

    /**
     * Proyek tunggal kalau semua transaksi berasal dari satu proyek, untuk ditampilkan di kepala laporan.
     */
    public function singleProject(): ?Project
    {
        return $this->groups->count() === 1 ? $this->groups->first()['project'] : null;
    }

    /**
     * Kolom Proyek hanya perlu kalau transaksinya berasal dari lebih dari satu kelompok.
     */
    public function showsProjectColumn(): bool
    {
        return $this->groups->count() > 1;
    }

    /**
     * @return Collection<int, Transaction>
     */
    public function transactions(): Collection
    {
        return $this->groups->flatMap(fn (array $group): Collection => $group['transactions'])->values();
    }

    /**
     * Lampiran foto struk: satu entri per transaksi yang punya foto yang masih ada di disk privat.
     *
     * @return Collection<int, array{number: int, transaction: Transaction, image: string}>
     */
    public function receiptAttachments(): Collection
    {
        return $this->transactions()
            ->map(fn (Transaction $transaction, int $index): array => [
                'number' => $index + 1,
                'transaction' => $transaction,
                'image' => $transaction->hasReceiptPhoto() ? $this->photoDataUri($transaction->receipt_path) : null,
            ])
            ->filter(fn (array $attachment): bool => $attachment['image'] !== null)
            ->values();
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
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);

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
