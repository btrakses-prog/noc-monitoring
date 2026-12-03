-- Jalankan sekali pada database MikroTik NOC v0.1.0
ALTER TABLE routers
  ADD COLUMN connection_type ENUM('public','vpn') NOT NULL DEFAULT 'vpn' AFTER host,
  ADD COLUMN timeout_seconds INT NOT NULL DEFAULT 5 AFTER api_port;
-- Port API biasa dipatok ke TCP 8728; kredensial tetap tersimpan terenkripsi.
UPDATE routers SET api_port=8728, connection_type='vpn' WHERE connection_type IS NULL;
ALTER TABLE routers DROP COLUMN use_ssl;
