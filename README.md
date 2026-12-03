# MikroTik NOC — Version 1.0.0 (Baseline Uji Coba)

Standalone PHP 8.1+ / MySQL multi-router NOC dashboard.

## Keputusan arsitektur koneksi
- **Campuran IP Public + VPN**: setiap router memilih jalur `IP Public` atau `VPN / IP Privat`.
- **RouterOS API biasa TCP 8728**: port dikunci ke 8728; API-SSL tidak dipakai.
- Maksimal 20 router, timeout koneksi dapat diatur 2–30 detik.
- Dashboard direncanakan membaca snapshot dari database setiap 5 detik; polling API akan dijalankan worker terpisah agar router lambat tidak menghambat dashboard.

## Fitur fondasi
- Installer, Super Administrator, login, session regeneration dan CSRF
- Dashboard Bootstrap responsif, light/dark
- Inventaris router dengan jalur koneksi per router
- Penyimpanan password router terenkripsi (AES-256-GCM)
- Konfigurasi GenieACS, teknisi, shortcut dan tabel tiket/notifikasi
- Skema database metrik router, PPPoE, Hotspot dan ONT

## Upgrade database dari v0.1.0
Jalankan sekali `database/migration-0.2.0-mixed-api.sql` pada database aplikasi yang sudah terpasang. Untuk instalasi baru, gunakan `database/schema.sql`.

## Keamanan wajib
RouterOS API biasa tidak mengenkripsi username/password maupun payload. Batasi service API dan firewall MikroTik ke IP server NOC atau subnet VPN. Jangan membuka TCP 8728 untuk seluruh internet. Jika memakai endpoint IP Public, amankan jalurnya dengan VPN/tunnel atau kebijakan allowlist yang ketat. Buat user monitoring khusus dengan hak minimum `read,api`. Gunakan HTTPS untuk akses web NOC.

## Instalasi
1. Buat database MySQL/MariaDB dan user database.
2. Upload dan ekstrak paket.
3. Arahkan document root web server ke folder `public/`.
4. Buka `/install/` dan selesaikan wizard.
5. Login menggunakan akun Super Administrator.

## Traffic Monitor v0.2.3 — NOC Traffic Overview
- Koneksi langsung RouterOS API TCP 8728 (API biasa) per router.
- Kartu multi-router; centang router untuk menghubungkan dan mengambil interface dari `/interface/print`.
- Pencarian interface, status running/down, tombol muat ulang per router dan global.
- Pantau beberapa router sekaligus; total RX/TX dihitung dari seluruh interface terpilih.
- Throughput RX/TX dibaca dari `/interface/monitor-traffic once` setiap 5 detik.
- Grafik realtime menampilkan hingga 60 sampel terakhir.
- Sampel disimpan ke tabel `traffic_samples`.
- Untuk database yang sudah terpasang, jalankan sekali `database/migration-0.2.2-traffic-monitor.sql`.

## Status implementasi
Paket ini memperbarui model konfigurasi koneksi dan form router untuk pilihan IP Public/VPN serta API TCP 8728. Ini **belum** merupakan rilis live-monitoring produksi: sinkronisasi PPPoE/Hotspot, mapping GenieACS RX power, WhatsApp, Telegram, manajemen role dan dispatch tiket masih perlu diimplementasikan dan diuji pada jaringan nyata. Traffic Monitor saat ini melakukan polling langsung saat halaman monitor dibuka; bukan worker background.


## UI Consistency v0.2.4
- Halaman Router MikroTik, GenieACS, Teknisi, dan Pengaturan memakai sidebar, topbar, content width, Bootstrap Icons, serta theme switch yang sama dengan Dashboard.
- Form input, select, tabel, alert, tombol, dan tampilan mobile menggunakan token warna dan spacing bersama.
- Preferensi tema Light/Dark mengikuti penyimpanan tema aplikasi yang sama.


