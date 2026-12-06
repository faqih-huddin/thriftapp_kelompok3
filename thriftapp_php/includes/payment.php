<?php
declare(strict_types=1);

/**
 * Pembayaran ThriftApp: mode simulasi (bawaan) atau Midtrans Snap.
 *
 * Tanpa Composer; memakai cURL langsung agar mudah dijalankan di XAMPP.
 *
 * Alur Midtrans:
 *  1. checkout_create        -> payment_create_gateway_transaction() meminta Snap token
 *  2. Halaman bayar          -> pop-up Snap dibuka memakai token itu
 *  3. Midtrans mengirim notifikasi (webhook) ATAU pembeli menekan "Cek status pembayaran"
 *  4. payment_apply_gateway_status() -> checkout_mark_paid() mengubah pesanan menjadi lunas
 *
 * Aturan keamanan: status "lunas" hanya boleh berasal dari (a) webhook bertanda tangan atau
 * (b) pertanyaan server-ke-server ke API status Midtrans. Hasil pop-up di browser tidak dipercaya.
 */

class PaymentBadRequest extends RuntimeException {}
class PaymentForbidden extends RuntimeException {}

function payment_config(): array {
    $cfg = $GLOBALS['config']['payment'] ?? [];
    $mid = $cfg['midtrans'] ?? [];
    return [
        'mode'          => (string)($cfg['mode'] ?? 'simulation'),
        'server_key'    => trim((string)($mid['server_key'] ?? '')),
        // Signature Secret Key: dipakai Midtrans untuk menandatangani webhook (lihat midtrans_signature_valid).
        'signature_key' => trim((string)($mid['signature_key'] ?? '')),
        'client_key'    => trim((string)($mid['client_key'] ?? '')),
        'is_production' => (bool)($mid['is_production'] ?? false),
        'ca_bundle'     => trim((string)($mid['ca_bundle'] ?? '')),
        // Dua opsi di bawah hanya untuk pengujian dengan server Midtrans palsu.
        'snap_url'      => trim((string)($mid['snap_url'] ?? '')),
        'api_url'       => trim((string)($mid['api_url'] ?? '')),
    ];
}

function payment_mode(): string {
    return payment_config()['mode'] === 'midtrans' ? 'midtrans' : 'simulation';
}

function midtrans_require_config(): void {
    $c = payment_config();
    if ($c['server_key'] === '' || $c['client_key'] === '') {
        throw new RuntimeException('Midtrans belum dikonfigurasi. Isi server_key dan client_key pada config/config.php.');
    }
}

function midtrans_urls(): array {
    $c = payment_config();
    $prod = $c['is_production'];
    return [
        'snap'    => $c['snap_url'] !== '' ? $c['snap_url'] : ($prod ? 'https://app.midtrans.com/snap/v1/transactions' : 'https://app.sandbox.midtrans.com/snap/v1/transactions'),
        'api'     => rtrim($c['api_url'] !== '' ? $c['api_url'] : ($prod ? 'https://api.midtrans.com/v2' : 'https://api.sandbox.midtrans.com/v2'), '/'),
        'snap_js' => $prod ? 'https://app.midtrans.com/snap/snap.js' : 'https://app.sandbox.midtrans.com/snap/snap.js',
    ];
}

/** Panggilan HTTP ke Midtrans. Autentikasi Basic: Server Key sebagai username, password kosong. */
function midtrans_http(string $method, string $url, ?array $body = null): array {
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Ekstensi cURL PHP belum aktif. Aktifkan extension=curl di php.ini lalu restart Apache.');
    }
    $c = payment_config();
    $ch = curl_init($url);
    $opts = [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_USERPWD        => $c['server_key'] . ':',
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Content-Type: application/json'],
    ];
    // Verifikasi SSL tetap aktif. Bila XAMPP error "unable to get local issuer certificate", isi ca_bundle.
    if ($c['ca_bundle'] !== '') $opts[CURLOPT_CAINFO] = $c['ca_bundle'];
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    if ($raw === false) {
        throw new RuntimeException('Tidak bisa menghubungi Midtrans: ' . $error . '. Jika ini error SSL di XAMPP, isi payment.midtrans.ca_bundle dengan path cacert.pem.');
    }
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) throw new RuntimeException('Respons Midtrans tidak dapat dibaca (HTTP ' . $status . ').');
    return ['status' => $status, 'data' => $data];
}

