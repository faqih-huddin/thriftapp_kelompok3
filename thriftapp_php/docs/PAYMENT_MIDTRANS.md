# ThriftApp — Pembayaran Midtrans (Snap)

Panduan ini menjelaskan cara kerja dan cara memasang pembayaran Midtrans di ThriftApp.
Secara bawaan aplikasi memakai **mode simulasi**. Midtrans baru aktif setelah `config/config.php` diubah.

## 1. Cara kerjanya (analogi kasir mal)

ThriftApp ibarat toko di dalam mal. Pembeli tidak membayar ke toko, tetapi ke **kasir mal** (Midtrans).
Kasir lalu **menelepon toko**: "Pesanan ini sudah lunas." Toko hanya percaya telepon dari kasir yang
membawa kode rahasia (signature). Toko tidak percaya omongan pembeli atau tampilan di browser.

```
Pembeli klik Bayar ─► ThriftApp minta token ke Midtrans ─► pop-up Snap terbuka
                                                              │
   ThriftApp ubah pesanan jadi lunas ◄── Midtrans mengirim kabar "lunas"
   (hanya dari webhook bertanda tangan ATAU tombol "Cek status pembayaran")
```

| Tahap | Kode | Keterangan |
| --- | --- | --- |
| 1. Checkout | `checkout_create` di `includes/actions.php` | Barang ditahan 30 menit, lalu `payment_create_gateway_transaction()` meminta Snap token |
| 2. Bayar | `render_payment()` di `includes/views_customer.php` | Tombol **Bayar sekarang** membuka pop-up Snap |
| 3a. Webhook | `POST /api/payments/midtrans/notify` | Midtrans memanggil URL ini. Tanda tangan diperiksa, lalu status diterapkan |
| 3b. Cek status | tombol **Cek status pembayaran** | Server menanyakan status ke API Midtrans. Dipakai di XAMPP tanpa tunnel |
| 4. Lunas | `checkout_mark_paid()` di `includes/payment.php` | Pesanan paid, barang sold, dana ditahan, penjual diberi tahu |

## 2. Pemasangan (sandbox)

1. **Daftar** di https://dashboard.midtrans.com/register, verifikasi email, lalu masuk.
   Pilih environment **Sandbox** lewat dropdown di kiri atas dashboard.
