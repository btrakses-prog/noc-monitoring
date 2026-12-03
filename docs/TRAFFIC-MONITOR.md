# NOC Traffic Overview

## Cara kerja
- Setiap router ditampilkan sebagai kartu. Tidak ada sesi API dibuka sampai router dicentang.
- Setelah dicentang, halaman menghubungkan diri melalui RouterOS API TCP 8728 dan membaca daftar interface aktual dengan `/interface/print`.
- Pengguna memilih interface dari dropdown. Input pencarian menyaring daftar interface.
- Tombol muat ulang pada kartu atau tombol global mengambil ulang daftar interface dari router.
- Hanya router yang dicentang dan memiliki interface terpilih yang dipoll setiap 5 detik.
- Polling tiap router berjalan paralel di browser; kegagalan satu router tidak menghentikan router lain.
- RX/TX tiap interface dijumlahkan menjadi total agregat. Grafik menyimpan maksimal 60 sampel terakhir.
- Sampel individual tetap disimpan ke tabel `traffic_samples`.

## Migrasi
Instalasi yang sudah memiliki tabel `traffic_samples` dari v0.2.2 tidak perlu migrasi tambahan. Instalasi lebih lama jalankan `database/migration-0.2.2-traffic-monitor.sql`.

## Persyaratan
- Container PHP/Apache harus memiliki route ke IP router yang dipilih.
- RouterOS API TCP 8728 aktif dan dibatasi ke alamat IP server NOC/subnet VPN.
- User API MikroTik memiliki policy read dan api.
- Jangan expose API biasa ke internet terbuka; protokol ini tidak mengenkripsi lalu lintas.

## Batasan
- Monitoring berjalan selama halaman dibuka. Belum ada worker background.
- Grafik agregat menambahkan RX/TX dari interface yang dipilih. Jangan memilih dua interface yang membawa traffic yang sama (misalnya parent dan VLAN/bridge) jika tidak ingin terjadi double counting.
- Grafik browser menyimpan 60 sampel; histori database tersedia untuk pengembangan laporan.
