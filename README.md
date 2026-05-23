# Aplikasi Pengumuman Kelulusan SMP Negeri 90 Jakarta

Aplikasi web sederhana berbasis PHP (tanpa framework) untuk pengumuman kelulusan siswa:

- Login siswa menggunakan **NISN (User ID)** dan **NIS (Password)**
- Menampilkan animasi + hitung mundur sebelum hasil ditampilkan
- Hasil kelulusan: **LULUS / TIDAK**
- Jika **LULUS**, tersedia halaman **cetak bukti kelulusan**
- Tersedia halaman admin berbasis **token** untuk:
  - Import data siswa (CSV)
  - Setting identitas sekolah/kop surat/judul dokumen, tanggal pengumuman, tanda tangan, stempel, logo

## Teknologi

- PHP 8+ (disarankan)
- SQLite (database file)
- HTML/CSS/JavaScript (tanpa framework)

## Struktur Data

Database menggunakan SQLite dan tersimpan di:

- `storage/app.sqlite`

File upload (logo/stempel/ttd) tersimpan di:

- `storage/uploads/`

## Instalasi (XAMPP)

1. Pastikan Apache + PHP aktif (XAMPP).
2. Letakkan folder proyek ini di:
   - `C:\xampp\htdocs\lulus`
3. Buka di browser:
   - `http://localhost/lulus/`

Saat pertama dijalankan, tabel SQLite akan dibuat otomatis.

## Konfigurasi

Konfigurasi ada di file:

- `index.php` bagian `$config`

Yang penting:

- `setup_token` : token admin untuk membuka halaman setup
- `setup_allowed_ips` : IP yang diizinkan untuk halaman setup (default hanya localhost)
- `reveal_delay_seconds` : durasi hitung mundur pengumuman
- `relogin_cooldown_seconds` : durasi cooldown login jika siswa keluar saat menunggu atau salah login 3x

## Akses Siswa

1. Buka: `http://localhost/lulus/`
2. Login:
   - User ID: NISN
   - Password: NIS
3. Jika biodata siswa sudah ada di sistem, siswa akan diarahkan ke halaman pengumuman dan hitung mundur.
4. Setelah selesai, hasil muncul otomatis.
5. Jika hasil **LULUS**, tombol cetak tersedia.

## Halaman Admin (Token)

Halaman admin tidak memakai user/password, melainkan token + pembatasan IP.

### 1) Import Data Siswa

URL:

- `http://localhost/lulus/?p=setup_import&token=TOKEN_ANDA`

Format CSV minimal:

- `nisn,nis,status`

Format CSV lengkap (disarankan):

- `nisn,nis,status,name,birthplace,birthdate,class`

Keterangan:

- `status`: `LULUS` atau `TIDAK`
- `birthdate`: format `YYYY-MM-DD`

### 2) Setting Identitas Sekolah / Kop Surat / Dokumen / Tanda Tangan

URL:

- `http://localhost/lulus/?p=instansi&token=TOKEN_ANDA`

Di sini Anda bisa mengatur:

- Judul dan subjudul website
- Kop surat (baris 1–4)
- Judul dokumen dan subjudul dokumen cetak
- **Tanggal pengumuman** (dipakai pada dokumen cetak, bukan tanggal saat print)
- Nama sekolah, kota
- Nama kepala sekolah, NIP
- Upload: logo sekolah, tanda tangan, stempel

## Catatan Keamanan (Sangat Disarankan)

- Jangan biarkan token default. Ganti `setup_token` sebelum dipakai.
- Batasi `setup_allowed_ips` hanya untuk komputer admin/operator.
- Jangan unggah data sensitif ke repo publik.
- Jika akan diunggah ke GitHub:
  - Pertimbangkan untuk tidak memasukkan `storage/app.sqlite` dan folder `storage/uploads/` ke repository.