2. **Ambil kunci** di *Settings > Access Keys* (https://dashboard.sandbox.midtrans.com/settings/access-keys).
   - **Client Key:** klik ikon mata, lalu salin.
   - **Server Key:** klik *Generate server key*, isi nama, beri izin untuk produk yang dipakai
     (Snap, serta Core API untuk cek status dan pembatalan), lalu *Generate*.
     **Server Key hanya tampil sekali.** Simpan segera. Kunci tanpa izin ditolak Midtrans dengan HTTP 403.
   - **Signature Secret Key** (tab *Payment*): dipakai untuk memeriksa keaslian webhook. Menurut dokumentasi Access Keys,
     sejak 28 Oktober 2026 tanda tangan webhook memakai kunci ini, bukan Server Key. Salin ke `signature_key`.
     Untuk tombol **Cek status pembayaran** kunci ini tidak diperlukan.
3. **Database.** Instalasi baru: import `thriftapp_database.sql` (kolom baru sudah ada).
   Database lama: tidak perlu berbuat apa-apa. Kolom baru di tabel `payments` ditambahkan otomatis saat halaman web
   pertama dibuka (butuh hak ALTER, yang dimiliki akun `root` bawaan XAMPP). Cara manual bila otomatis gagal:
   jalankan `docs/migrations/001_midtrans_payments.sql` sekali lewat phpMyAdmin.
4. **Config.** Salin `config/config.example.php` menjadi `config/config.php` bila belum ada, lalu isi:

   ```php
   'payment' => [
       'mode' => 'midtrans',
       'midtrans' => [
           'server_key' => '...',                 // rahasia, dari "Generate server key"
           'client_key' => '...',                 // dari tab Payment
           'signature_key' => '',                 // Signature Secret Key (rahasia), untuk webhook
           'is_production' => false,
           'ca_bundle' => '',                     // lihat bagian Masalah umum
       ],
   ],
   ```
5. **Coba.** Login sebagai `rani@contoh.id` (kata sandi `password`), checkout, lalu klik **Bayar sekarang**.

Untuk kembali ke simulasi, ubah `'mode'` menjadi `'simulation'`.

## 3. Menguji pembayaran di sandbox

Jangan pernah membayar transaksi sandbox dengan uang sungguhan.

| Metode | Cara uji |
| --- | --- |
| Virtual account BCA | Pilih BCA di pop-up, salin nomor VA, lalu bayar di https://simulator.sandbox.midtrans.com/bca/va/index |
| VA bank lain | Simulator per bank ada di https://docs.midtrans.com/docs/testing-payment-on-sandbox |
| Kartu | Nomor `4811 1111 1111 1114`, expiry bulan `01` tahun `30`, CVV `123`, OTP `112233` |
| QRIS | Salin URL gambar QR, masukkan ke https://simulator.sandbox.midtrans.com/v2/qris/index |

Setelah membayar di simulator, kembali ke ThriftApp lalu klik **Cek status pembayaran**.

### Menguji webhook di komputer sendiri

Midtrans tidak bisa mengirim notifikasi ke `localhost`. Ada dua cara:

- **Tanpa tunnel (disarankan untuk demo):** kirim notifikasi palsu bertanda tangan dari terminal.

  ```
  php docs/tools/kirim_notifikasi_uji.php <gateway_ref> <total_rupiah> settlement
  ```

  `gateway_ref` ada di tabel `payments` (contoh `TA-12-a1b2c3`). Status lain: `pending`, `expire`, `cancel`, `deny`.
- **Dengan tunnel:** jalankan ngrok atau Cloudflare Tunnel ke port Apache. Lalu isi *Payment Notification URL*
  di dashboard (menurut dokumentasi: *Settings > Configuration*) dengan
  `https://<alamat-tunnel>/thriftapp_php/api/payments/midtrans/notify`.

## 4. Arti status Midtrans di ThriftApp

| `transaction_status` | Tindakan |
| --- | --- |
| `settlement`, atau `capture` dengan `fraud_status=accept` | Checkout lunas. Pesanan paid, barang sold, dana ditahan |
| `pending` | Hanya dicatat. Pembeli belum selesai membayar |
| `deny` | Hanya dicatat. Pembeli boleh mencoba metode lain sampai batas waktu |
| `expire`, `cancel` | Checkout ditutup dan barang yang ditahan dilepas |

**Bayar telat.** Batas bayar di Midtrans disamakan dengan batas checkout (30 menit). Kalau uang tetap masuk
setelah checkout kedaluwarsa:
- barang masih bebas (status `active`): pesanan dilanjutkan;
- barang sudah diambil orang lain: dibuat catatan refund berstatus `pending` di tabel `refunds`, dan pembeli diberi notifikasi.

## 5. Keamanan

- **Server Key rahasia.** Hanya di `config/config.php` lokal. Repo kelompok ini **publik**.
  Hati-hati: `config/config.php` **sudah dilacak git** di repo (isi aslinya hanya akun MySQL lokal), jadi `.gitignore`
  TIDAK melindunginya. Sebelum commit, jalankan `git diff --cached --name-only`. Daftarnya tidak boleh memuat `config/config.php`.
  Bila `config.php` di komputermu berisi kunci Midtrans, minta git mengabaikan perubahannya:
  `git update-index --skip-worktree thriftapp_php/config/config.php` (balikkan dengan `--no-skip-worktree`).
  Saran jangka panjang (sepakati dulu dengan kelompok): berhenti melacak `config.php` dan pakai `config.example.php` sebagai contoh.
  Jangan pernah meng-commit kunci. Kalau terlanjur, cabut kunci di dashboard lalu buat yang baru.
- **Status lunas hanya dari Midtrans.** Hasil pop-up di browser tidak dipercaya. Server memverifikasi lewat
  webhook bertanda tangan (`SHA512(order_id + status_code + gross_amount + kunci rahasia)`) atau API status.
  Kunci rahasianya Signature Secret Key. Server Key diterima sebagai cadangan karena halaman dokumentasi webhook yang lama masih menyebutnya.
- **Tombol simulasi dimatikan** saat mode Midtrans aktif. Kalau tidak, pembeli bisa melunasi pesanan tanpa membayar.
- **Jumlah dicocokkan.** Notifikasi dengan `gross_amount` yang berbeda dari total checkout ditolak (HTTP 400).
- **Idempoten.** Notifikasi ganda atau bersamaan hanya diproses sekali (baris checkout dikunci dengan `FOR UPDATE`).
- Verifikasi SSL pada cURL tetap aktif. Jangan dimatikan.

## 6. Masalah umum

| Gejala | Penyebab dan perbaikan |
| --- | --- |
| "Tidak bisa menghubungi Midtrans ... SSL certificate problem" | cURL di XAMPP tidak punya sertifikat CA. Unduh `cacert.pem`, lalu isi `ca_bundle` dengan path-nya, atau set `curl.cainfo` di `php.ini` |
| "Midtrans belum dikonfigurasi" | `server_key` atau `client_key` kosong di `config/config.php` |
| "Midtrans menolak permintaan (HTTP 403)" | Server Key tidak punya izin untuk produk yang dipakai. Generate ulang dengan izin yang benar |
| "Midtrans menolak permintaan (HTTP 401)" | Server Key salah, atau memakai kunci production di sandbox (atau sebaliknya) |
| Halaman bayar menampilkan "Coba lagi" | Token Snap gagal dibuat. Periksa internet dan kunci, lalu klik **Coba lagi** |
| Status tidak berubah setelah bayar | Klik **Cek status pembayaran**. Webhook tidak sampai ke localhost tanpa tunnel |
| Webhook membalas 409 `MIDTRANS_DISABLED` | `'mode'` di config bukan `'midtrans'` |
| Webhook membalas 403 `SIGNATURE_INVALID` | `signature_key` (dan `server_key`) di config berbeda dengan akun yang mengirim notifikasi. Salin ulang Signature Secret Key dari environment yang sama |

### Diagnosa otomatis

Alat ini hanya membaca, tidak mengubah data. Ia memeriksa dari lapisan dasar ke atas (PHP, config, kunci dan koneksi
ke Midtrans, database, status transaksi, nomor VA) dan mencetak bukti di tiap langkah. Kunci rahasia tidak dicetak.
Client Key diuji langsung ke Midtrans sandbox lewat endpoint resmi *Get Card Token* (kartu uji sandbox, tanpa uang).
Respons 200 membuktikan Client Key diterima. Awalan kunci tidak menentukan environment: kunci sandbox di dashboard
baru bisa berawalan `Mid-client-` tanpa `SB-`. Pastikan kolom *Environment* di dashboard bertuliskan **Sandbox** saat menyalin kunci.

```
C:\xampp\php\php.exe docs\tools\cek_midtrans.php              (transaksi terbaru)
C:\xampp\php\php.exe docs\tools\cek_midtrans.php TA-12-a1b2c3  (satu order_id)
C:\xampp\php\php.exe docs\tools\cek_midtrans.php --raw         (tampilkan respons mentah Midtrans)
```

Alat ini memakai `php.ini` versi terminal (CLI). Apache bisa memakai `php.ini` lain. Jadi lulus di terminal
membuktikan kunci dan koneksi benar, tetapi tidak membuktikan pengaturan `php.ini` milik Apache.

## 7. Batasan yang perlu diketahui

- **Refund belum memanggil API Midtrans.** Pembatalan pesanan yang sudah dibayar, refund komplain, dan refund telat
  hanya tercatat di database. Pengembalian dana sungguhan harus dilakukan manual lewat dashboard Midtrans.
- Belum ada layar admin untuk refund berstatus `pending`. Lihat lewat tabel `refunds`.
- Biaya layanan tidak ikut dihitung pada refund per pesanan (refund = total pesanan: barang + ongkir).
- Metode bayar dipilih pembeli di pop-up Midtrans. Pilihan metode di halaman checkout tidak dipakai pada mode Midtrans.
- Mode production (`is_production => true`) belum diuji. Ikuti panduan resmi Midtrans sebelum beralih.

## Sumber

- [Snap Integration Guide](https://docs.midtrans.com/docs/snap-snap-integration-guide)
- [HTTP(S) Notification / Webhooks](https://docs.midtrans.com/docs/https-notification-webhooks)
- [Best practices to handle notification](https://docs.midtrans.com/reference/best-practices-to-handle-notification)
- [Access Keys](https://docs.midtrans.com/docs/access-keys)
- [Testing Payment on Sandbox](https://docs.midtrans.com/docs/testing-payment-on-sandbox)
