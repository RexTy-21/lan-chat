# LAN Chat Kantor

Aplikasi chat lokal berbasis web untuk jaringan Wi-Fi/LAN kantor yang tetap berjalan tanpa koneksi internet. Dibangun dengan PHP Native (PDO), MySQL (`utf8mb4`), serta HTML, CSS, dan JavaScript murni tanpa dependensi CDN eksternal.

## Fitur Utama

- **Ruang Umum & Chat Pribadi (DM 1-on-1):** Komunikasi seluruh perangkat di ruang umum kantor atau obrolan langsung antar pengguna beserta indikator status online.
- **Autentikasi Tanpa Email/Password:** Menggunakan cookie `device_token` (SHA-256) agar identitas pengguna tetap tersimpan meskipun IP DHCP lokal berubah.
- **Kirim Foto Terkompresi:** Gambar diperkecil di sisi browser lewat `<canvas>` (maksimal `1280px`, JPEG kualitas `0.75`) dan dibatasi `5 MB` di server.
- **Balas (Reply) & Hapus Pesan Sendiri:** Mendukung kutipan balasan yang bisa diklik untuk melompat ke pesan asal, serta penghapusan pesan milik sendiri yang otomatis membersihkan file fisik foto di server.
- **QR Code Join Lokal:** Generator QR code SVG lokal untuk mempermudah rekan kerja membuka alamat server dari HP tanpa mengetik IP.
- **Pembaruan Ringan:** Polling `fetch()` berkala setiap 1,8 detik.

## Struktur Folder

```text
lan-chat/
├── config/
│   └── database.php       # Konfigurasi koneksi MySQL
├── database/
│   └── schema.sql         # Skema tabel users, messages, dan attachments
├── public/                # Document root web server
│   ├── index.php          # Router API & penyaji halaman utama
│   ├── app.html           # Antarmuka aplikasi
│   ├── style.css          # Gaya tampilan responsif (desktop & mobile)
│   └── app.js             # Logika klien, kompresi foto, polling, reply/hapus
├── src/
│   ├── bootstrap.php      # Helper database, JSON response, dan device_token
│   └── qr.php             # Generator QR code SVG lokal
├── storage/
│   └── uploads/           # Lokasi penyimpanan file foto yang diunggah
├── reset-pin.php          # Utilitas reset PIN
└── start-chat.bat         # Shortcut menjalankan server di Windows
```

## Persiapan & Instalasi

1. **Siapkan lingkungan server**
   Pastikan PHP (dengan ekstensi `pdo_mysql` dan `fileinfo`) serta MySQL sudah terpasang dan aktif (misalnya melalui Laragon).

2. **Buat dan impor database**
   Buat database `lan_chat` dengan charset `utf8mb4`, lalu impor `database/schema.sql`. Jika memakai skema lama yang belum memiliki fitur balas dan hapus pesan, jalankan migrasi berikut:

   ```sql
   USE lan_chat;

   ALTER TABLE messages
     ADD COLUMN reply_to_id BIGINT NULL AFTER receiver_id,
     ADD COLUMN deleted_at DATETIME NULL AFTER created_at,
     ADD INDEX idx_messages_deleted (deleted_at),
     ADD CONSTRAINT fk_messages_reply
       FOREIGN KEY (reply_to_id) REFERENCES messages (id)
       ON DELETE SET NULL;
   ```

3. **Sesuaikan koneksi database**
   Atur host, nama database, username, dan password MySQL di `config/database.php`.

4. **Pastikan folder upload siap tulis**
   Pastikan direktori `storage/uploads/` tersedia dan dapat ditulisi oleh proses PHP.

## Menjalankan Aplikasi

- **Windows (shortcut):** Klik dua kali `start-chat.bat` untuk langsung menjalankan server pada port `8080` dan membuka browser ke `http://127.0.0.1:8080`.
- **Manual via terminal:**

  ```bash
  php -S 0.0.0.0:8080 -t public
  ```

- **Cek kesehatan server:** Buka `http://127.0.0.1:8080/?check=health` dan pastikan respons menampilkan `"ok":true` serta `"upload_dir_ready":true`.

## Akses dari Perangkat Lain di Jaringan Kantor

1. Pastikan PC server dan HP/laptop rekan kerja terhubung ke jaringan Wi-Fi/LAN yang sama.
2. Di PC server, buka `http://127.0.0.1:8080` lalu klik tombol **QR** di pojok kiri atas.
3. Pindai kode QR dari HP rekan kerja, atau buka `http://<IPv4-server>:8080/`.
4. Jika koneksi dari perangkat lain tertahan, izinkan trafik masuk TCP port `8080` pada firewall PC server.
