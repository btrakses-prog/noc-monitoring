# Arsitektur koneksi MikroTik NOC 0.2.0

## Keputusan
- Koneksi campuran: setiap router dikonfigurasi sebagai `public` atau `vpn`.
- Protokol: RouterOS API biasa, TCP 8728. API-SSL tidak digunakan.
- Batas inventaris: 20 router.
- Polling dashboard target: 5 detik; polling perangkat dilakukan worker terpisah agar request web tidak menunggu semua router.

## Alur
1. NOC membaca konfigurasi host, jalur koneksi, timeout, username dan password terenkripsi dari database.
2. Router `public` dihubungi ke alamat IP/hostname publik yang dimasukkan.
3. Router `vpn` dihubungi ke alamat privat yang dapat dijangkau dari interface/rute VPN server.
4. Worker membuka sesi API per router, mengambil identity/resource/health/interface/PPP active/PPP secret/Hotspot active, lalu menyimpan snapshot ke tabel metrik dan sesi.
5. Dashboard membaca snapshot database, bukan membuka 20 sesi API pada setiap page refresh.
6. Timeout atau kegagalan satu router hanya memperbarui status router tersebut menjadi offline/unknown; worker melanjutkan router lainnya.

## Firewall MikroTik
- Aktifkan `/ip service set api disabled=no port=8728`.
- Batasi `/ip service set api address=<IP_SERVER_NOC>/32,<SUBNET_VPN_YANG_DIPERLUKAN>`.
- Tambahkan rule input firewall yang mengizinkan TCP 8728 hanya dari IP server NOC/subnet VPN dan drop sumber lain.
- Jangan membuka TCP 8728 ke `0.0.0.0/0`. API biasa tidak mengenkripsi kredensial atau payload di jaringan; untuk jalur IP Public gunakan VPN/enkripsi jaringan (misalnya tunnel) atau allowlist ketat. Jalur Public di aplikasi berarti endpoint dapat berupa IP Public, bukan izin membuka API ke seluruh internet.
- Buat user MikroTik khusus monitoring dengan policy minimum yang dibutuhkan (`read,api`); jangan gunakan akun full-admin harian.

## Catatan implementasi
Form Router mendukung pemilihan jalur per perangkat dan menetapkan port 8728. File migrasi disediakan untuk instalasi v0.1.0. Live polling API, worker terjadwal, pengumpulan traffic counter dan sinkronisasi PPPoE/Hotspot tetap merupakan tahap implementasi berikutnya; jangan menganggap indikator online sudah berasal dari polling API sampai worker tersebut dipasang.
