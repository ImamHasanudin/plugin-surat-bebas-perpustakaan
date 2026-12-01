# Plugin Bebas Perpustakaan – SLiMS 9.8.0

Mencetak **Surat Keterangan Bebas Pustaka** untuk anggota yang tidak memiliki pinjaman aktif maupun tunggakan denda.

## Instalasi
1. Ekstrak folder `bebas_pustaka` ke dalam folder `plugins/` SLiMS
   (hasilnya: `slims/plugins/bebas_pustaka/bebas_pustaka.plugin.php`).
2. Login sebagai admin → **Sistem → Plugin** → aktifkan **Bebas Pustaka**.
3. Buka **Sirkulasi → Bebas Pustaka** (grup *PLUGINS* di sidebar).
4. Pastikan folder `files/` dapat ditulis web server (untuk logo & hasil cetak).

## Cara pakai
1. Klik **Ubah Pengaturan Bebas Pustaka** → unggah **gambar header/kop surat** (atau isi kop teks + logo),
   format nomor, data penandatangan, dan **gambar tanda tangan** → Simpan.
   Semua gambar maks. 500 KB (PNG/JPG/GIF/WEBP). Tanda tangan sebaiknya PNG transparan.
2. Cari anggota, centang (atau *Tandai Semua*), klik **Tambahkan Dalam Antrian**.
   Anggota yang masih meminjam / punya denda otomatis ditolak (bisa dimatikan di pengaturan).
3. Klik **Cetak Surat Bebas Pustaka** → surat tampil, klik tombol *Cetak* (bisa juga Simpan sebagai PDF).
4. Nomor surat bertambah otomatis dan tercatat di menu **Riwayat Surat**.

## Kode pada format nomor
`{nomor}` (wajib, 3 digit), `{bulan}`, `{bulan_romawi}`, `{tahun}`
Contoh: `{nomor}/BP/PERPUS/{bulan_romawi}/{tahun}` → `001/BP/PERPUS/XI/2026`

## Kode pada kalimat pembuka/penutup
`{nama}` `{id}` `{tipe}` `{institusi}` `{perpustakaan}` `{instansi}`

## Data yang disimpan
- Pengaturan: tabel `setting` (nama `bebas_pustaka_config`)
- Riwayat surat: tabel `bebas_pustaka_log` (dibuat otomatis)
- Logo, kop, tanda tangan & file cetak: `files/bebas_pustaka/`
