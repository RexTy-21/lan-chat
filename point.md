# LAN Chat: catatan lanjutan (tempel file ini + zip proyek kalau pindah akun)

## Permintaan (13 Des 2026)
- Samakan fitur WhatsApp yang paling berguna, tampilan lebih modern, rapikan dari login sampai logout.
- Selalu pakai skill antislop. Semua poin obrolan ditulis di point.md.

## Stack
PHP 8.1+ dan MySQL/MariaDB, tanpa framework, tanpa internet (jangan pakai CDN). Jalan lewat start-chat.bat.

## Struktur
- public/: index.php (router), app.html, app.js, style.css
- src/: bootstrap.php (koneksi, sesi), migrate.php (tabel otomatis), chat.php (query), api.php (endpoint), qr.php
- reset-pin.php: php reset-pin.php "Nama" 1234

## Sudah selesai dan sudah dites
- Login/daftar pakai nama + PIN, logout, ganti/reset PIN, bisa banyak perangkat, sesi lama tetap masuk
- Grup, ruang umum, chat pribadi; centang 1/2/biru; belum dibaca; mengetik; online/terakhir dilihat
- Kirim foto dan file 20 MB (klip, tempel, seret), balas, edit (15 menit), hapus untuk saya/semua, teruskan, reaksi, bintang
- Pin, bisukan, saring, cari chat, cari isi chat, draf, emoji, profil + foto, mode gelap, suara, QR
- Migrasi database lama tanpa hapus data; 4 bug lama diperbaiki (schema kurang kolom, >100 pesan, bocor lampiran, tidak ada logout)

## Belum / tidak dikerjakan
- Voice note dan video call: butuh HTTPS atau localhost, HP membuka lewat http://IP
- Notifikasi desktop saat tab tidak aktif: hanya muncul di localhost/HTTPS (di HP lewat IP tidak bisa)
- Belum dites: Windows/XAMPP asli, MySQL 8 (dites di MariaDB 10.11), HP fisik, banyak pengguna sekaligus
- php -S melayani satu request per waktu; kalau pengguna banyak dan lambat, pindah ke Apache

## Cara pasang di komputer kantor
1. Backup database lan_chat (phpMyAdmin > Export) dan folder lama.
2. Ganti file dengan versi baru; pertahankan storage/uploads dan config/database.php.
3. Jalankan start-chat.bat. Tabel diperbarui sendiri saat halaman pertama dibuka.
4. Pengguna lama diminta membuat PIN sekali.