## Shortcut Manager v0.2.5
- Kelola Shortcut menggunakan sidebar, topbar, warna, form, tabel, dan theme switch yang sama dengan Dashboard.
- Shortcut mendukung upload logo PNG/JPG/WebP maksimal 2 MB; logo tampil di sidebar Dashboard dan Traffic Monitor.
- Shortcut dapat ditambah, diedit, diganti logo, dan dihapus.
- Instalasi baru memakai kolom `logo_path` di schema. Instalasi existing jalankan `database/migration-0.2.5-shortcut-logo.sql` satu kali.
- File logo disimpan pada `public/uploads/shortcuts/`; pastikan folder dapat ditulis oleh user web server.


## Hotspot Active Monitor v0.2.6
- Halaman Hotspot Aktif terintegrasi dengan layout/sidebar/theme Dashboard.
- Membaca sesi aktif langsung dari `/ip/hotspot/active/print` melalui RouterOS API TCP 8728.
- Menampilkan router, username, IP, MAC, server Hotspot, uptime, bytes download/upload (RouterOS bytes-out=download ke client, bytes-in=upload dari client).
- Multi-router polling paralel setiap 5 detik; kegagalan satu router tidak menghentikan router lain.
- Filter router dan pencarian username/IP/MAC/server.
- Snapshot sesi terakhir per router disimpan pada tabel `hotspot_sessions` yang sudah tersedia di schema sebelumnya.
- Tidak memerlukan migrasi database tambahan.


## PPPoE Online & Offline v0.2.7
- PPPoE Online membaca `/ppp/active/print` dari setiap MikroTik melalui RouterOS API TCP 8728.
- Menampilkan username, IP Address dengan link remote HTTP, Caller ID/MAC, uptime, SN ONT dan RX Power.
- PPPoE Offline membaca `/ppp/secret/print` lalu mengurangi username yang sedang aktif; menampilkan profile, service, last-logged-out, last-caller-id, dan status disabled.
- Router dapat dipasangkan ke satu server GenieACS melalui kolom GenieACS di halaman Router MikroTik.
- GenieACS NBI dibaca melalui configured base URL + API path (default `/devices/`), pencocokan berdasarkan nilai parameter Username/PPP Username pada perangkat.
- SN dibaca dari parameter SerialNumber atau fallback device ID; RX Power dideteksi otomatis dari nama parameter yang mengandung RX Power/Receive Power/Optical Power.
- Cache perangkat GenieACS 30 detik per server agar NBI tidak dipanggil setiap polling 5 detik.
- Jika GenieACS tidak tersedia, data PPPoE tetap tampil; status ACS memberi informasi kegagalan. Status router tetap berdasarkan koneksi RouterOS.
- Tidak ada perubahan skema database. Pastikan setiap router dipasangkan ke server GenieACS untuk mengisi SN/RX Power.
- Link remote IP membuka `http://IP-pelanggan`; perangkat browser admin harus memiliki routing/VPN menuju subnet pelanggan.


## Ticketing & Technician Completion Workflow v0.3.0
- Admin can create tickets: Personal, Massal, Infrastruktur, and Instalasi/Aktivasi.
- Admin manages service-area names and assigns each ticket to one active technician.
- Assignment generates a cryptographically random 64-character token link, stored as SHA-256 hash with 14-day expiry.
- Optional WhatsApp notification to assigned technician using Fonnte-compatible endpoint (`target`, `message`, Authorization header).
- Technician opens the private link, reads ticket details, submits completion report and 1-6 proof photos (JPG/PNG/WEBP, max 5 MB each).
- Successful submission changes ticket status to `resolved`, timestamps completion, and invalidates the token.
- Admin ticket list and detail page display status, completion report and proof photos.
- Ticket tables/columns are created/migrated lazily and idempotently by `app/TicketService.php`; no need to reinstall existing database.
- Configure WhatsApp endpoint/token in Integrasi & Pengaturan. Default endpoint is `https://api.fonnte.com/send`.
- Uploaded photos are stored in `public/uploads/tickets`; `.htaccess` denies PHP execution in that directory. Ensure PHP upload_max_filesize >= 5M and post_max_size >= 32M.
- Technician link is a bearer link: treat it as private. It expires after 14 days and is invalidated once the report is submitted.


