<?php
declare(strict_types=1);

/**
 * Mengirim notifikasi Midtrans PALSU (bertanda tangan) ke webhook lokal.
 * Berguna untuk menguji webhook di XAMPP tanpa tunnel atau ngrok.
 *
 * Pemakaian (dari folder proyek):
 *   php docs/tools/kirim_notifikasi_uji.php <order_id> <gross_amount> [status] [url]
 *
 * Contoh:
 *   php docs/tools/kirim_notifikasi_uji.php TA-12-a1b2c3 246000 settlement
 *
 * order_id = kolom gateway_ref di tabel payments. gross_amount = total checkout (rupiah).
 * status: settlement (bawaan), pending, expire, cancel, deny.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if ($argc < 3) { fwrite(STDERR, "Pemakaian: php {$argv[0]} <order_id> <gross_amount> [status] [url]\n"); exit(1); }

$config = require __DIR__ . '/../../config/config.php';
$mid = $config['payment']['midtrans'] ?? [];
// Webhook asli memakai Signature Secret Key; bila belum diisi, dipakai server_key.
$secret = trim((string)($mid['signature_key'] ?? '')) !== '' ? trim((string)$mid['signature_key']) : trim((string)($mid['server_key'] ?? ''));
if ($secret === '') { fwrite(STDERR, "signature_key atau server_key belum diisi di config/config.php\n"); exit(1); }

[$orderId, $amount] = [$argv[1], (string)(int)$argv[2]];
$status = $argv[3] ?? 'settlement';
$url = $argv[4] ?? 'http://localhost/thriftapp_php/api/payments/midtrans/notify';

$grossAmount = $amount . '.00';      // Midtrans mengirim jumlah sebagai string berformat desimal
$statusCode = $status === 'settlement' ? '200' : ($status === 'expire' ? '407' : '201');
$payload = [
    'order_id' => $orderId,
    'status_code' => $statusCode,
    'gross_amount' => $grossAmount,
    'transaction_status' => $status,
    'fraud_status' => 'accept',
    'payment_type' => 'bank_transfer',
    'signature_key' => hash('sha512', $orderId . $statusCode . $grossAmount . $secret),
];

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode($payload),
    CURLOPT_TIMEOUT => 15,
]);
$response = curl_exec($ch);
echo 'HTTP ' . curl_getinfo($ch, CURLINFO_RESPONSE_CODE) . "\n" . ($response === false ? curl_error($ch) : $response) . "\n";
