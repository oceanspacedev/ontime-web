# OnTime

Aplikasi presensi dan pengajuan karyawan untuk banyak badan usaha. Panel admin dibangun dengan Filament, dan aplikasi mobile memakai REST API v1.

## Fitur

- **Struktur organisasi:** badan usaha, divisi bertingkat, lokasi dan cabang dengan geofence, tingkat jabatan, dan posisi.
- **Pekerja:** karyawan, peserta magang, dan freelancer. Akun login bisa dibuat dari data pekerja, dan info akunnya dikirim lewat WhatsApp.
- **Presensi:** delapan mode per badan usaha dari GPS (geofence dan deteksi lokasi palsu) dan verifikasi selfie (tanpa foto, foto, foto + wajah, atau liveness gerak kepala + wajah). Aturannya sama di aplikasi mobile dan panel web. Absen di luar geofence, lokasi palsu, atau wajah tidak cocok bisa dialihkan ke alur persetujuan.
- **Jadwal dan shift:** master shift per badan usaha, shift default per pekerja, dan jadwal massal per tanggal.
- **Pengajuan:** cuti dan izin dengan kuota tahunan, lembur dengan durasi aktual, koreksi absensi, dan pengunduran diri.
- **Persetujuan bertingkat:** tahap diatur per badan usaha dan jenis pengajuan, bisa ditimpa per divisi, dengan notifikasi di panel untuk penyetuju.
- **Akses data ala ERP:** role menentukan apa yang boleh dilakukan, Akses Data menentukan data siapa. Lihat [AKSES.md](AKSES.md).
- **Laporan:** laporan absensi dengan ekspor Excel, kalender cuti tim, dan surat yang bisa dicetak.
- **Import dan ekspor:** CSV atau Excel untuk karyawan, magang, dan freelancer, serta import JSON dari Talenta.

## Tech stack

