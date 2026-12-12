<?php

namespace App\Exceptions;

use Exception;

/**
 * Foto struk tidak bisa disiapkan untuk dikirim ke Claude. $reason dipakai untuk log,
 * userMessage() untuk pesan yang ditampilkan ke pengguna.
 */
class ReceiptImageException extends Exception
{
    public const TOO_LARGE_MESSAGE = 'Fotonya terlalu besar atau gagal diunggah. Coba kirim ulang atau ambil foto dengan resolusi lebih kecil.';

    public const UNSUPPORTED_FORMAT_MESSAGE = 'Format foto belum didukung. Kirim dalam JPG atau PNG.';

    public function __construct(
        public readonly string $reason,
        public readonly ?string $mimeType = null,
        public readonly ?int $bytes = null,
    ) {
        parent::__construct("Foto struk ditolak: {$reason}");
    }

    public static function tooLarge(?string $mimeType = null, ?int $bytes = null): self
    {
        return new self('too_large', $mimeType, $bytes);
    }

    public static function uploadFailed(): self
    {
        return new self('upload_failed');
    }

    public static function unsupportedFormat(?string $mimeType, ?int $bytes = null): self
    {
        return new self('unsupported_format', $mimeType, $bytes);
    }

    public function userMessage(): string
    {
        return $this->reason === 'unsupported_format'
            ? self::UNSUPPORTED_FORMAT_MESSAGE
            : self::TOO_LARGE_MESSAGE;
    }
}