## WhatsApp Gateway compatibility update
- Ticket notification no longer uses a Fonnte endpoint/token.
- Uses the same PHPNuxBill WhatsApp Gateway authentication flow: Server URL (base URL, e.g. `https://gateway.example/api/v1/whatsapp`), Sender, Auth Basic Password, and country code.
- Gets JWT from `GET {Server URL}/auth` using HTTP Basic credentials `sender:AUTH_BASIC_PASSWORD`, then sends via `POST {Server URL}/send/text` with `Authorization: Bearer <JWT>`.
- Configure credentials in Settings > WhatsApp Gateway. Device QR/pairing remains managed by the gateway.
- For parity with PHPNuxBill projects, keep the gateway's existing secret/password and sender configuration; do not configure a separate third-party Fonnte token.


## v0.3.2 — Administrator & sidebar cleanup
- Menghapus duplikasi menu Router MikroTik dan GenieACS / ONT pada kelompok Monitoring; menu pengelolaannya tetap tersedia di Pengaturan.
- Menambahkan menu Administrator khusus Super Admin untuk membuat akun Admin/Super Admin, mengaktifkan/menonaktifkan akun, dan reset password.
- Perlindungan agar akun sendiri tidak dinonaktifkan dan selalu tersisa minimal satu Super Admin aktif.


## v0.3.3 — Sidebar konsisten
- Sidebar dipusatkan pada `public/includes/sidebar.php` dan digunakan bersama oleh semua halaman.
- Administrator dipindahkan ke kelompok Pengaturan dan hanya terlihat oleh Super Admin.
- Menu aktif otomatis mengikuti halaman yang sedang dibuka; daftar menu dan urutannya tetap sama.


## v0.3.5 — Template WhatsApp & Identitas Aplikasi
- Menambahkan menu Template Pesan WhatsApp untuk template penugasan teknisi, konfirmasi tiket pelanggan, dan pemberitahuan pekerjaan selesai.
- Template mendukung placeholder seperti {teknisi}, {nomor_tiket}, {area}, {pelanggan}, {deskripsi}, dan {link_laporan}; notifikasi penugasan teknisi kini memakai template yang dapat diedit.
- Menambahkan Identitas Aplikasi di bagian atas menu Pengaturan untuk mengganti nama aplikasi dan logo (PNG/JPG/WEBP maks. 2 MB), khusus Super Admin.
- Nama dan logo kustom ditampilkan pada sidebar bersama.


## Rilis 1.0.0 — Baseline Uji Coba

Rilis ini membekukan paket fitur awal MikroTik NOC sebagai **Versi 1.0.0** untuk uji coba pengguna. Paket mencakup monitoring router MikroTik, Hotspot aktif, PPPoE online/offline, integrasi GenieACS, tiket dan teknisi, notifikasi Telegram/WhatsApp, template pesan WhatsApp, pengaturan polling, serta identitas aplikasi.

**Catatan:** Versi 1.0.0 adalah baseline uji coba, bukan klaim bahwa seluruh integrasi telah tervalidasi pada jaringan produksi. Uji konektivitas RouterOS, parameter GenieACS tiap model ONT, format payload WhatsApp Gateway, notifikasi Telegram, hak akses, dan alur laporan tiket sebelum dipakai operasional. Catat temuan uji coba untuk perbaikan pada rilis berikutnya.

## Patch 1.0.1 — Router edit & technician work areas
- Router list now provides an Edit action that pre-fills the existing router data; leaving the password blank preserves the current API password.
- Technician work areas are selected from distinct non-empty `routers.location` values. A technician can be assigned to multiple locations.
- Technician-area mappings are stored in `technician_work_areas`; existing legacy `technicians.area` remains for compatibility.
- Run `database/migration-1.0.1-technician-work-areas.sql` when updating an existing installation. The technician page also creates the mapping table if it does not exist.


