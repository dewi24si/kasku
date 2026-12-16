<?php

namespace App\Services\Ai;

class FunctionDefinitions
{
    /**
     * Parameter lingkup untuk ringkasan, tampilkan_grafik, dan cek_budget.
     *
     * @var array<string, mixed>
     */
    private const SCOPE_PROPERTY = [
        'type' => 'string',
        'enum' => ['pribadi', 'proyek', 'semua'],
        'description' => 'Opsional, default "pribadi" (keuangan pribadi saja, tanpa transaksi proyek/reimburse). Isi "proyek" kalau user bertanya soal pengeluaran/pemasukan proyek atau reimburse, atau "semua" kalau user minta termasuk proyek.',
    ];

    /**
     * Filter satu proyek untuk ringkasan dan tampilkan_grafik.
     *
     * @var array<string, mixed>
     */
    private const PROJECT_FILTER_PROPERTY = [
        'type' => 'integer',
        'description' => 'Opsional. ID proyek dari daftar proyek, kalau user menanyakan satu proyek tertentu (otomatis lingkup proyek). Jangan mengarang id.',
    ];

    /**
     * Claude `tools` definitions for the 11 Kasku AI functions.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            [
                'name' => 'tambah_transaksi',
                'description' => 'Mencatat satu atau beberapa transaksi pemasukan/pengeluaran baru. Gunakan ini ketika user menyebutkan sudah membayar, membeli, menerima uang, atau mencatat transaksi apa pun.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'items' => [
                            'type' => 'array',
                            'description' => 'Daftar transaksi yang akan dicatat.',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'type' => ['type' => 'string', 'enum' => ['pemasukan', 'pengeluaran']],
                                    'category_id' => ['type' => 'integer', 'description' => 'ID kategori dari daftar kategori yang diberikan.'],
                                    'amount' => ['type' => 'integer', 'description' => 'Jumlah dalam Rupiah, tanpa desimal.'],
                                    'description' => ['type' => 'string', 'description' => 'Catatan singkat opsional.'],
                                    'transaction_date' => ['type' => 'string', 'description' => 'Tanggal transaksi, format YYYY-MM-DD. Resolusikan kata relatif seperti "kemarin" menggunakan tanggal hari ini yang diberikan.'],
                                    'reimbursable' => ['type' => 'boolean', 'description' => 'Opsional, hanya untuk pengeluaran. Isi true kalau user memakai uang pribadi untuk keperluan kantor yang nanti diganti, misalnya menyebut "reimburse", "buat kantor", "ditalangin dulu", atau "nanti diganti kantor".'],
                                    'project_id' => ['type' => 'integer', 'description' => 'Opsional. ID proyek dari daftar proyek aktif yang diberikan, untuk pengeluaran maupun pemasukan proyek (uang pegangan, uang muka, kasbon, atau transfer dari kantor untuk proyek). Jangan mengarang id. Pengeluaran dengan proyek otomatis dianggap reimburse.'],
                                    'pribadi' => ['type' => 'boolean', 'description' => 'Opsional, hanya saat mode proyek aktif. Isi true kalau user menandai transaksi ini sebagai pribadi (bukan untuk proyek), supaya tidak dimasukkan ke proyek aktif.'],
                                    'receipt_items' => [
                                        'type' => 'array',
                                        'description' => 'Opsional. Daftar barang di foto struk untuk transaksi ini. Isi HANYA kalau transaksi berasal dari foto struk dan barangnya terbaca jelas. Jangan mengarang barang. Maksimal 50 barang.',
                                        'items' => [
                                            'type' => 'object',
                                            'properties' => [
                                                'name' => ['type' => 'string', 'description' => 'Nama barang seperti tertulis di struk, maksimal 100 karakter.'],
                                                'quantity' => ['type' => 'number', 'description' => 'Jumlah/qty barang, kalau tertulis.'],
                                                'unit_price' => ['type' => 'integer', 'description' => 'Harga satuan dalam Rupiah, kalau tertulis.'],
                                                'subtotal' => ['type' => 'integer', 'description' => 'Harga total baris barang ini dalam Rupiah (sebelum diskon/voucher struk).'],
                                            ],
                                            'required' => ['name', 'subtotal'],
                                        ],
                                    ],
                                ],
                                'required' => ['type', 'category_id', 'amount', 'transaction_date'],
                            ],
                        ],
                    ],
                    'required' => ['items'],
                ],
            ],
            [
                'name' => 'ubah_transaksi',
                'description' => 'Mengubah satu transaksi yang sudah ada. Harus merujuk transaction_id dari daftar transaksi terbaru yang diberikan. Perubahan ini TIDAK langsung dieksekusi, akan diminta konfirmasi ke user.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'transaction_id' => ['type' => 'integer', 'description' => 'ID transaksi yang akan diubah, dari daftar transaksi terbaru.'],
                        'changes' => [
                            'type' => 'object',
                            'description' => 'Field yang ingin diubah saja.',
                            'properties' => [
                                'type' => ['type' => 'string', 'enum' => ['pemasukan', 'pengeluaran']],
                                'category_id' => ['type' => 'integer'],
                                'amount' => ['type' => 'integer'],
                                'description' => ['type' => 'string'],
                                'transaction_date' => ['type' => 'string', 'description' => 'Format YYYY-MM-DD.'],
                                'reimbursable' => ['type' => 'boolean', 'description' => 'Tandai/lepas tanda reimburse kantor. Hanya untuk pengeluaran.'],
                                'project_id' => ['type' => 'integer', 'description' => 'ID proyek dari daftar proyek aktif. Isi 0 untuk melepas proyek. Jangan mengarang id.'],
                            ],
                        ],
                    ],
                    'required' => ['transaction_id', 'changes'],
                ],
            ],
            [
                'name' => 'hapus_transaksi',
                'description' => 'Menghapus satu transaksi yang sudah ada, merujuk transaction_id dari daftar transaksi terbaru. TIDAK langsung dieksekusi, akan diminta konfirmasi ke user.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'transaction_id' => ['type' => 'integer', 'description' => 'ID transaksi yang akan dihapus, dari daftar transaksi terbaru.'],
                    ],
                    'required' => ['transaction_id'],
                ],
            ],
            [
                'name' => 'cari_transaksi',
                'description' => 'Mencari/menampilkan daftar transaksi berdasarkan filter. Gunakan ketika user menanyakan transaksi apa saja yang tercatat.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'start_date' => ['type' => 'string', 'description' => 'Format YYYY-MM-DD.'],
                        'end_date' => ['type' => 'string', 'description' => 'Format YYYY-MM-DD.'],
                        'category_id' => ['type' => 'integer'],
                        'type' => ['type' => 'string', 'enum' => ['pemasukan', 'pengeluaran']],
                        'keyword' => ['type' => 'string', 'description' => 'Kata kunci pada deskripsi transaksi.'],
                        'limit' => ['type' => 'integer', 'description' => 'Maksimal jumlah hasil, default 10.'],
                    ],
                ],
            ],
            [
                'name' => 'ringkasan',
                'description' => 'Menghitung total pemasukan, pengeluaran, dan saldo untuk satu periode bulan. Gunakan ketika user menanyakan ringkasan/rekap keuangan. Default hanya keuangan pribadi (tanpa transaksi proyek/reimburse).',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'period' => ['type' => 'string', 'description' => 'Format YYYY-MM.'],
                        'scope' => self::SCOPE_PROPERTY,
                        'project_id' => self::PROJECT_FILTER_PROPERTY,
                    ],
                    'required' => ['period'],
                ],
            ],
            [
                'name' => 'tampilkan_grafik',
                'description' => 'Menampilkan grafik pemasukan/pengeluaran per kategori untuk satu periode bulan. Gunakan ketika user meminta grafik/chart/visualisasi.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'period' => ['type' => 'string', 'description' => 'Format YYYY-MM.'],
                        'type' => ['type' => 'string', 'enum' => ['pemasukan', 'pengeluaran']],
                        'chart_type' => ['type' => 'string', 'enum' => ['pie', 'bar'], 'description' => 'Default pie.'],
                        'scope' => self::SCOPE_PROPERTY,
                        'project_id' => self::PROJECT_FILTER_PROPERTY,
                    ],
                    'required' => ['period', 'type'],
                ],
            ],
            [
                'name' => 'atur_budget',
                'description' => 'Menetapkan atau memperbarui batas anggaran (budget) bulanan untuk satu kategori pengeluaran. Kalau kategori itu sudah punya budget di periode yang sama, budget lama diperbarui (bukan ditambah). Dieksekusi langsung tanpa konfirmasi.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'category_id' => ['type' => 'integer', 'description' => 'Harus kategori bertipe pengeluaran.'],
                        'amount' => ['type' => 'integer', 'description' => 'Batas anggaran dalam Rupiah.'],
                        'period' => ['type' => 'string', 'description' => 'Format YYYY-MM.'],
                        'alert_threshold' => ['type' => 'integer', 'description' => 'Persentase peringatan, 1-100, default 80.'],
                    ],
                    'required' => ['category_id', 'amount', 'period'],
                ],
            ],
            [
                'name' => 'cek_budget',
                'description' => 'Memeriksa status pemakaian budget terhadap batas yang sudah ditetapkan. Gunakan ketika user menanyakan sisa/status budget. Pemakaian default dihitung dari pengeluaran pribadi saja.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'period' => ['type' => 'string', 'description' => 'Format YYYY-MM, default bulan ini.'],
                        'category_id' => ['type' => 'integer'],
                        'scope' => self::SCOPE_PROPERTY,
                    ],
                ],
            ],
            [
                'name' => 'atur_transaksi_rutin',
                'description' => 'Membuat aturan transaksi rutin bulanan yang otomatis dicatat tiap bulan di tanggal tertentu. Gunakan ketika user bilang "tiap tanggal X", "setiap bulan tanggal X", atau "rutin tiap bulan", misalnya "tiap tanggal 1 catat bayar kos 800rb" atau "gaji masuk tiap tanggal 25 3,5jt". Dieksekusi langsung tanpa konfirmasi. Kalau tanggalnya hari ini, transaksi hari ini ikut langsung dicatat.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => ['pemasukan', 'pengeluaran']],
                        'category_id' => ['type' => 'integer', 'description' => 'ID kategori dari daftar kategori yang diberikan, dengan tipe yang sama.'],
                        'amount' => ['type' => 'integer', 'description' => 'Jumlah dalam Rupiah, tanpa desimal. "800rb" = 800000, "3,5jt" = 3500000.'],
                        'description' => ['type' => 'string', 'description' => 'Keterangan singkat, misalnya "Bayar kos" atau "Gaji".'],
                        'day_of_month' => ['type' => 'integer', 'description' => 'Tanggal tiap bulan, 1-31. Tanggal 29-31 otomatis jatuh ke hari terakhir di bulan yang lebih pendek.'],
                    ],
                    'required' => ['type', 'category_id', 'amount', 'description', 'day_of_month'],
                ],
            ],
            [
                'name' => 'lihat_transaksi_rutin',
                'description' => 'Menampilkan daftar transaksi rutin bulanan milik user beserta jadwalnya. Gunakan ketika user menanyakan transaksi rutin/otomatis apa saja yang sudah diatur.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'include_inactive' => ['type' => 'boolean', 'description' => 'Sertakan aturan yang sudah nonaktif. Default false.'],
                    ],
                ],
            ],
            [
                'name' => 'nonaktifkan_transaksi_rutin',
                'description' => 'Menghentikan satu transaksi rutin supaya tidak dicatat lagi bulan-bulan berikutnya. Harus merujuk recurring_transaction_id dari daftar transaksi rutin yang diberikan. TIDAK langsung dieksekusi, akan diminta konfirmasi ke user. Transaksi yang sudah tercatat tidak ikut terhapus.',
                'input_schema' => [
                    'type' => 'object',
                    'properties' => [
                        'recurring_transaction_id' => ['type' => 'integer', 'description' => 'ID transaksi rutin yang aktif, dari daftar transaksi rutin.'],
                    ],
                    'required' => ['recurring_transaction_id'],
                ],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return array_column(self::all(), 'name');
    }
}
