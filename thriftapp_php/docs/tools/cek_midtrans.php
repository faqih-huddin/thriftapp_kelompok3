<?php
declare(strict_types=1);

/**
 * Diagnosa pembayaran Midtrans, hanya membaca (tidak mengubah data).
 * Memeriksa dari lapisan paling dasar ke atas dan menampilkan BUKTI di tiap langkah:
 *   1. PHP dan ekstensi   2. config.php   3. koneksi dan Server Key ke Midtrans
 *   4. database           5. status transaksi di Midtrans (termasuk nomor VA)
 *
 * Pemakaian (dari folder proyek, contoh XAMPP Windows):
 *   C:\xampp\php\php.exe docs\tools\cek_midtrans.php
 *   C:\xampp\php\php.exe docs\tools\cek_midtrans.php TA-12-a1b2c3     (periksa satu order_id)
 *   C:\xampp\php\php.exe docs\tools\cek_midtrans.php --raw            (tampilkan respons mentah Midtrans)
 *
 * Kunci rahasia tidak pernah dicetak; hanya awalan dan panjangnya.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__, 2);
set_error_handler(function (int $no, string $str, string $file, int $line): bool {
    echo '[PERINGATAN] ' . $str . ' (baris ' . $line . ")\n";
    return true;
});
set_exception_handler(function (Throwable $e): void {
    echo '[GAGAL]   alat cek sendiri error: ' . $e->getMessage() . ' (baris ' . $e->getLine() . '). Kirim baris ini apa adanya.' . "\n";
    exit(2);
});
$counts = ['OK' => 0, 'GAGAL' => 0];
$say = function (string $level, string $msg) use (&$counts): void {
    if (isset($counts[$level])) $counts[$level]++;
    echo str_pad('[' . $level . ']', 9) . $msg . "\n";
};

$args = array_slice($argv, 1);
$raw = in_array('--raw', $args, true);
$refArg = '';
foreach ($args as $a) if ($a !== '' && !str_starts_with($a, '--')) { $refArg = $a; break; }

// ---------------------------------------------------------------- 1. PHP
echo "== 1. PHP dan ekstensi\n";
$say(version_compare(PHP_VERSION, '8.1.0', '>=') ? 'OK' : 'GAGAL', 'PHP ' . PHP_VERSION . ' (minimal 8.1)');
foreach (['curl', 'openssl', 'pdo_mysql'] as $ext) {
    $say(extension_loaded($ext) ? 'OK' : 'GAGAL', 'ekstensi ' . $ext . (extension_loaded($ext) ? ' aktif' : ' TIDAK aktif (aktifkan di php.ini lalu restart Apache)'));
}
$say('INFO', 'php.ini: ' . (php_ini_loaded_file() ?: '(tidak ada)') . ' | curl.cainfo: ' . (ini_get('curl.cainfo') ?: '(kosong)'));

// ---------------------------------------------------------------- 2. config
echo "\n== 2. config/config.php\n";
$configFile = $root . '/config/config.php';
if (!is_file($configFile)) { $say('GAGAL', 'config/config.php tidak ditemukan di ' . $root); exit(1); }
$config = require $configFile;
$GLOBALS['config'] = $config;
require $root . '/includes/payment.php';
$c = payment_config();
$say('INFO', 'berkas yang dibaca: ' . realpath($configFile));

// Struktur config (hanya NAMA kunci, bukan isinya), supaya salah letak atau salah ketik terlihat.
$pay = is_array($config['payment'] ?? null) ? $config['payment'] : null;
$mid = is_array($pay['midtrans'] ?? null) ? $pay['midtrans'] : null;
$say($pay !== null ? 'OK' : 'GAGAL', $pay !== null ? "ada blok 'payment' dengan kunci: " . implode(', ', array_keys($pay)) : "blok 'payment' TIDAK ada di config.php (salin dari config.example.php)");
if ($pay !== null) {
    $say($mid !== null ? 'OK' : 'GAGAL', $mid !== null ? "ada blok 'payment' => 'midtrans' dengan kunci: " . implode(', ', array_keys($mid)) : "blok 'midtrans' di dalam 'payment' TIDAK ada");
    foreach (array_diff(array_keys($pay), ['mode', 'midtrans']) as $k) $say('GAGAL', "kunci '" . $k . "' di dalam 'payment' tidak dikenal aplikasi (periksa salah ketik atau salah letak)");
    foreach (array_diff(array_keys($mid ?? []), ['server_key', 'client_key', 'signature_key', 'is_production', 'ca_bundle', 'snap_url', 'api_url']) as $k) $say('GAGAL', "kunci '" . $k . "' di dalam 'midtrans' tidak dikenal aplikasi (nama yang benar: server_key, client_key, signature_key, is_production, ca_bundle)");
}

$modeRaw = $pay !== null && array_key_exists('mode', $pay) ? "'" . (is_scalar($pay['mode']) ? (string)$pay['mode'] : gettype($pay['mode'])) . "'" : '(tidak ditulis, aplikasi memakai simulation)';
$say($c['mode'] === 'midtrans' ? 'OK' : 'GAGAL', 'payment.mode = ' . $modeRaw . ($c['mode'] === 'midtrans' ? '' : ". Aplikasi web memakai pembayaran SIMULASI, Midtrans tidak dipakai sama sekali. Harus persis 'midtrans' (huruf kecil)"));

// Awalan kunci hanya dicetak untuk dilihat. Awalan TIDAK menentukan environment (kunci sandbox di dashboard baru
// bisa berawalan Mid-client-). Satu-satunya bukti environment adalah uji ke Midtrans di bagian 3.
$prefixOf = function (string $key): string {
    if ($key === '') return 'KOSONG';
    return preg_match('/^(SB-)?Mid-(server|client)-/', $key, $m) ? 'awalan ' . $m[0] : 'awalan tidak umum (tidak masalah bila disalin dari dashboard)';
};
$say($c['server_key'] !== '' ? 'OK' : 'GAGAL', 'server_key: ' . strlen($c['server_key']) . ' karakter, ' . $prefixOf($c['server_key']));
$say($c['client_key'] !== '' ? 'OK' : 'GAGAL', 'client_key: ' . strlen($c['client_key']) . ' karakter, ' . $prefixOf($c['client_key']));
$sigKey = trim((string)($mid['signature_key'] ?? ''));   // dibaca langsung dari config, tidak bergantung versi payment.php
$say($sigKey !== '' ? 'OK' : 'INFO', 'signature_key (Signature Secret Key): ' . ($sigKey === '' ? 'kosong. Hanya dipakai webhook; tombol "Cek status pembayaran" tidak memerlukannya.' : strlen($sigKey) . ' karakter, terisi'));
$say('INFO', 'is_production = ' . ($c['is_production'] ? 'true (alamat API: production)' : 'false (alamat API: sandbox)') . ' | API: ' . midtrans_urls()['api']);
$say('INFO', 'ca_bundle = ' . ($c['ca_bundle'] !== '' ? $c['ca_bundle'] . (is_file($c['ca_bundle']) ? ' (berkas ada)' : ' (BERKAS TIDAK ADA)') : '(kosong)'));

// ---------------------------------------------------------------- 3. koneksi dan kunci
echo "\n== 3. Koneksi, Server Key, dan Client Key ke Midtrans\n";
if ($c['server_key'] === '') {
    $say('INFO', 'dilewati: server_key kosong');
} else {
    try {
        $res = midtrans_http('GET', midtrans_urls()['api'] . '/TA-CEK-0/status');
        $code = (string)($res['data']['status_code'] ?? $res['status']);
        if ($res['status'] === 401 || $code === '401') $say('GAGAL', 'Midtrans menolak Server Key (401). Kunci salah atau bukan milik environment ini. Pesan: ' . ($res['data']['status_message'] ?? '-'));
        elseif ($res['status'] === 403 || $code === '403') $say('GAGAL', 'Server Key tidak punya izin untuk API ini (403). Pesan: ' . ($res['data']['status_message'] ?? '-'));
        elseif ($code === '404') $say('OK', 'Midtrans terjangkau dan menerima Server Key (order uji memang tidak ada, jawaban 404 itu normal)');
        else $say('INFO', 'HTTP ' . $res['status'] . ', status_code ' . $code . ', pesan: ' . ($res['data']['status_message'] ?? '-'));
    } catch (Throwable $e) {
        $say('GAGAL', $e->getMessage());
    }
}

// Uji Client Key: endpoint resmi "Get Card Token" memakai client_key tanpa Server Key. Respons 200 + token_id
// membuktikan Midtrans (environment yang dipanggil) menerima Client Key ini. Kartu uji sandbox, tanpa uang.
if ($c['client_key'] === '') {
    $say('INFO', 'uji Client Key dilewati: client_key kosong');
} elseif ($c['is_production']) {
    $say('INFO', 'uji Client Key dilewati pada mode production (kartu uji hanya berlaku di sandbox)');
} else {
    $ch = curl_init(midtrans_urls()['api'] . '/token?' . http_build_query(['client_key' => $c['client_key'], 'card_number' => '4811111111111114', 'card_exp_month' => '01', 'card_exp_year' => '2030', 'card_cvv' => '123']));
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['Accept: application/json']];
    if ($c['ca_bundle'] !== '') $o[CURLOPT_CAINFO] = $c['ca_bundle'];
    curl_setopt_array($ch, $o);
    $raw = curl_exec($ch); $http = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $err = curl_error($ch);
    if ($raw === false) {
        $say('GAGAL', 'uji Client Key: tidak bisa menghubungi Midtrans: ' . $err);
    } else {
        $j = json_decode((string)$raw, true);
        $sc = is_array($j) ? (string)($j['status_code'] ?? '') : '';
        if ($sc === '200' && !empty($j['token_id'])) {
            $say('OK', 'Client Key DITERIMA oleh Midtrans SANDBOX (respons 200 + token kartu). Environment client_key terbukti sandbox.');
        } else {
            $say('GAGAL', 'Client Key TIDAK menghasilkan token kartu di Midtrans SANDBOX. HTTP ' . $http . ', status_code ' . ($sc !== '' ? $sc : '-') . ', pesan: ' . (is_array($j) ? (string)($j['status_message'] ?? json_encode($j['validation_messages'] ?? $j)) : substr(strip_tags((string)$raw), 0, 120)));
            $say('INFO', 'Dokumentasi tidak merinci arti tiap kode untuk kasus ini. Kirim baris di atas apa adanya; jangan diubah dulu.');
        }
    }
}

// ---------------------------------------------------------------- 4. database
echo "\n== 4. Database\n";
$rows = [];
try {
    $pdo = new PDO(
        'mysql:host=' . ($config['db_host'] ?? '127.0.0.1') . ';port=' . ($config['db_port'] ?? '3306') . ';dbname=' . ($config['db_name'] ?? 'thriftapp') . ';charset=utf8mb4',
        (string)($config['db_user'] ?? 'root'), (string)($config['db_pass'] ?? ''),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $say('OK', 'terhubung ke database ' . ($config['db_name'] ?? 'thriftapp'));
    $cols = $pdo->query('SHOW COLUMNS FROM payments')->fetchAll(PDO::FETCH_COLUMN);
    foreach (['snap_token', 'payment_type', 'gateway_status'] as $col) {
        $say(in_array($col, $cols, true) ? 'OK' : 'GAGAL', 'kolom payments.' . $col . (in_array($col, $cols, true) ? ' ada' : ' TIDAK ada. Akan ditambahkan otomatis saat halaman web dibuka; atau jalankan docs/migrations/001_midtrans_payments.sql'));
    }
    if (in_array('snap_token', $cols, true)) {
        $sql = "SELECT id, checkout_id, status, gateway_ref, (snap_token IS NOT NULL AND snap_token <> '') AS has_token, payment_type, gateway_status, amount, expires_at
                FROM payments WHERE gateway_ref LIKE 'TA-%'" . ($refArg !== '' ? ' AND gateway_ref = ?' : '') . ' ORDER BY id DESC LIMIT 5';
        $q = $pdo->prepare($sql);
        $q->execute($refArg !== '' ? [$refArg] : []);
        $rows = $q->fetchAll();
        if (!$rows) $say('GAGAL', $refArg !== '' ? 'tidak ada baris payments dengan gateway_ref ' . $refArg : 'belum ada pembayaran Midtrans (gateway_ref berawalan TA-). Buat checkout dulu di mode midtrans.');
        foreach ($rows as $r) {
            $say('INFO', sprintf('payments #%s checkout #%s | status=%s | token=%s | metode=%s | gateway_status=%s | Rp%s | batas %s | ref=%s',
                $r['id'], $r['checkout_id'], $r['status'], $r['has_token'] ? 'ada' : 'KOSONG', $r['payment_type'] ?: '-', $r['gateway_status'] ?: '-', number_format((int)$r['amount'], 0, ',', '.'), $r['expires_at'], $r['gateway_ref']));
        }
    }
} catch (Throwable $e) {
    $say('GAGAL', 'database: ' . $e->getMessage());
}

// ---------------------------------------------------------------- 5. status di Midtrans
echo "\n== 5. Status transaksi menurut Midtrans\n";
if (!$rows || $c['server_key'] === '') {
    $say('INFO', 'dilewati: tidak ada transaksi untuk diperiksa atau server_key kosong');
} else {
    $row = $rows[0];
    $say('INFO', 'memeriksa order_id ' . $row['gateway_ref'] . ' (baris terbaru; beri order_id lain sebagai argumen untuk memeriksa yang lain)');
    try {
        $res = midtrans_http('GET', midtrans_urls()['api'] . '/' . rawurlencode((string)$row['gateway_ref']) . '/status');
        $d = $res['data'];
        $code = (string)($d['status_code'] ?? $res['status']);
        if ($raw) echo json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        if ($code === '404') {
            $say('INFO', 'Midtrans belum punya transaksi dengan order_id ini (status_code 404). Ini FAKTA yang terbaca, bukan error aplikasi.');
            $say('INFO', 'Langkah berikutnya: di ThriftApp klik "Bayar sekarang", pilih metode bayar di pop-up sampai nomornya tampil, lalu jalankan alat ini lagi. Kalau nomor sudah tampil di pop-up tetapi hasilnya tetap 404, kirim keluaran ini apa adanya.');
        } elseif ($res['status'] === 401 || $res['status'] === 403 || $code === '401' || $code === '403') {
            $say('GAGAL', 'Midtrans menolak Server Key (kode ' . $code . '), sama seperti langkah 3. Perbaiki kunci dulu.');
        } elseif (!isset($d['transaction_status'])) {
            $say('GAGAL', 'respons tidak berisi transaction_status. HTTP ' . $res['status'] . ', status_code ' . $code . ', pesan: ' . ($d['status_message'] ?? '-'));
        } else {
            $say('OK', 'Midtrans mengenal transaksi ini');
            $say('INFO', 'transaction_status = ' . $d['transaction_status'] . ' | payment_type = ' . ($d['payment_type'] ?? '-') . ' | fraud_status = ' . ($d['fraud_status'] ?? '-'));
            $say('INFO', 'dibuat ' . ($d['transaction_time'] ?? '-') . ' | batas bayar ' . ($d['expiry_time'] ?? '-'));
            $gross = (int)round((float)($d['gross_amount'] ?? 0));
            $say($gross === (int)$row['amount'] ? 'OK' : 'GAGAL', 'jumlah Midtrans Rp' . number_format($gross, 0, ',', '.') . ' vs database Rp' . number_format((int)$row['amount'], 0, ',', '.'));
            foreach (($d['va_numbers'] ?? []) as $va) {
                $num = (string)($va['va_number'] ?? '');
                $say('INFO', 'NOMOR VA MENURUT MIDTRANS: bank ' . strtoupper((string)($va['bank'] ?? '?')) . ' | ' . $num . ' (' . strlen($num) . ' digit, hanya angka: ' . (ctype_digit($num) ? 'ya' : 'TIDAK') . ')');
                if (strtolower((string)($va['bank'] ?? '')) === 'bca') $say('INFO', 'Simulator BCA: https://simulator.sandbox.midtrans.com/bca/va/index | isi kolom "Virtual Account Number" dengan angka di atas saja (tanpa spasi), lalu klik "Inquire".');
                else $say('INFO', 'bank transaksi ini BUKAN BCA, jadi simulator BCA tidak cocok. Pakai simulator bank ' . strtoupper((string)($va['bank'] ?? '?')) . ' di docs.midtrans.com/docs/testing-payment-on-sandbox');
            }
            if (!empty($d['permata_va_number'])) $say('INFO', 'NOMOR VA PERMATA: ' . $d['permata_va_number']);
            if (!empty($d['bill_key'])) $say('INFO', 'MANDIRI BILL: biller_code ' . ($d['biller_code'] ?? '-') . ' | bill_key ' . $d['bill_key']);
            if ($d['transaction_status'] === 'expire') $say('GAGAL', 'transaksi sudah kedaluwarsa. Buat checkout baru.');
            if ($d['transaction_status'] === 'settlement') $say('INFO', 'sudah LUNAS di Midtrans. Klik "Cek status pembayaran" di ThriftApp supaya pesanan ikut berubah.');
        }
    } catch (Throwable $e) {
        $say('GAGAL', $e->getMessage());
    }
}

echo "\nRingkasan: {$counts['OK']} OK, {$counts['GAGAL']} GAGAL. Kirim seluruh keluaran ini bila perlu bantuan (kunci rahasia tidak ikut tercetak).\n";
exit($counts['GAGAL'] > 0 ? 1 : 0);
