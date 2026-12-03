-- Jalankan satu kali pada database MikroTik NOC yang sudah terpasang.
ALTER TABLE shortcuts ADD COLUMN logo_path VARCHAR(255) NULL AFTER icon;