## v1.0.2 — Preferensi Traffic Monitor
- Tambahkan tombol Simpan pada setiap kartu router untuk menyimpan status monitoring dan interface terpilih per akun.
- Pilihan otomatis dipulihkan setelah halaman dimuat ulang.
- Tabel `traffic_monitor_preferences` dibuat otomatis saat preferensi pertama kali dibaca/disimpan; file migrasi manual tersedia di `database/migration-1.0.2-traffic-monitor-preferences.sql`.


## v1.0.3 — Perbaikan Traffic Monitor
- Preferensi router/interface dipulihkan dari database dan cache browser sebagai fallback.
- API monitoring menggunakan port API yang tersimpan pada konfigurasi router.
- Respons monitor-traffic kosong ditampilkan sebagai error yang jelas, bukan angka 0 bps palsu.
- Tambahkan tabel preferensi pada schema instalasi dan file migrasi untuk instalasi lama.

## v1.0.4 — Traffic Monitor
- Preferensi dipersist ke browser terlebih dahulu sehingga pilihan tidak hilang walau penyimpanan server gagal.
- Kegagalan sinkronisasi server ditampilkan pada kartu router.
- Cache browser untuk traffic.js di-bust ke v1.0.4.

## v1.2.2 — Bandwidth Gabungan
- Meminta properti RX/TX secara eksplisit dari RouterOS `monitor-traffic`.
- Mendukung parsing nilai bps/kbps/Mbps/Gbps jika RouterOS mengembalikan format bersatuan.
- Grafik agregat menampilkan titik sampel dan skala Y yang lebih mudah dibaca; jika sampling gagal, total ditampilkan `—` dan bukan angka nol palsu.
- Status grafik membedakan sampel nol dari kegagalan polling.

## v1.2.2 — Server-side Bandwidth Aggregation
- Polling router terpilih dikumpulkan dalam satu request ke endpoint `mode=aggregate`.
- PHP memproses tiap router secara berurutan, menyimpan sampel, dan menjumlahkan RX/TX yang berhasil dibaca.
- Kegagalan satu router tidak membatalkan hasil router lain; kartu menampilkan pesan kesalahan per-router.
- Kartu router menampilkan nilai mentah RX/TX dari respons RouterOS untuk memudahkan diagnosis.

## v1.2.2 — RouterOS monitor-traffic compatibility and diagnostics
- Requests only `name`, `rx-bits-per-second`, and `tx-bits-per-second` from `/interface/monitor-traffic` using the documented `.proplist` attribute.
- Aggregate request continues polling all checked router/interface selections server-side.
- Added a visible diagnostic banner showing the exact router-specific polling errors or success state.
- Per-router card shows raw RouterOS RX/TX values or the API error returned by that router.

- RouterOS API parser now preserves a single-record response returned with `!done` and safely handles `!empty`.
- Traffic polling retries without `.proplist` when a RouterOS build does not return the requested RX/TX fields.

## v1.2.2 — Traffic Monitor UI null safety
- Menghilangkan error JavaScript karena selector elemen kartu/overview tidak ditemukan.
- Semua penulisan text/status dilakukan dengan pemeriksaan elemen DOM.
- Validasi struktur kartu router dan pesan diagnosis lebih spesifik.
- Cache asset `traffic.js` dinaikkan ke `v=1.0.8`.

## v1.2.2 — Per-router live polling
- Kartu router kini meminta `/api/traffic.php?mode=sample` secara independen.
- Setiap kartu menampilkan RX/TX miliknya sendiri dan status Live/Gangguan.
- Bandwidth gabungan merupakan penjumlahan hanya dari router yang berhasil dibaca.
- Error per-router ditampilkan langsung pada kartu; satu router gagal tidak menghentikan router lain.

