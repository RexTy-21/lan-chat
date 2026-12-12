# Antislop Delivery Gate (mode: during)

Design Read: aplikasi pesan kantor untuk karyawan satu gedung, tenang dan fungsional, dial ENERGY 2 / RHYTHM 1 / MOTION 1.

## Alasan keputusan desain
- Warna: hijau lama dipertahankan (identitas aplikasi), kuning hanya untuk hal yang butuh perhatian, biru hanya untuk "sudah dibaca" dan tautan.
- Font sistem: aplikasi jalan tanpa internet.
- Motif: gelembung, tombol kirim, badge, dan avatar grup punya satu sudut tegas.
- Dua kolom di komputer, satu layar di HP: pola yang langsung dipahami pengguna pesan.
- Bayangan hanya di tombol "Ke pesan terbaru" karena melayang di atas pesan.
- Ikon digambar sendiri (SVG inline), satu ikon per aksi.

## Hard Gate
- R-02 PASS: teks antarmuka ditulis tanpa em dash.
- R-03 PASS: lebar 360 dan 390 tanpa scroll horizontal.
- R-17, R-18, R-36, R-38 PASS: tidak ada statistik, testimoni, atau klaim; semua data dari database.
- R-23 PASS: logo memakai ikon yang sudah ada; avatar berupa inisial.
- R-24, R-26 PASS: tidak ada tautan atau tombol kosong.
- R-25 PASS: pasangan warna teks yang dihitung, terendah 5.05 (terang) dan 4.97 (gelap).
- R-27 PASS: ada keadaan kosong, memuat, gagal, dan putus sambungan (banner dites).
- R-28 PASS: tidak ada FAQ.
- R-32 PASS: Tab berurutan dengan fokus terlihat; Enter membuka menu pesan; Escape menutup dialog.
- R-33 PASS: kode ditulis langsung di file sumber aplikasi.
- R-34 PASS: mode terang dan gelap dilihat lewat tangkapan layar.
- R-35 PASS dengan catatan: dites di Chrome (e2e 46 langkah + 16 langkah tambahan, tanpa error halaman; satu 409 di console berasal dari tes nama ganda). BELUM diklik: "Nyalakan notifikasi desktop", "Coba lagi" saat gagal memuat, "Unduh" di penampil foto.
- R-37 PASS: arahan dari pemilik (fitur ala WhatsApp, lebih modern).
- R-39 PASS dari pemeriksaan kode: elemen asli, label, nama aksesibel, lang, title, landmark, reduced motion. Tidak diuji dengan pembaca layar.
- R-40 PASS: gambar punya ukuran, skrip defer, tidak ada skrip pihak ketiga. Performa tidak diukur.

## Purpose-Gate
PASS: tanpa gradien, glow, blur, pola latar, badge hiasan, ilustrasi, atau animasi.

## Liveliness
PASS: dial ditetapkan; fokus utama adalah percakapan; jarak memisahkan bagian; satu aksen; motif sudut tegas konsisten.

## Craftsmanship
PASS: tiap elemen punya fungsi; palet hijau + kuning + biru status; tidak meniru tampilan produk lain.