| Komponen | Teknologi |
|---|---|
| Backend | PHP 8.3+ (`^8.3`), Laravel 13 |
| Admin UI | Filament 5, Livewire 4, Mekaya Theme (`kungfufafa/mekaya-theme`) |
| Plugin panel | Filament Shield, Impersonate |
| Frontend build | Vite 8, Tailwind CSS 4 |
| Database | SQLite (default `.env.example`) atau MySQL; SQLite in-memory untuk test |
| Authorization | Filament Shield 4, Spatie Permission 8 |
| API auth | Laravel Sanctum 4 |
| Import/export | Laravel Excel 4 |
| Aplikasi mobile | Expo 58, React Native 0.88 (folder `mobile/`) |
| Queue | Laravel Horizon 5 (`php artisan horizon`, `QUEUE_CONNECTION=redis`) |
| Observability | Horizon di `/horizon`, [opcodesio/log-viewer](https://github.com/opcodesio/log-viewer) di `/log-viewer` |
| Test | PHPUnit 12 / `php artisan test` |
| Formatter | Laravel Pint |

## Menjalankan di lokal

Butuh PHP 8.3 atau lebih baru (`composer.json` menulis `^8.3`), Composer 2, Node.js 20.19+ atau 22.12+ (Vite 8), dan Redis. Extension PHP: `curl`, `dom`, `fileinfo`, `gd`, `iconv`, `intl`, `mbstring`, `openssl`, `pcntl`, `pdo_sqlite` (atau `pdo_mysql`), `posix`, `simplexml`, `xml`, `xmlreader`, `xmlwriter`, `zip`, dan `zlib`. `pcntl` dan `posix` diminta Laravel Horizon, dan `redis` (phpredis) dibutuhkan untuk koneksi Redis.

1. Pasang dependensi.

   ```bash
   composer install
   ```

   ```bash
   npm install
   ```

2. Siapkan environment, lalu isi koneksi database di `.env`. Antrean memakai Redis, jadi Redis harus berjalan dan ekstensi `phpredis` terpasang.

   ```bash
   cp .env.example .env
   ```

   ```bash
   php artisan key:generate
   ```

3. Jalankan migrasi. Tambahkan `--seed` kalau ingin data demo.

   ```bash
   php artisan migrate
   ```

4. Build aset frontend.

   ```bash
   npm run build
   ```

5. Jalankan server, Horizon, log, dan Vite sekaligus.

   ```bash
   composer run dev
   ```

Panel admin ada di `/admin`. Import dan ekspor CSV atau Excel berjalan di antrean Redis yang diproses Horizon. Perintah `composer run dev` sudah menjalankan Horizon.

Data demo dibuat oleh `database/seeders/DatabaseSeeder.php`. Akun dan password demo bisa dilihat di file itu dan hanya untuk lokal.

## Aplikasi mobile

Aplikasi untuk pekerja ada di folder `mobile/`, dibangun dengan Expo (React Native) dan memakai REST API v1 di atas. Fiturnya mengikuti matriks halaman per role di [API.md](API.md): presensi dengan selfie dan GPS, foto master wajah, riwayat, pengajuan cuti, lembur, koreksi, dan resign, inbox persetujuan untuk Approver, BOD, Admin, Koordinator, dan Superadmin, serta kalender cuti tim.

1. Pasang dependensi.

   ```bash
   cd mobile && npm install
   ```

2. Atur alamat API di `mobile/.env` (salin dari `mobile/.env.example`, kunci `EXPO_PUBLIC_API_URL`). Alamat ini ditanam saat bundle dibuat dan tidak bisa diganti dari dalam aplikasi. Build selain produksi tanpa alamat ini menolak terhubung dan menampilkan pesannya di layar login.

3. Jalankan di simulator atau Expo Go.

   ```bash
   cd mobile && npx expo start
   ```

Perintah `npm run typecheck` dan `npm run lint` di folder `mobile/` memeriksa kode sebelum commit. Kamera tidak tersedia di simulator, jadi alur selfie hanya bisa dicoba di perangkat fisik.

## Integrasi opsional

Semua kunci di bawah ini boleh dikosongkan di lokal.

| Kunci `.env` | Fungsi |
|---|---|
| `WAG_URL`, `WAG_TOKEN` | Login dengan kode OTP WhatsApp dan pengiriman info akun lewat WagHub. Nama variabelnya sama dengan gais-web, dnd-web, dan helpdesk-web. `WAG_URL` berisi URL dasar WagHub dan sudah terisi bawaan, jadi cukup isi `WAG_TOKEN`. Opsional: `WHATSAPP_OTP_TTL_MINUTES` (bawaan 5 menit), `WA_CONNECT_TIMEOUT` (5 detik), `WA_API_TIMEOUT` (15 detik). |
| `MAIL_MAILER` (misalnya `smtp`), `MAIL_FROM_ADDRESS` | Login dengan email: satu email berisi kode OTP dan magic link. Tidak tampil selama `MAIL_MAILER=log`. |
| `CORE_WEBHOOK_SECRET` | Sinkronisasi karyawan dari Core HR. Webhook ditolak selama kosong. |
| `FACE_DRIVER` | Mesin verifikasi wajah presensi. `basic` (bawaan) hanya membandingkan warna piksel foto yang diperkecil, jadi **bukan pengenalan wajah sungguhan**: cahaya dan latar belakang berpengaruh sebesar wajah. `compreface` memakai CompreFace dan wajib untuk mode liveness. |
| `COMPREFACE_URL`, `COMPREFACE_VERIFICATION_KEY`, `COMPREFACE_DETECTION_KEY` | Alamat CompreFace (misalnya `http://compreface:8000`) dan API key layanan "Verification" (cocokkan wajah) serta "Detection" (arah kepala untuk liveness) dari dashboard CompreFace. Opsional: `COMPREFACE_TIMEOUT` (15 detik), `COMPREFACE_DET_PROB_THRESHOLD` (0.8). |
| `LIVENESS_TTL_SECONDS` | Masa berlaku satu tantangan liveness (gerak kepala), bawaan 180 detik. |

[CompreFace](https://github.com/exadel-inc/CompreFace) berjalan sebagai layanan Docker terpisah yang di-host sendiri, tidak lewat paket composer. Pasang dengan `docker compose` dari repositorinya, buat satu layanan Verification dan satu layanan Detection di dashboard-nya, lalu isi kuncinya di `.env`. Selama `FACE_DRIVER=basic`, panel menandai mode "Foto + Wajah" sebagai tidak akurat dan mode liveness tidak bisa dipilih. Bila CompreFace tidak bisa dihubungi, check-in di mode wajah dan liveness ditolak dengan 503 sampai layanannya kembali.

## Login

Halaman login sama dengan aplikasi lain di grup (gais-web, dnd-web, helpdesk-web):

- **Email dan password** selalu tersedia.
- **WhatsApp:** kode OTP dikirim ke nomor valid mana pun yang diketik, tetapi hanya nomor yang tercatat di akun atau data pekerjanya yang bisa masuk. Nomor yang tercatat di lebih dari satu akun hanya bisa login bila tepat satu dari akun itu masih bisa masuk.
- **Email:** satu email berisi kode OTP dan tombol magic link. Keduanya hanya bisa dipakai sekali.

Tombol WhatsApp dan Email hanya muncul bila integrasinya diisi. Akun nonaktif atau tanpa role tidak bisa masuk lewat cara apa pun. Sebelum kode diverifikasi, halaman login tidak memberi tahu apakah sebuah nomor atau email terdaftar.

## Masuk sebagai

Aksi **Masuk sebagai** di tabel Manajemen User dan di halaman Edit user hanya untuk akun yang memegang permission `Impersonate:User`; secara bawaan hanya Superadmin. Akun yang bisa dimasuki harus memenuhi semua syarat berikut: (1) bukan Superadmin; (2) bisa membuka panel: akunnya aktif, Klien-nya aktif, dan punya role; (3) jangkauan datanya berada di dalam jangkauan pelaku: pelaku selain Superadmin hanya bisa memasuki akun dari Klien yang sama, yang Akses Data-nya tidak lebih luas dari miliknya, dan yang data pekerjanya berada dalam Akses Data pelaku (akun tanpa data pekerja hanya untuk pelaku dengan Akses Data Semua); (4) semua permission akun itu, lewat role maupun langsung, juga dimiliki pelaku (Superadmin lolos semua permission, jadi syarat ini tidak diperiksa baginya). Setiap mulai dan akhir sesi dicatat di log aplikasi (`Impersonation started.` / `Impersonation ended.`) beserta ID pelaku, ID akun yang dimasuki, dan alamat IP, termasuk bila sesi berakhir karena logout. Tombol **Kembali ke akun saya** menolak pelaku yang akunnya sudah dihapus, dinonaktifkan, atau kehilangan permission-nya, lalu mengakhiri sesi. Semua tindakan selama sesi itu tercatat atas nama akun yang dimasuki; karena itu check in, check out, selfie, dan pendaftaran Foto Master Wajah di panel ditolak selama sesi tersebut. Rinciannya ada di [AKSES.md](AKSES.md).

## Horizon dan Log Viewer

Pemasangannya sama dengan dnd-web, gais-web, dan helpdesk-web.

| Halaman | Isi |
|---|---|
| `/horizon` | Antrean `notifications`, `default`, dan `exports`: job yang berjalan, gagal, dan metriknya. |
| `/log-viewer` | Isi file log di `storage/logs`. |

- **Akses:** Horizon hanya untuk akun dengan jangkauan data penuh yang memegang permission `View:Horizon`. Jangkauan data penuh hanya dimiliki Superadmin (isinya mencakup semua klien), jadi akun lain ditolak di Horizon maupun Log Viewer walau diberi permission-nya. Log Viewer, termasuk unduh dan hapus log, dijaga gate Laravel yang selalu meloloskan Superadmin lewat `Gate::before`; baginya `View:LogViewer` hanya menentukan tampil tidaknya tautan di sidebar. Role Superadmin memegang `View:Horizon`, `View:LogViewer`, `Download:LogViewer`, dan `Delete:LogViewer` secara bawaan. Akun yang dinonaktifkan ditolak di kedua halaman. Tautannya ada di kaki sidebar panel.
- **Path:** bisa diubah lewat `HORIZON_PATH` dan `LOG_VIEWER_PATH`. Log Viewer bisa dimatikan dengan `LOG_VIEWER_ENABLED=false`.
- **Server:** jalankan `php artisan horizon` lewat Supervisor supaya tetap hidup, dan jalankan `php artisan horizon:terminate` setiap deploy supaya Horizon memuat kode baru. Pasang cron `php artisan schedule:run` tiap menit. Scheduler menyimpan snapshot metrik Horizon dan mengirim pengingat presensi setiap lima menit, lalu menjalankan tugas harian: hapus token API yang menganggur (00:00), tutup tukar shift yang lewat tanggal (00:05), akhiri kontrak freelancer dan magang yang habis (00:15), nonaktifkan karyawan yang resign-nya sudah berlaku (00:20), dan ingatkan penyetuju (08:00).

## Perintah artisan

| Perintah | Fungsi |
|---|---|
| `php artisan employees:import-talenta <file.json> --klien=KODE` | Import atau sinkronkan karyawan dari export Talenta. `--klien=KODE` (kode Klien tujuan) wajib begitu sudah ada Klien. Tambahkan `--dry-run` untuk pratinjau dan `--deactivate-missing` untuk menonaktifkan karyawan aktif yang tidak ada di file (hanya di badan usaha yang ada di file). |
| `php artisan approvals:generate-missing-steps` | Membuat tahap persetujuan untuk pengajuan pending yang tersimpan tanpa tahap. `--dry-run` hanya menampilkan daftarnya. |
| `php artisan approvals:remind-stalled` | Terjadwal 08:00. Mengingatkan penyetuju, atau Admin bila tahapnya tidak punya pemegang, untuk pengajuan yang menunggu terlalu lama (`--days=2` bawaan). |
| `php artisan attendance:send-reminders` | Terjadwal tiap lima menit. Push pengingat shift: shift segera mulai, belum check in atau check out, dan waktunya pulang. |
| `php artisan attendance:roster-preflight` | Hanya membaca: menampilkan per badan usaha siapa yang terdampak bila badan usaha beralih ke jadwal shift. |
| `php artisan employees:apply-resignations` | Terjadwal 00:20. Menonaktifkan karyawan yang resign-nya disetujui dan sudah lewat hari kerja terakhir. |
| `php artisan workers:close-expired-contracts` | Terjadwal 00:15. Mengakhiri kontrak freelancer dan magang yang tanggal selesainya sudah lewat. |
| `php artisan shift-swaps:expire` | Terjadwal 00:05. Menutup pengajuan tukar shift yang tanggalnya sudah lewat. |
| `php artisan sanctum:prune-idle` | Terjadwal harian. Menghapus token API yang tidak dipakai lebih lama dari `sanctum.idle_expiration`. |
| `php artisan shifts:seed-ciledug <badan-usaha>` | Membuat shift brand outlet Ciledug (JChicken, Momoyo, Luuca) beserta kode Talenta-nya; shift yang sudah ada tidak diubah. `--dry-run` untuk pratinjau. |
| `php artisan storage:copy-to-default-disk` | Menyalin foto dan lampiran dari disk `local` dan `public` ke disk bawaan, misalnya setelah pindah ke `s3`. `--dry-run` hanya melaporkan. |
| `php artisan permissions:sync-super-role` | Membuat permission yang dikenal aplikasi dan memastikan role Superadmin memegang semua permission. Aman dijalankan berulang; role lain tidak disentuh dan tidak ada permission yang dilepas. Jalankan setiap deploy setelah `php artisan migrate` (migrasi `2026_12_06_140000` juga menjalankannya sekali). |
| `php artisan permissions:prune-stale` | Menampilkan permission usang: baris yang tidak ditawarkan halaman Roles dan tidak dikenal kode (mis. `Restore:*`, `*:Tenant`, `Update:Approver`, `Assign:Bod`), beserta jumlah role dan user pemegangnya. Tidak menghapus apa pun kecuali dijalankan dengan `--force` setelah daftarnya dibaca; tidak pernah dijalankan otomatis. |
| `php artisan foundation:audit` | Cek data sebelum rilis, hanya membaca: `APP_ENV`, cache/antrean/prefix, role super, pemegang permission sensitif, jumlah permission usang, baris `Assign:%`, engine dan collation database. Hal yang harus dicek manual di server dicetak di akhir. |
| `php artisan core:sync-permissions` | Mengirim permission Shield ke Core API. Butuh `CORE_BASE_URL`, `CORE_SYSTEM_CODE`, dan `CORE_SERVICE_TOKEN` di `.env`; tanpa token atau kode sistem perintah berhenti dengan error. Permission yang hanya dikelola di sini tidak dikirim: Horizon dan Log Viewer, `Impersonate:User`, `*:Role`, `Assign:*`, `ManageAccess:User`, dan `*:Tenant`. Baris sisa yang tidak lagi ditawarkan halaman Roles (lihat `permissions:prune-stale`) juga tidak dikirim. |

## Test

```bash
php artisan test --compact
```

Test memakai SQLite in-memory, jadi tidak menyentuh database lokal.

## Dokumentasi

| Dokumen | Isi |
|---|---|
| [AKSES.md](AKSES.md) | Role, Akses Data, dan alur persetujuan. |
| [API.md](API.md) | REST API v1 dan halaman mobile per role. |
| [UAT.md](UAT.md) | Skenario uji penerimaan. |
| [QA-STAGING.md](QA-STAGING.md) | Rencana QA staging untuk web, Android, dan iOS. |
| [QA-FREELANCE-PIC.md](QA-FREELANCE-PIC.md) | Catatan QA alur PIC, freelance, absensi, lembur, dan laporan gaji. |
| [AGENTS.md](AGENTS.md), [CLAUDE.md](CLAUDE.md) | Panduan untuk AI agent, dibuat oleh Laravel Boost. |