## v1.2.2 — Router traffic card sampling
- Per-router RX/TX diambil secara langsung melalui mode `sample`.
- Sampel API dijalankan tanpa `.proplist` agar kompatibel dengan monitor-traffic.
- Respons menyertakan raw RX/TX values untuk diagnosis.
- Setiap router memiliki tombol `Uji Traffic` untuk sampling manual tanpa menunggu interval polling.
- Kartu menampilkan status `Mengambil traffic`, `Live`, atau `Gangguan`.

## v1.2.2 — Dashboard aggregate overview
- Dashboard uses a new authenticated summary endpoint to aggregate all MikroTik routers.
- Traffic RX/TX is summed from each router's saved enabled interface preference for the logged-in user.
- PPPoE online/offline is summed per router (offline = PPP secrets minus active sessions).
- Hotspot active is summed from every reachable MikroTik.
- ONU total is counted from each distinct active GenieACS server associated with at least one router; ACS devices are cached for 30 seconds.
- Partial connectivity is reported as coverage and warnings rather than stopping the whole summary.

## v1.2.2 — Dashboard aggregate usability
- Dashboard uses the last successful `traffic_samples` interface per router when the logged-in user has no enabled saved interface preference. It does not guess a WAN port.
- Dashboard shows the number of configured interfaces and fallback interfaces.
- PPPoE Online, PPPoE Offline, Hotspot Active, and ONU rows are full-row links.
- Customer summary values use a fixed numeric column with tabular digits and additional padding.

## v1.2.2 — Dashboard customer summary layout
- Restored the original compact vertical customer-summary layout.
- Each customer-summary row remains a full-width link to its relevant page.
- Numeric values align in a fixed right-hand column with adequate right padding and tabular digits.
- Dashboard cache-busts `app.css` and `dashboard.js` to v1.2.2 so the updated layout is loaded by browsers.

## v1.2.2 — GenieACS management and ONT inventory
- GenieACS server configuration now supports create, edit, enable/disable, and an NBI connection test.
- Added a device inventory page per ACS server with serial number, manufacturer, model/product class, PPP usernames, RX optical power, last Inform, device ID, and a 15-minute recent-Inform status.
- Added an authenticated API endpoint for server test and device inventory; device list cache is shared with PPPoE matching for 30 seconds.
- PPPoE Online now also shows ONT manufacturer/model; RouterOS API uses each router's configured `api_port` instead of a hardcoded 8728.
- The ONU summary dashboard row opens GenieACS management.
- No database migration is required; existing `genieacs_servers`, `routers.acs_server_id`, and `ont_devices` tables/relations are reused.

## GenieACS v1.2.2 — Device inventory and server testing
- NBI server entries can be edited and enabled/disabled without recreating the database.
- Uji Koneksi calls the NBI devices collection and reports the API result and device count.
- Per-server ONT inventory shows serial, manufacturer, model/product class, PPP username candidates, RX optical power/path, last Inform, and recency status.
- Device inventory and PPPoE-to-ONT matching use the same per-server 30-second device cache.
- NBI request supports the documented `query` and `projection` parameters through `GenieAcsClient`.


## v1.2.2 — Shortcut sidebar placement and icons
- Menu `Kelola Shortcut` is now shown immediately under the `SHORTCUT` caption.
- All saved shortcut links are rendered below `Kelola Shortcut` in their configured sort order.
- Shortcut Bootstrap Icons use the saved `shortcuts.icon` value when no uploaded logo is present.
- Icon values accept `house`, `bi-house`, or `bi bi-house` formats; invalid or empty values safely fall back to `link-45deg`.
- An uploaded shortcut logo continues to take precedence over the Bootstrap Icon.
- No database migration is required; existing `shortcuts.icon` and `shortcuts.logo_path` columns are reused.


