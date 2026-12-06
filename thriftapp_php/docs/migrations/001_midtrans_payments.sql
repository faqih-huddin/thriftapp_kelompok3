-- Migrasi untuk database ThriftApp yang SUDAH di-import sebelum integrasi Midtrans.
-- Instalasi baru tidak perlu menjalankan file ini: kolomnya sudah ada di thriftapp_database.sql.
-- Jalankan sekali lewat phpMyAdmin (tab SQL) pada database "thriftapp".

ALTER TABLE payments
  ADD COLUMN snap_token     VARCHAR(100) NULL AFTER gateway_ref,
  ADD COLUMN payment_type   VARCHAR(30)  NULL AFTER snap_token,
  ADD COLUMN gateway_status VARCHAR(20)  NULL AFTER payment_type,
  ADD KEY idx_payments_gateway_ref (gateway_ref);
