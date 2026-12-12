<?php

/*
 * Hanya bagian yang diubah dari config bawaan Livewire. Livewire menggabungkan config ini
 * per kunci teratas, jadi seluruh isi 'temporary_file_upload' ditulis lengkap.
 */
return [

    'temporary_file_upload' => [
        'disk' => env('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK'),
        // File asli maksimal 10 MB, sama dengan validasi foto di App\Livewire\Chat.
        'rules' => ['required', 'file', 'max:10240'],
        'directory' => null,
        'middleware' => null,
        'preview_mimes' => [
            'png', 'gif', 'bmp', 'svg', 'wav', 'mp4',
            'mov', 'avi', 'wmv', 'mp3', 'm4a',
            'jpg', 'jpeg', 'mpga', 'webp', 'wma',
        ],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],

];
