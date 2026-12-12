<?php

namespace App\Services\Ai;

use App\Exceptions\ReceiptImageException;
use finfo;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

/**
 * Menyiapkan foto struk menjadi image content block untuk Claude: hanya JPEG/PNG/WebP,
 * dan dikecilkan dengan GD bila ukurannya melewati batas.
 */
class ReceiptImagePreparer
{
    /**
     * Batas ukuran file sebelum base64. Di bawah 4 MB dan, setelah base64 (+33%),
     * masih di bawah batas 5 MB per gambar dari Anthropic.
     */
    public const MAX_BYTES = 3_900_000;

    /**
     * Sisi terpanjang saat foto harus dikecilkan di server (sama dengan kompresi di browser).
     */
    public const MAX_DIMENSION = 1600;

    /**
     * Anthropic menolak gambar dengan sisi lebih dari 8000 px.
     */
    private const API_MAX_DIMENSION = 8000;

    public const SUPPORTED_MIME_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /**
     * Kualitas JPEG yang dicoba berurutan sampai hasilnya di bawah MAX_BYTES.
     */
    private const JPEG_QUALITIES = [80, 65, 50];

    /**
     * @return array{media_type: string, data: string}
     *
     * @throws ReceiptImageException
     */
    public function prepare(UploadedFile $photo): array
    {
        $path = $photo->getRealPath();
        $bytes = $path !== false && is_file($path) ? filesize($path) : false;

        if ($bytes === false || $bytes === 0 || ! is_readable($path)) {
            throw ReceiptImageException::uploadFailed();
        }

        $mimeType = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: null;

        if (! in_array($mimeType, self::SUPPORTED_MIME_TYPES, true)) {
            throw ReceiptImageException::unsupportedFormat($mimeType, $bytes);
        }

        $size = @getimagesize($path);

        if ($size === false) {
            throw ReceiptImageException::unsupportedFormat($mimeType, $bytes);
        }

        [$width, $height] = $size;

        if ($bytes <= self::MAX_BYTES && max($width, $height) <= self::API_MAX_DIMENSION) {
            $contents = file_get_contents($path);

            if ($contents === false) {
                throw ReceiptImageException::uploadFailed();
            }

            return ['media_type' => $mimeType, 'data' => base64_encode($contents)];
        }

        $jpeg = $this->shrink($path, $mimeType, $bytes, $width, $height);

        Log::info('Foto struk dikecilkan sebelum dikirim ke Claude.', [
            'mime_type' => $mimeType,
            'original_bytes' => $bytes,
            'original_dimensions' => "{$width}x{$height}",
            'resized_bytes' => strlen($jpeg),
        ]);

        return ['media_type' => 'image/jpeg', 'data' => base64_encode($jpeg)];
    }

    private function shrink(string $path, string $mimeType, int $bytes, int $width, int $height): string
    {
        if (! $this->hasMemoryFor($width, $height)) {
            throw ReceiptImageException::tooLarge($mimeType, $bytes);
        }

        $contents = file_get_contents($path);
        $source = $contents !== false ? @imagecreatefromstring($contents) : false;
        unset($contents);

        if (! $source instanceof GdImage) {
            throw ReceiptImageException::tooLarge($mimeType, $bytes);
        }

        $longest = self::MAX_DIMENSION;

        // Kalau kualitas terendah pun masih terlalu besar, perkecil dimensinya lagi.
        for ($round = 0; $round < 3; $round++, $longest = (int) round($longest * 0.75)) {
            $resized = $this->resize($source, $width, $height, $longest);

            foreach (self::JPEG_QUALITIES as $quality) {
                ob_start();
                imagejpeg($resized, null, $quality);
                $jpeg = (string) ob_get_clean();

                if ($jpeg !== '' && strlen($jpeg) <= self::MAX_BYTES) {
                    return $jpeg;
                }
            }
        }

        throw ReceiptImageException::tooLarge($mimeType, $bytes);
    }

    /**
     * Salin ke kanvas putih (PNG/WebP transparan tidak jadi hitam di JPEG), dengan sisi terpanjang $longest.
     */
    private function resize(GdImage $source, int $width, int $height, int $longest): GdImage
    {
        $scale = min(1, $longest / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        return $canvas;
    }

    /**
     * GD butuh kira-kira 5 byte per piksel. Cegah fatal error "memory exhausted" untuk foto raksasa.
     */
    private function hasMemoryFor(int $width, int $height): bool
    {
        $limit = $this->memoryLimitInBytes();

        if ($limit === null) {
            return true;
        }

        $needed = ($width * $height * 5) + (self::MAX_DIMENSION ** 2 * 5) + (16 * 1024 * 1024);

        return memory_get_usage() + $needed < $limit;
    }

    private function memoryLimitInBytes(): ?int
    {
        $limit = trim((string) ini_get('memory_limit'));

        if ($limit === '' || $limit === '-1') {
            return null;
        }

        $value = (int) $limit;

        return match (strtolower(substr($limit, -1))) {
            'g' => $value * 1024 ** 3,
            'm' => $value * 1024 ** 2,
            'k' => $value * 1024,
            default => $value,
        };
    }
}