/**
 * Database lama (di-import sebelum Midtrans ditambahkan) belum punya kolom pembayaran gateway. Fungsi ini menambahkannya
 * otomatis, jadi anggota kelompok yang hanya menarik kode terbaru tidak perlu menjalankan migrasi manual.
 * Aman dipanggil berulang dan bersamaan; hasilnya dicatat di sesi. Berkas docs/migrations/001_midtrans_payments.sql
 * tetap ada sebagai cara manual.
 */
function payment_ensure_schema(PDO $pdo): void {
    if (!empty($_SESSION['_payments_schema_ok'])) return;
    $cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments'")->fetchAll(PDO::FETCH_COLUMN);
    if (!$cols) return; // tabel belum ada: database belum di-import
    $wanted = [
        'snap_token'     => 'VARCHAR(100) NULL AFTER gateway_ref',
        'payment_type'   => 'VARCHAR(30) NULL AFTER snap_token',
        'gateway_status' => 'VARCHAR(20) NULL AFTER payment_type',
    ];
    foreach ($wanted as $name => $definition) {
        if (in_array($name, $cols, true)) continue;
        try { $pdo->exec("ALTER TABLE payments ADD COLUMN $name $definition"); }
        catch (Throwable $e) { if (!str_contains($e->getMessage(), 'Duplicate column')) throw $e; } // request lain sudah menambahkannya
    }
    $hasIndex = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND INDEX_NAME = 'idx_payments_gateway_ref'")->fetchColumn();
    if ($hasIndex === 0) {
        try { $pdo->exec('ALTER TABLE payments ADD KEY idx_payments_gateway_ref (gateway_ref)'); }
        catch (Throwable $e) { if (!str_contains($e->getMessage(), 'Duplicate key name')) throw $e; }
    }
    $_SESSION['_payments_schema_ok'] = true;
}

/** signature_key notifikasi = SHA512(order_id + status_code + gross_amount + kunci rahasia). */
function midtrans_signature(string $orderId, string $statusCode, string $grossAmount, string $secret): string {
    return hash('sha512', $orderId . $statusCode . $grossAmount . $secret);
}

/**
 * Memeriksa signature_key webhook. Dokumentasi Access Keys Midtrans: sejak 28 Oktober 2026 kuncinya
 * Signature Secret Key (bukan Server Key). Halaman dokumentasi webhook lama masih menyebut Server Key,
 * jadi keduanya diterima. Keduanya rahasia yang hanya diketahui Midtrans dan pemilik akun.
 */
function midtrans_signature_valid(array $n): bool {
    $c = payment_config();
    $given = strtolower((string)$n['signature_key']);
    foreach (array_filter([$c['signature_key'], $c['server_key']], fn($k) => $k !== '') as $secret) {
        if (hash_equals(midtrans_signature((string)$n['order_id'], (string)$n['status_code'], (string)$n['gross_amount'], $secret), $given)) return true;
    }
    return false;
}

function payment_cut(string $text, int $length): string {
    return function_exists('mb_substr') ? mb_substr($text, 0, $length, 'UTF-8') : substr($text, 0, $length);
}

function payment_log_status(int $orderId, string $status, string $note): void {
    db()->prepare('INSERT INTO order_status_logs (order_id,status,note,actor_id) VALUES (?,?,?,NULL)')->execute([$orderId, $status, $note]);
}

function payment_notify(int $userId, string $type, string $title, string $body, int $orderId): void {
    db()->prepare("INSERT INTO notifications (user_id,type,title,body,related_type,related_id) VALUES (?,?,?,?, 'order',?)")->execute([$userId, $type, $title, $body, $orderId]);
}

