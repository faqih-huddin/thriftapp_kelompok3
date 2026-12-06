<?php
/**
 * Konfigurasi ThriftApp. Salin file ini menjadi config/config.php lalu sesuaikan.
 * config/config.php tidak boleh di-commit karena berisi kata sandi dan kunci rahasia.
 */
return [
    'db_host' => '127.0.0.1',
    'db_port' => '3306',
    'db_name' => 'thriftapp',
    'db_user' => 'root',
    'db_pass' => '',
    'debug' => true,

    // Pembayaran.
    //  'simulation' = tombol "Saya sudah bayar" tanpa uang (bawaan, tidak perlu kunci).
    //  'midtrans'   = Midtrans Snap. Isi kedua kunci dari dashboard sandbox Midtrans.
    'payment' => [
        'mode' => 'simulation',
        'midtrans' => [
            'server_key' => '',      // rahasia: hanya di config.php lokal
            'client_key' => '',      // boleh tampil di halaman web
            'signature_key' => '',   // Signature Secret Key (Access Keys > Payment). Rahasia. Untuk memeriksa webhook
            'is_production' => false,
            'ca_bundle' => '',       // opsional: path cacert.pem bila XAMPP error SSL saat memanggil Midtrans
        ],
    ],
];