## v1.2.2 — WhatsApp Gateway pairing and message compatibility
- Added gateway pairing controls to Integrasi & Pengaturan: QR Code (`POST /login`), Pair Code (`POST /login/pair`), and manual connection status check.
- Added an authenticated AJAX endpoint with session/CSRF validation; it obtains a JWT using `GET /auth` with Basic authentication and never returns the JWT to the browser.
- Pair Code reads the PHPNuxBill-compatible `data.paircode` and `data.timeout` response fields. QR rendering supports gateway QR payload, base64 image, or HTTPS image fields returned by the gateway.
- Fixed outgoing text messages to POST form-urlencoded fields `msisdn` and `message` to `/send/text`, as required by the PHPNuxBill Gateway plugin.
- Newly saved Auth Basic Password values are encrypted at rest; legacy plaintext settings remain readable until replaced.
- No database migration is required.


## v1.2.5 — WhatsApp pairing authentication and QR handling
- Fixed the gateway authentication success check for the documented JSON shape `status: true`, `code: 200`, and `data.token`.
- Prevents a successful "Successfully Authenticated" response from being incorrectly reported as an authentication failure.
- Pairing requests send the expected empty URL-encoded form body (`=`), matching the PHPNuxBill gateway client.
- QR login HTML is parsed for the embedded Base64 image data URI and timeout text so the QR can be rendered in the settings page.
- Pair-code response continues to read `data.paircode` and `data.timeout`.
- `/send/text` now uses multipart form data with `msisdn` and `message`, matching the gateway endpoint documentation.
- No database migration is required.


## v1.2.5 — WhatsApp pairing panel placement
- Moved the WhatsApp device pairing panel inside the WhatsApp Gateway settings card, directly below the base URL, sender, password, country code, and notification toggle.
- QR Code, Pair Code, status check, and pairing DOM IDs remain unchanged, preserving the existing v1.2.3 pairing behaviour.
- Updated the pairing JavaScript cache key to `v=1.2.4`.
- No database migration or backend API change is required.


## v1.2.5 — Minimum administrator password length
- Initial Super Admin creation in the installer now requires at least 4 characters.
- Creating an Admin or Super Admin from the Administrator page now requires at least 4 characters.
- Administrator password reset also uses the same 4-character minimum.
- Both browser `minlength` validation and server-side validation are updated.
- Password hashing remains `password_hash(..., PASSWORD_DEFAULT)`.
- No database migration is required.


## v1.2.7 — Ticket areas from MikroTik locations
- Removed the manual `Area Operasional` management panel from the ticket page.
- Ticket location choices are automatically synchronized from distinct non-empty `routers.location` values.
- The ticket form labels the field `Lokasi MikroTik` and explains that its options follow router settings.
- New ticket creation only accepts active locations that still exist on a configured router.
- Old service-area rows are retained but marked inactive when no router uses the location, preserving existing ticket history and area references.
- Technician work areas continue to use multiple distinct router locations through `technician_work_areas`.
- The legacy service_areas.area_name column is widened to 190 characters once if needed to match routers.location.
- No manual SQL import is required; synchronization and safe schema adjustment run automatically from the ticket page.


## v1.2.7 — Ticket duplicate submission protection
- Ticket creation now uses a one-time session submission key; duplicate POSTs and browser resubmission with the same key are rejected.
- Ticket creation uses POST/Redirect/GET with HTTP 303 after success or validation/database error, so browser refresh reloads the list instead of reposting the form.
- Submit button is disabled while the ticket form is being sent to reduce accidental double-clicks.
- Ticket listing joins only the newest report row per ticket, preventing a ticket from appearing multiple times when it has multiple report records.
- No database migration is required.


## v1.2.8 — NOC Monitor Android APK download
- Added a `Download APK` action in the Dashboard topbar next to the refresh indicator.
- Added authenticated download handler `public/download-apk.php`.
- The release APK is expected at `public/downloads/NOC-Monitor.apk`.
- Added `public/downloads/README.txt`, `.gitkeep`, and `.htaccess` to reserve the APK folder and disable directory listing/script execution there.
- The Dashboard download button remains visible before the APK is uploaded; the download page explains the required path.
- Copy Android Studio build output (`app-debug.apk` or `app-release.apk`) to `public/downloads/NOC-Monitor.apk`.
- No database migration is required.