/** Meminta Snap token untuk sebuah checkout. Aman dipanggil ulang: token yang sudah ada dipakai lagi. */
function payment_create_gateway_transaction(int $checkoutId): string {
    midtrans_require_config();
    $pdo = db();
    $q = $pdo->prepare('SELECT c.*, u.name AS buyer_name, u.email AS buyer_email, u.phone AS buyer_phone,
                               p.id AS payment_id, p.amount AS payment_amount
                        FROM checkouts c
                        JOIN users u ON u.id = c.buyer_id
                        JOIN payments p ON p.checkout_id = c.id
                        WHERE c.id = ? LIMIT 1');
    $q->execute([$checkoutId]);
    $co = $q->fetch();
    if (!$co) throw new RuntimeException('Checkout tidak ditemukan.');
    if ($co['status'] !== 'awaiting_payment') throw new RuntimeException('Checkout ini sudah tidak menunggu pembayaran.');

    $minutes = (int)ceil((strtotime((string)$co['payment_expires_at']) - time()) / 60);
    if ($minutes < 1) throw new RuntimeException('Batas pembayaran sudah habis.');
    $gross = (int)$co['payment_amount'];

    // Rincian barang di halaman Midtrans. Hanya dikirim bila jumlahnya persis sama dengan total.
    $items = [];
    $sum = 0;
    $it = $pdo->prepare('SELECT oi.product_id, oi.title_snapshot, oi.price_snapshot
                         FROM order_items oi JOIN orders o ON o.id = oi.order_id
                         WHERE o.checkout_id = ? ORDER BY oi.id');
    $it->execute([$checkoutId]);
    foreach ($it->fetchAll() as $row) {
        $items[] = ['id' => 'P' . $row['product_id'], 'price' => (int)$row['price_snapshot'], 'quantity' => 1, 'name' => payment_cut((string)$row['title_snapshot'], 50)];
        $sum += (int)$row['price_snapshot'];
    }
    if ((int)$co['shipping_total'] > 0) { $items[] = ['id' => 'SHIPPING', 'price' => (int)$co['shipping_total'], 'quantity' => 1, 'name' => 'Ongkos kirim']; $sum += (int)$co['shipping_total']; }
    if ((int)$co['service_fee'] > 0)    { $items[] = ['id' => 'FEE', 'price' => (int)$co['service_fee'], 'quantity' => 1, 'name' => 'Biaya layanan']; $sum += (int)$co['service_fee']; }

    // Satu transaksi Midtrans per percobaan. Akhiran acak mencegah bentrok order_id antar anggota tim
    // yang memakai satu akun sandbox dengan database lokal masing-masing.
    $orderId = 'TA-' . $checkoutId . '-' . bin2hex(random_bytes(3));
    $body = [
        'transaction_details' => ['order_id' => $orderId, 'gross_amount' => $gross],
        'customer_details' => array_filter([
            'first_name' => payment_cut((string)$co['buyer_name'], 100),
            'email' => (string)$co['buyer_email'],
            'phone' => (string)$co['buyer_phone'],
        ]),
        // Batas bayar di Midtrans disamakan dengan batas checkout ThriftApp.
        'expiry' => ['unit' => 'minutes', 'duration' => min(1440, $minutes)],
    ];
    if ($sum === $gross) $body['item_details'] = $items;

    // Kunci baris pembayaran supaya klik ganda tidak membuat dua transaksi Midtrans.
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT snap_token FROM payments WHERE id = ? FOR UPDATE');
        $lock->execute([(int)$co['payment_id']]);
        $existing = (string)$lock->fetchColumn();
        if ($existing !== '') { $pdo->commit(); return $existing; }

        $res = midtrans_http('POST', midtrans_urls()['snap'], $body);
        $token = (string)($res['data']['token'] ?? '');
        if (!in_array($res['status'], [200, 201], true) || $token === '') {
            $msg = $res['data']['error_messages'] ?? $res['data']['status_message'] ?? 'tidak diketahui';
            throw new RuntimeException('Midtrans menolak permintaan (HTTP ' . $res['status'] . '): ' . (is_array($msg) ? implode('; ', $msg) : (string)$msg));
        }
        $pdo->prepare('UPDATE payments SET gateway_ref = ?, snap_token = ?, va_number = NULL WHERE id = ?')->execute([$orderId, $token, (int)$co['payment_id']]);
        $pdo->commit();
        return $token;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Menanyakan status transaksi ke API Midtrans (server ke server), lalu menerapkannya. */
function payment_sync_status(int $checkoutId): array {
    midtrans_require_config();
    $q = db()->prepare('SELECT * FROM payments WHERE checkout_id = ? LIMIT 1');
    $q->execute([$checkoutId]);
    $payment = $q->fetch();
    if (!$payment || empty($payment['gateway_ref'])) {
        return ['state' => 'pending', 'message' => 'Pembayaran Midtrans belum dibuat. Klik "Coba lagi".'];
    }
    $res = midtrans_http('GET', midtrans_urls()['api'] . '/' . rawurlencode((string)$payment['gateway_ref']) . '/status');
    $data = $res['data'];
    $code = (string)($data['status_code'] ?? $res['status']);
    // Midtrans membalas 404 selama pembeli belum memilih metode bayar.
    if ($code === '404') return ['state' => 'pending', 'message' => 'Belum ada pembayaran tercatat di Midtrans. Selesaikan pembayaran dulu, lalu cek lagi.'];
    if (!isset($data['transaction_status']) || (string)($data['order_id'] ?? '') !== (string)$payment['gateway_ref']) {
        throw new RuntimeException('Respons status Midtrans tidak sesuai (kode ' . $code . ').');
    }
    return payment_apply_gateway_status($payment, $data);
}

/** Webhook: memverifikasi tanda tangan, lalu menerapkan status. Dipanggil oleh server Midtrans. */
function payment_handle_notification(array $n): array {
    midtrans_require_config();
    foreach (['order_id', 'status_code', 'gross_amount', 'signature_key', 'transaction_status'] as $field) {
        if (!isset($n[$field]) || !is_scalar($n[$field])) throw new PaymentBadRequest('Field ' . $field . ' wajib ada.');
    }
    if (!midtrans_signature_valid($n)) throw new PaymentForbidden('Signature tidak valid.');

    $q = db()->prepare('SELECT * FROM payments WHERE gateway_ref = ? LIMIT 1');
    $q->execute([(string)$n['order_id']]);
    $payment = $q->fetch();
    // order_id tidak dikenal (misalnya tombol "Test notification" di dashboard): balas sukses supaya tidak diulang.
    if (!$payment) return ['state' => 'ignored', 'message' => 'order_id tidak dikenal.'];
    return payment_apply_gateway_status($payment, $n);
}

/** Menerjemahkan transaction_status Midtrans menjadi perubahan data ThriftApp. */
function payment_apply_gateway_status(array $payment, array $n): array {
    // Jumlah dari gateway harus sama persis dengan jumlah checkout kita ("246000.00" -> 246000).
    if ((int)round((float)($n['gross_amount'] ?? 0)) !== (int)$payment['amount']) {
        throw new PaymentBadRequest('Jumlah pembayaran tidak cocok dengan data checkout.');
    }
    $status = strtolower(trim((string)($n['transaction_status'] ?? '')));
    $fraud = strtolower(trim((string)($n['fraud_status'] ?? 'accept')));
    $meta = ['payment_type' => substr(trim((string)($n['payment_type'] ?? '')), 0, 30), 'gateway_status' => substr($status, 0, 20)];
    $checkoutId = (int)$payment['checkout_id'];

    if ($status === 'settlement' || ($status === 'capture' && $fraud === 'accept')) {
        return checkout_mark_paid($checkoutId, $meta, true);
    }
    if ($status === 'expire' || $status === 'cancel') {
        return checkout_release_unpaid($checkoutId, $status, $meta);
    }
    // pending, deny, capture dengan fraud challenge, dll: hanya dicatat. Status final tidak boleh ditimpa.
    db()->prepare("UPDATE payments SET gateway_status = ?, payment_type = COALESCE(NULLIF(?, ''), payment_type) WHERE id = ? AND status <> 'paid'")
        ->execute([$meta['gateway_status'], $meta['payment_type'], (int)$payment['id']]);
    if ($status === 'deny') return ['state' => 'failed', 'message' => 'Pembayaran ditolak. Coba metode lain sebelum batas waktu habis.'];
    return ['state' => 'pending', 'message' => 'Pembayaran belum selesai. Selesaikan pembayaran di jendela Midtrans.'];
}

/**
 * Mengubah checkout menjadi lunas. Dipakai oleh mode simulasi, webhook, dan cek status.
 * Idempoten: dikunci dengan SELECT ... FOR UPDATE, jadi notifikasi ganda tidak memproses dua kali.
 *
 * $moneyReceived = true berarti gateway sudah memastikan uang masuk. Pada kasus itu batas waktu lokal
 * diabaikan: kalau barang masih bebas pesanan dilanjutkan, kalau tidak dibuat catatan refund (pending).
 */
function checkout_mark_paid(int $checkoutId, array $meta = [], bool $moneyReceived = false): array {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM checkouts WHERE id = ? FOR UPDATE');
        $q->execute([$checkoutId]);
        $co = $q->fetch();
        if (!$co) throw new RuntimeException('Checkout tidak ditemukan.');
        if ($co['status'] === 'paid') { $pdo->commit(); return ['state' => 'already_paid', 'message' => 'Pembayaran ini sudah tercatat.']; }

        // Uang yang sudah pernah diproses tidak boleh diproses lagi. Kasus: pembayaran telat yang berakhir
        // di antrean refund. Notifikasi ulang dari Midtrans tidak boleh membuat catatan refund ganda.
        $pq = $pdo->prepare('SELECT id, status FROM payments WHERE checkout_id = ? LIMIT 1 FOR UPDATE');
        $pq->execute([$checkoutId]);
        $payRow = $pq->fetch() ?: null;
        $paymentId = $payRow['id'] ?? null;
        if ($payRow && $payRow['status'] === 'paid') {
            $pdo->commit();
            return ['state' => 'refund_needed', 'message' => 'Pembayaran sudah tercatat dan menunggu refund.'];
        }

        $oq = $pdo->prepare('SELECT * FROM orders WHERE checkout_id = ? ORDER BY id FOR UPDATE');
        $oq->execute([$checkoutId]);
        $orders = $oq->fetchAll();

        $toPay = [];
        $toRefund = [];
        $late = false;
        if ($co['status'] === 'awaiting_payment') {
            if (!$moneyReceived && strtotime((string)$co['payment_expires_at']) < time()) throw new RuntimeException('Batas pembayaran habis. Silakan checkout ulang.');
            foreach ($orders as $o) if ($o['status'] === 'awaiting_payment') $toPay[] = $o;
        } elseif ($moneyReceived) {
            $late = true;
            foreach ($orders as $o) {
                if (!in_array($o['status'], ['expired', 'cancelled'], true)) continue;
                if ($co['status'] === 'expired' && payment_products_free((int)$o['id'])) $toPay[] = $o; else $toRefund[] = $o;
            }
        } else {
            throw new RuntimeException('Batas pembayaran habis. Silakan checkout ulang.');
        }

        foreach ($toPay as $o) {
            $oid = (int)$o['id'];
            $pdo->prepare("UPDATE orders SET status='paid',paid_at=NOW(),ship_deadline_at=DATE_ADD(NOW(),INTERVAL 48 HOUR),processing_at=NOW(),cancel_reason=NULL,cancelled_at=NULL WHERE id=?")->execute([$oid]);
            $pdo->prepare("UPDATE products p JOIN order_items oi ON oi.product_id=p.id SET p.status='sold',p.sold_at=NOW(),p.reserved_until=NULL WHERE oi.order_id=?")->execute([$oid]);
            $pdo->prepare("INSERT INTO wallet_transactions (shop_id,order_id,type,bucket,amount,note) VALUES (?,?,'hold','held',?,?)")
                ->execute([(int)$o['shop_id'], $oid, (int)$o['items_total'], 'Dana pesanan ' . $o['order_number'] . ' ditahan platform']);
            if ((int)$o['commission'] > 0) {
                $pdo->prepare("INSERT INTO wallet_transactions (shop_id,order_id,type,bucket,amount,note) VALUES (?,?,'commission','held',?,?)")
                    ->execute([(int)$o['shop_id'], $oid, -(int)$o['commission'], 'Komisi platform 5% ' . $o['order_number']]);
            }
            payment_log_status($oid, 'paid', $late ? 'Pembayaran diterima setelah batas waktu; barang masih tersedia, pesanan dilanjutkan.' : 'Pembayaran diterima. Dana ditahan platform.');
            $sq = $pdo->prepare('SELECT user_id FROM shops WHERE id = ?');
            $sq->execute([(int)$o['shop_id']]);
            payment_notify((int)$sq->fetchColumn(), 'order_paid', 'Pesanan baru dibayar', 'Pesanan ' . $o['order_number'] . ' sudah dibayar. Kirim dalam 2x24 jam.', $oid);
        }

        foreach ($toRefund as $o) {
            $oid = (int)$o['id'];
            $pdo->prepare("INSERT INTO refunds (order_id,payment_id,type,amount,status) VALUES (?,?,'cancelled',?,'pending')")->execute([$oid, $paymentId, (int)$o['total']]);
            payment_log_status($oid, (string)$o['status'], 'Pembayaran masuk setelah barang tidak tersedia. Refund menunggu diproses.');
            payment_notify((int)$o['buyer_id'], 'order_cancelled', 'Pembayaran diterima, barang tidak tersedia', 'Pesanan ' . $o['order_number'] . ' tidak dapat dilanjutkan karena barang sudah tidak tersedia. Dana akan direfund.', $oid);
        }

        if (!$toPay && !$toRefund) { $pdo->commit(); return ['state' => 'noop', 'message' => 'Tidak ada pesanan yang perlu diperbarui.']; }

        $pdo->prepare("UPDATE payments SET status='paid',paid_at=COALESCE(paid_at,NOW()),payment_type=COALESCE(NULLIF(?, ''),payment_type),gateway_status=COALESCE(?,gateway_status) WHERE checkout_id=? AND status IN ('pending','expired','failed')")
            ->execute([(string)($meta['payment_type'] ?? ''), $meta['gateway_status'] ?? null, $checkoutId]);
        if ($toPay) $pdo->prepare("UPDATE checkouts SET status='paid' WHERE id=?")->execute([$checkoutId]);
        $pdo->commit();

        if ($toPay) {
            return ['state' => 'paid', 'message' => 'Pembayaran berhasil. Dana ditahan sampai pesanan selesai.' . ($toRefund ? ' Sebagian pesanan tidak tersedia dan direfund.' : '')];
        }
        return ['state' => 'refund_needed', 'message' => 'Pembayaran masuk setelah batas waktu dan barang sudah tidak tersedia. Dana akan direfund.'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Barang pada sebuah pesanan dianggap bebas bila semuanya berstatus active (tidak dipesan orang lain). */
function payment_products_free(int $orderId): bool {
    $q = db()->prepare('SELECT p.status FROM order_items oi JOIN products p ON p.id = oi.product_id WHERE oi.order_id = ? FOR UPDATE');
    $q->execute([$orderId]);
    $rows = $q->fetchAll(PDO::FETCH_COLUMN);
    if (!$rows) return false;
    foreach ($rows as $status) if ($status !== 'active') return false;
    return true;
}

/** Midtrans melaporkan expire atau cancel: lepas barang yang ditahan dan tutup checkout. */
function checkout_release_unpaid(int $checkoutId, string $reason, array $meta = []): array {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT * FROM checkouts WHERE id = ? FOR UPDATE');
        $q->execute([$checkoutId]);
        $co = $q->fetch();
        if (!$co) throw new RuntimeException('Checkout tidak ditemukan.');
        if ($co['status'] !== 'awaiting_payment') {
            $pdo->commit();
            return ['state' => $co['status'] === 'paid' ? 'already_paid' : 'noop', 'message' => 'Checkout sudah berstatus ' . $co['status'] . '.'];
        }
        $cancelled = $reason === 'cancel';
        $pdo->prepare('UPDATE checkouts SET status = ? WHERE id = ?')->execute([$cancelled ? 'cancelled' : 'expired', $checkoutId]);
        $pdo->prepare("UPDATE payments SET status = ?, gateway_status = ? WHERE checkout_id = ? AND status = 'pending'")
            ->execute([$cancelled ? 'failed' : 'expired', (string)($meta['gateway_status'] ?? $reason), $checkoutId]);
        $oq = $pdo->prepare("SELECT id FROM orders WHERE checkout_id = ? AND status = 'awaiting_payment'");
        $oq->execute([$checkoutId]);
        foreach ($oq->fetchAll(PDO::FETCH_COLUMN) as $orderId) {
            $pdo->prepare("UPDATE products p JOIN order_items oi ON oi.product_id=p.id SET p.status='active',p.reserved_until=NULL WHERE oi.order_id=? AND p.status='reserved'")->execute([(int)$orderId]);
            $pdo->prepare('UPDATE orders SET status = ?, cancel_reason = ?, cancelled_at = NOW() WHERE id = ?')
                ->execute([$cancelled ? 'cancelled' : 'expired', $cancelled ? 'admin' : 'payment_timeout', (int)$orderId]);
            payment_log_status((int)$orderId, $cancelled ? 'cancelled' : 'expired', $cancelled ? 'Transaksi dibatalkan di Midtrans.' : 'Batas pembayaran terlewati (dilaporkan Midtrans).');
        }
        $pdo->commit();
        return ['state' => $cancelled ? 'cancelled' : 'expired', 'message' => 'Batas pembayaran habis. Silakan checkout ulang.'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Pembeli membatalkan checkout sebelum bayar: batalkan juga transaksi di Midtrans (upaya terbaik). */
function payment_cancel_gateway(int $checkoutId): void {
    try {
        midtrans_require_config();
        $q = db()->prepare('SELECT gateway_ref FROM payments WHERE checkout_id = ? LIMIT 1');
        $q->execute([$checkoutId]);
        $ref = (string)$q->fetchColumn();
        if ($ref === '') return;
        midtrans_http('POST', midtrans_urls()['api'] . '/' . rawurlencode($ref) . '/cancel');
    } catch (Throwable $e) {
        error_log('ThriftApp Midtrans cancel: ' . $e->getMessage());
    }
}
