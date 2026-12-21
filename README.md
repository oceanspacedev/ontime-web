<p align="center">
  <img src="public/images/icon.svg" alt="Logo OnTime" width="150">
</p>

<h1 align="center">OnTime</h1>

<p align="center">
  Aplikasi presensi dan pengajuan karyawan untuk banyak badan usaha.
  Panel admin dibangun dengan Filament, dan aplikasi mobile memakai REST API v1.
</p>

OnTime menyediakan tiga jalur penggunaan:

- **Panel admin Filament** di `/admin` untuk mengelola organisasi, pekerja, jadwal, presensi, pengajuan, dan persetujuan. `GET /` diarahkan ke `/admin`.
- **REST API v1** di `/api/v1` untuk aplikasi mobile di folder `mobile/`. Kontraknya ada di [API.md](API.md).
- **Webhook karyawan** di `POST /api/webhooks/employees` untuk sinkronisasi karyawan dari Core HR. Opsional, dan ditolak selama `CORE_WEBHOOK_SECRET` kosong.

Rute lain di `routes/web.php` hanya pendukung ketiganya: login tanpa password di `/phone-login` dan `/email-login`, kebijakan privasi publik di `/kebijakan-privasi`, unggah selfie, video Panduan, dan tes Google Maps untuk panel, serta tautan magic link dan unduh rekap tim untuk aplikasi mobile. Health check ada di `/up`.

Bahasa utama aplikasi adalah Bahasa Indonesia (locale `id`) dan seluruh perhitungan waktu memakai zona waktu `Asia/Jakarta`. Keduanya nilai bawaan `config/app.php` dan bisa ditimpa lewat `APP_LOCALE` dan `APP_TIMEZONE`.

> [!IMPORTANT]
> `FACE_DRIVER=basic` (bawaan) **bukan pengenalan wajah sungguhan**: driver itu hanya membandingkan warna piksel foto yang diperkecil, jadi cahaya dan latar belakang berpengaruh sebesar wajah. Selama `basic` dipakai, panel menandai mode "Foto + Wajah" sebagai tidak akurat dan mode liveness tidak bisa dipilih. Jangan mengandalkan verifikasi wajah sebagai bukti identitas sebelum `FACE_DRIVER=compreface` dipasang; caranya ada di [Integrasi opsional](#integrasi-opsional).

## Daftar isi

- [Tujuan dan scope](#tujuan-dan-scope)
- [Fitur utama](#fitur-utama)
- [Role dan hak akses](#role-dan-hak-akses)
- [Cara kerja aplikasi](#cara-kerja-aplikasi)
- [Arsitektur](#arsitektur)
- [Tech stack](#tech-stack)
- [Persiapan development](#persiapan-development)
- [Konfigurasi environment](#konfigurasi-environment)
- [Menjalankan aplikasi](#menjalankan-aplikasi)
- [Aplikasi mobile](#aplikasi-mobile)
- [Perintah artisan](#perintah-artisan)
- [Dokumentasi](#dokumentasi)
- [Workflow development](#workflow-development)
- [Testing dan quality check](#testing-dan-quality-check)
- [Batasan dan technical debt](#batasan-dan-technical-debt)
- [Troubleshooting](#troubleshooting)

## Tujuan dan scope

OnTime mencatat presensi dan mengelola pengajuan pekerja (karyawan, peserta magang, dan freelancer) untuk banyak badan usaha dalam satu instalasi. Setiap Klien mengatur sendiri struktur organisasi, kebijakan absensi, jadwal shift, dan alur persetujuannya. Pekerja absen dan mengajukan cuti, lembur, koreksi, atau pengunduran diri dari aplikasi mobile atau panel web, lalu pengajuan itu disetujui bertahap oleh penyetuju yang berhak.

### Termasuk dalam scope

- Panel Filament di `/admin`, termasuk dasbor, menu Panduan, dan Pengaturan Sistem.
- Klien dan PIC: Superadmin membuat Klien beserta akun PIC-nya, lalu PIC mengatur kliennya sendiri.
- Struktur organisasi: badan usaha, divisi bertingkat, lokasi dan cabang dengan geofence, tingkat jabatan, dan posisi.
- Data karyawan, peserta magang, dan freelancer, termasuk akun login, import dan ekspor CSV atau Excel, serta import JSON dari Talenta.
- Presensi dari aplikasi mobile dan dari Presensi Mandiri di panel, dengan GPS (geofence dan deteksi lokasi palsu) dan verifikasi selfie (foto, wajah, atau liveness).
- Master shift, shift default per pekerja, jadwal shift per tanggal, tukar shift, dan check in di luar jadwal.
- Pengajuan cuti dan izin, lembur, koreksi absensi, dan pengunduran diri, dengan persetujuan bertingkat.
- Laporan absensi dengan ekspor Excel, rekap tim bulanan, kalender cuti tim, dan surat yang bisa dicetak.
- REST API v1 untuk aplikasi mobile, dengan token Laravel Sanctum.
- Login dengan email dan password, kode OTP WhatsApp, serta kode OTP atau magic link email, di panel maupun di API.
- Notifikasi di panel, push lewat OneSignal, dan pengingat terjadwal.
- Integrasi Core: webhook karyawan dan `php artisan core:sync-permissions`.
- Horizon di `/horizon`, Log Viewer di `/log-viewer`, dan health check di `/up`.

### Di luar scope implementasi saat ini

- Registrasi mandiri di panel. Dimatikan lewat `->registration(false)` di `AdminPanelProvider`; akun dibuat dari Manajemen User, dari data pekerja, atau oleh Superadmin saat membuat Klien.
- Login SSO lewat akun Core. Sudah dihapus (commit `fdc5d2e`); yang tersisa dari integrasi Core hanyalah webhook karyawan dan `core:sync-permissions`.
- Pembuatan karyawan baru lewat webhook. Aksi `created` dan `updated` hanya memperbarui karyawan yang sudah ada.
- Pengaturan Alur Persetujuan, Master Shift, dan import atau ekspor dari aplikasi mobile. Ketiganya hanya ada di panel web.
- Dokumentasi API otomatis (OpenAPI). Kontrak API ditulis tangan di [API.md](API.md).
- Pipeline CI/CD, image container, berkas Compose, atau skrip deploy untuk backend Laravel di repositori ini.

## Fitur utama

- **Struktur organisasi:** badan usaha, divisi bertingkat, lokasi dan cabang dengan geofence, tingkat jabatan, dan posisi.
- **Pekerja:** karyawan, peserta magang, dan freelancer. Akun login bisa dibuat dari data pekerja, dan info akunnya dikirim lewat WhatsApp.
- **Presensi:** delapan mode per badan usaha dari GPS (geofence dan deteksi lokasi palsu) dan verifikasi selfie (tanpa foto, foto, foto + wajah, atau liveness gerak kepala + wajah). Aturannya sama di aplikasi mobile dan panel web. Absen di luar geofence, lokasi palsu, atau wajah tidak cocok bisa dialihkan ke alur persetujuan.
- **Jadwal dan shift:** master shift per badan usaha, shift default per pekerja, dan jadwal massal per tanggal.
- **Pengajuan:** cuti dan izin dengan kuota tahunan, lembur dengan durasi aktual, koreksi absensi, dan pengunduran diri.
- **Persetujuan bertingkat:** tahap diatur per badan usaha dan jenis pengajuan, bisa ditimpa per divisi, dengan notifikasi di panel untuk penyetuju.
- **Akses data ala ERP:** role menentukan apa yang boleh dilakukan, Akses Data menentukan data siapa. Lihat [AKSES.md](AKSES.md).
- **Laporan:** laporan absensi dengan ekspor Excel, kalender cuti tim, dan surat yang bisa dicetak.
- **Import dan ekspor:** CSV atau Excel untuk karyawan, magang, dan freelancer, serta import JSON dari Talenta.
- **Klien dan PIC:** satu instalasi melayani banyak Klien. Superadmin membuat Klien beserta akun PIC-nya, lalu PIC mengatur kliennya sendiri.
- **Tukar shift:** pekerja mengajukan tukar atau serah shift ke rekan satu badan usaha dari aplikasi mobile. Setelah rekan menerima, pengajuan masuk alur persetujuan.
- **Masuk di luar jadwal:** check in pada hari tanpa jadwal tetap dicatat dengan menyebut shift yang digantikan, lalu menunggu persetujuan.
- **Notifikasi dan pengingat:** notifikasi di panel, push ke aplikasi mobile dan browser lewat OneSignal, pengingat shift, dan pengingat untuk penyetuju.
- **Panduan:** menu Panduan berisi video tutorial alur OnTime, panel web, dan aplikasi mobile.
- **Sertifikat magang:** PDF sertifikat untuk peserta magang yang sudah selesai, digambar di atas blanko milik Klien-nya.

Ketersediaan modul pada tiap jalur:

| Modul | Panel `/admin` | API v1 | Keterangan |
|---|:---:|:---:|---|
| Klien dan akun PIC | Superadmin | Tidak | Menu Klien hanya untuk Superadmin |
| Badan usaha, divisi, lokasi | Ya | Ya | API lewat `/client/*`. Tingkat jabatan dan posisi hanya bisa dibaca lewat `/master/*` |
| Kebijakan absensi | Ya | Ya | Aturan yang sama di keduanya (`CompanyPolicyService`) |
| Data pekerja | Ya | Sebagian | API membaca lewat `/master/*` dan mengelola freelancer lewat `/team/freelancers` |
| Import dan ekspor pekerja, import Talenta | Ya | Tidak | |
| Presensi dan foto master wajah | Ya | Ya | Panel: Presensi Mandiri. Satu aturan di `AttendanceCheckService` |
| Master shift | Ya | Baca saja | API hanya membaca daftar shift sebagai pilihan jadwal (`/team/options`) |
| Jadwal shift | Ya | Ya | API: roster harian, jadwal mingguan, ubah dan salin jadwal lewat `/team/*` |
| Tukar shift | Daftar dan persetujuan | Ya | Diajukan dan dijawab rekan dari aplikasi mobile |
| Cuti dan izin, lembur, koreksi absensi, pengunduran diri | Ya | Ya | |
| Persetujuan | Ya | Ya | Panel: Persetujuan Masuk. API: `/approvals/*` |
| Alur persetujuan | Ya | Baca saja | API: `/master/approval-flows` |
| Laporan absensi | Ya | Ya | Panel: ekspor Excel. API: `/laporan-absensi` dan rekap tim bulanan `/team/recap` |
| Kalender cuti tim | Ya | Ya | |
| Akun dan Akses Data | Ya | Ya | Panel: Manajemen User. API: `/client/accounts` |
| Roles dan permission | Superadmin | Baca saja | API: `/shield/*`, juga hanya untuk Superadmin |
| Panduan dan Pengaturan Sistem | Ya | Tidak | Pengaturan Sistem butuh permission `View:PengaturanSistem` |

## Role dan hak akses

Hak setiap akun ditentukan tiga hal:

- **Klien** adalah batas paling luar. Setiap badan usaha dan setiap akun selain Superadmin milik satu Klien, dan tidak ada akses yang menembus Klien lain.
- **Permission** menentukan apa yang boleh dilakukan. Permission dicentang per role di halaman Roles (Filament Shield). Menu dan aksi diperiksa lewat permission, bukan nama role; pengecualiannya Superadmin, yang lolos semua pemeriksaan lewat `Gate::before`, dan tahap persetujuan, yang dicocokkan dengan role akun.
- **Akses Data** menentukan untuk pekerja mana hak itu berlaku, di dalam Klien-nya.

Role sistem dan fungsi bawaannya (`app/Enums/SystemRole.php`, `app/Support/RolePermissions.php`):

| Role | Fungsi bawaan |
|---|---|
| Superadmin | Pemilik platform. Membuat Klien dan PIC-nya, dan satu-satunya yang melihat lintas Klien. |
| PIC | Pemilik akun Klien. Selalu juga Admin; menambah atau menghapus badan usaha kliennya dan memberi role Admin. Hanya Superadmin yang memberi role PIC. |
| Admin | Mengelola pekerja, absensi, shift, pengajuan, dan akun di dalam Akses Data-nya. |
| Koordinator | Mengelola outlet di dalam Akses Data-nya: freelancer, master shift, jadwal, dan data absensi, tanpa pengaturan badan usaha. Satu persetujuannya menutup semua tahap. |
| BOD | Menyetujui tahap BOD untuk pekerja di dalam Akses Data-nya. |
| Approver | Menyetujui tahap Approver untuk pekerja di dalam Akses Data-nya. |
| Employee | Absen dan membuat pengajuan untuk dirinya sendiri. Cuti tahunan hanya bila HR menyalakannya di data karyawan. |
| Intern | Seperti Employee, tanpa menu Kalender Cuti Tim dan tanpa cuti tahunan. |
| Freelancer | Seperti Employee, tanpa cuti tahunan. |

Tingkat Akses Data (`app/Enums/DataScope.php`, `app/Services/DataAccessService.php`):

| Tingkat | Data yang terjangkau |
|---|---|
| Semua | Seluruh badan usaha milik Klien-nya (Superadmin: seluruh platform). |
| Badan Usaha | Badan usaha yang dipilih, beserta semua divisinya. |
| Divisi | Divisi yang dipilih, termasuk semua sub-divisinya. |
| Pribadi | Hanya data milik sendiri. Akun baru mulai dari tingkat ini. |

Aturan yang berlaku untuk semua akun:

- Setiap pengguna selalu melihat data miliknya sendiri, di tingkat mana pun.
- Akun hanya bisa membuka panel bila aktif, Klien-nya aktif, dan punya minimal satu role (`User::canAccessPanel()`).
- Akses Data tidak menggantikan role: BOD dengan Akses Data Semua tetap tidak bisa menyetujui tahap Approver.
- Sembilan role sistem di atas tidak bisa diganti nama atau dihapus. Permission-nya bisa diubah dan role baru bisa dibuat di halaman Roles, yang hanya terbuka untuk Superadmin karena role dipakai bersama semua Klien.
- Role Superadmin harus memegang semua permission. `php artisan permissions:sync-super-role` menjaganya; lihat [Perintah artisan](#perintah-artisan).

Tabel menu per role, permission khusus (misalnya `ApproveAnyStage:Approval`, `ApproveAllStages:Approval`, `ManageAccess:User`, dan `Assign:<Role>`), dan contoh pengaturan ada di [AKSES.md](AKSES.md).

### Login

Halaman login sama dengan aplikasi lain di grup (gais-web, dnd-web, helpdesk-web):

- **Email dan password** selalu tersedia.
- **WhatsApp:** kode OTP dikirim ke nomor valid mana pun yang diketik, tetapi hanya nomor yang tercatat di akun atau data pekerjanya yang bisa masuk. Nomor yang tercatat di lebih dari satu akun hanya bisa login bila tepat satu dari akun itu masih bisa masuk.
- **Email:** satu email berisi kode OTP dan tombol magic link. Keduanya hanya bisa dipakai sekali.

Tombol WhatsApp dan Email hanya muncul bila integrasinya diisi. Akun nonaktif atau tanpa role tidak bisa masuk lewat cara apa pun. Sebelum kode diverifikasi, halaman login tidak memberi tahu apakah sebuah nomor atau email terdaftar.

Aplikasi mobile memakai tiga cara yang sama lewat `/api/v1/auth/*`.

### Masuk sebagai

Aksi **Masuk sebagai** di tabel Manajemen User dan di halaman Edit user hanya untuk akun yang memegang permission `Impersonate:User`; secara bawaan hanya Superadmin. Akun yang bisa dimasuki harus memenuhi semua syarat berikut: (1) bukan Superadmin; (2) bisa membuka panel: akunnya aktif, Klien-nya aktif, dan punya role; (3) jangkauan datanya berada di dalam jangkauan pelaku: pelaku selain Superadmin hanya bisa memasuki akun dari Klien yang sama, yang Akses Data-nya tidak lebih luas dari miliknya, dan yang data pekerjanya berada dalam Akses Data pelaku (akun tanpa data pekerja hanya untuk pelaku dengan Akses Data Semua); (4) semua permission akun itu, lewat role maupun langsung, juga dimiliki pelaku (Superadmin lolos semua permission, jadi syarat ini tidak diperiksa baginya). Setiap mulai dan akhir sesi dicatat di log aplikasi (`Impersonation started.` / `Impersonation ended.`) beserta ID pelaku, ID akun yang dimasuki, dan alamat IP, termasuk bila sesi berakhir karena logout. Tombol **Kembali ke akun saya** menolak pelaku yang akunnya sudah dihapus, dinonaktifkan, atau kehilangan permission-nya, lalu mengakhiri sesi. Semua tindakan selama sesi itu tercatat atas nama akun yang dimasuki; karena itu check in, check out, selfie, dan pendaftaran Foto Master Wajah di panel ditolak selama sesi tersebut. Rinciannya ada di [AKSES.md](AKSES.md).

### Horizon dan Log Viewer

Pemasangannya sama dengan dnd-web, gais-web, dan helpdesk-web.

| Halaman | Isi |
|---|---|
| `/horizon` | Antrean `notifications`, `default`, dan `exports`: job yang berjalan, gagal, dan metriknya. |
| `/log-viewer` | Isi file log di `storage/logs`. |

- **Akses:** Horizon hanya untuk akun dengan jangkauan data penuh yang memegang permission `View:Horizon`. Jangkauan data penuh hanya dimiliki Superadmin (isinya mencakup semua klien), jadi akun lain ditolak di Horizon maupun Log Viewer walau diberi permission-nya. Log Viewer, termasuk unduh dan hapus log, dijaga gate Laravel yang selalu meloloskan Superadmin lewat `Gate::before`; baginya `View:LogViewer` hanya menentukan tampil tidaknya tautan di sidebar. Role Superadmin memegang `View:Horizon`, `View:LogViewer`, `Download:LogViewer`, dan `Delete:LogViewer` secara bawaan. Akun yang dinonaktifkan ditolak di kedua halaman. Tautannya ada di kaki sidebar panel.
- **Path:** bisa diubah lewat `HORIZON_PATH` dan `LOG_VIEWER_PATH`. Log Viewer bisa dimatikan dengan `LOG_VIEWER_ENABLED=false`.
- **Server:** jalankan `php artisan horizon` lewat Supervisor supaya tetap hidup, dan jalankan `php artisan horizon:terminate` setiap deploy supaya Horizon memuat kode baru. Pasang cron `php artisan schedule:run` tiap menit; tugas yang dijalankannya ada di [Scheduler](#scheduler).

## Cara kerja aplikasi

```mermaid
flowchart TD
    A["Superadmin membuat Klien dan akun PIC"] --> B["PIC atau Admin menyiapkan badan usaha, divisi, lokasi, kebijakan absensi, shift, dan alur persetujuan"]
    B --> C["Data pekerja dan akun login"]
    C --> D["Jadwal: shift per tanggal, shift default, atau jam kerja badan usaha"]
    D --> E["Check in atau check out dari aplikasi mobile atau Presensi Mandiri"]
    E --> F{"Aturan GPS dan selfie"}
    F -->|"Lolos"| G["Presensi tercatat: tepat waktu atau terlambat"]
    F -->|"Boleh dialihkan"| H["Presensi menunggu persetujuan"]
    F -->|"Ditolak"| I["Presensi tidak tercatat"]
    C --> J["Pengajuan: cuti, lembur, koreksi, resign, tukar shift"]
    H --> K["Tahap persetujuan sesuai alur badan usaha atau divisi"]
    J --> K
    K -->|"Tahap terakhir disetujui"| L["Data absensi, cuti, jadwal, atau status karyawan diperbarui"]
    K -->|"Ditolak"| M["Pengajuan berhenti"]
    G --> N["Laporan absensi dan rekap"]
    L --> N
```

### 1. Klien, organisasi, dan pekerja

1. Superadmin membuat Klien di menu Klien, sekaligus akun PIC-nya. Akun PIC memegang role Admin dan PIC dengan Akses Data Semua, dan data login-nya dikirim lewat WhatsApp.
2. PIC mengatur kliennya sendiri: badan usaha, divisi, lokasi, kebijakan absensi, master shift, alur persetujuan, pekerja, dan akun, termasuk Admin lain. Kode badan usaha cukup unik di dalam satu Klien.
3. Badan usaha baru langsung mendapat alur persetujuan bawaan, karena tanpa alur pekerjanya tidak bisa membuat pengajuan (`CompanyProvisioningService`).
4. Pekerja dicatat sebagai karyawan, peserta magang, atau freelancer pada satu badan usaha dan divisi, satu per satu atau lewat import. Akun login yang dibuat dari data pekerja masuk ke Klien badan usahanya dan mendapat role Employee, Intern, atau Freelancer sesuai jenisnya.
5. Saat kontrak berakhir, pekerja menjadi tidak aktif dan akunnya dinonaktifkan, tidak dihapus. `workers:close-expired-contracts` dan `employees:apply-resignations` menjalankannya tiap malam.

PIC dan Admin juga mengatur kebijakan absensi, lokasi, badan usaha dan divisi, serta akun dari aplikasi mobile lewat `/api/v1/client/*`, dengan aturan yang sama dengan panel.

### 2. Presensi dengan GPS dan selfie

Mode presensi ditentukan kebijakan absensi badan usaha dari dua pengaturan yang berdiri sendiri: GPS (mati atau aktif) dan verifikasi selfie (`none`, `photo`, `face`, atau `liveness`). Kombinasinya memberi delapan mode, dari "Klik saja" sampai "GPS + Liveness + Wajah".

Check in dan check out, dari API maupun dari Presensi Mandiri di panel, melewati aturan yang sama di `app/Services/AttendanceCheckService.php`, berurutan:

1. **GPS aktif:** koordinat wajib dikirim. Lokasi palsu ditolak, atau dialihkan ke persetujuan bila kebijakan memilihnya. Posisi di luar geofence dialihkan ke persetujuan. Geofence mencakup kantor utama dan semua lokasi aktif; bila jadwal hari itu menunjuk outlet, hanya outlet itu yang diterima. Radius memakai radius lokasi, kalau kosong radius kebijakan, kalau kosong 100 meter.
2. **Mode `photo` dan `face`:** foto selfie wajib.
3. **Mode `face` dan `liveness`:** foto master wajah pekerja harus sudah terpasang.
4. **Mode `liveness`:** server memberi tantangan tiga foto gerak kepala (hadap depan, tengok kiri, tengok kanan) dengan urutan acak. Tantangan berlaku sekali selama `LIVENESS_TTL_SECONDS`. Gerakan yang tidak sesuai selalu ditolak, tidak pernah dialihkan ke persetujuan.
5. **Wajah tidak cocok** (skor di bawah ambang kebijakan, bawaan 60): ditolak, atau dialihkan ke persetujuan bila kebijakan memilihnya.
6. **Layanan wajah tidak bisa dihubungi:** dibalas 503 dan presensi tidak tercatat.

Presensi yang dialihkan tetap tercatat dengan status `pending_approval` dan masuk alur persetujuan jenis `geofence`. Foto dari percobaan yang ditolak dihapus lagi dari penyimpanan.

Keterlambatan dihitung terhadap jadwal yang berlaku saat check in, dengan toleransi milik shift atau, kalau kosong, toleransi kebijakan (bawaan 15 menit). Check in diterima sejak 60 menit sebelum sesi mulai. Check out langsung diterima sampai 6 jam setelah jam selesai terjadwal atau sampai akhir hari presensinya, mana yang lebih akhir; untuk shift yang melewati tengah malam batasnya paling tidak 20 jam sejak check in. Lewat dari itu, jam pulang diajukan lewat koreksi absensi.

Selama sesi **Masuk sebagai**, presensi di panel ditolak.

### 3. Jadwal dan shift

Jam kerja seorang pekerja pada suatu tanggal diambil berurutan dari (`app/Services/WorkScheduleService.php`):

1. jadwal shift bertanggal (sebuah shift, atau libur);
2. shift default pekerja;
3. jam kerja kebijakan badan usaha.

Di badan usaha yang memakai roster shift (`company_policies.uses_shift_roster`), hari tanpa baris jadwal berarti tidak terjadwal, kecuali untuk pekerja berjam tetap yang punya shift default. `php artisan attendance:roster-preflight` menampilkan siapa yang terdampak sebelum sebuah badan usaha beralih ke mode itu.

- **Master shift** dibuat per badan usaha dan bisa diikat ke satu divisi (brand). Shift bisa terdiri dari dua segmen (split shift) dan bisa melewati tengah malam.
- **Jadwal** bisa menunjuk outlet (lokasi) dan seksi tempat pekerja bertugas. Jadwal diatur dari menu Jadwal Shift (Atur Jadwal, Salin Minggu, Ekspor Excel, Impor Excel) dan Jadwal Mingguan di panel, atau dari aplikasi mobile (`/api/v1/team/*`).
- **Jadwal yang sudah punya check in terkunci.** Perubahannya hanya lewat koreksi absensi yang disetujui, dan setiap perubahan jadwal dicatat di tabel `shift_schedule_changes`.
- **Tukar shift** punya dua jenis: tukar (dua pekerja bertukar jadwal) dan serah (rekan yang libur mengambil shift pengaju). Urutannya: menunggu rekan, rekan menerima, menunggu persetujuan, lalu disetujui. Pengajuan juga bisa berakhir ditolak rekan, ditolak penyetuju, dibatalkan pengaju, kedaluwarsa karena tanggalnya lewat, atau gagal diterapkan karena jadwal berubah atau salah satu pekerja sudah check in sebelum persetujuan akhir.
- **Masuk di luar jadwal** dipakai saat pekerja menggantikan shift pada hari ia tidak terjadwal. Check in diterima tetapi menunggu persetujuan lewat alur `geofence`. Setelah disetujui, jadwal pekerja hari itu menjadi shift yang digantikan, dan rekan yang digantikan mendapat libur bila belum check in.

### 4. Pengajuan dan persetujuan bertingkat

Jenis pengajuan: cuti dan izin (Cuti Tahunan, Izin, Sakit, Cuti Melahirkan, Cuti Tanpa Gaji), lembur, koreksi absensi, dan pengunduran diri (butuh profil karyawan). Dua jenis lain dibuat sistem: presensi yang dialihkan (`geofence`) dan tukar shift (`shift_swap`).

Cuti tahunan hanya untuk karyawan yang cutinya dinyalakan HR. Kuotanya memakai kuota karyawan itu sendiri atau, kalau kosong, kuota kebijakan badan usaha (bawaan 12 hari per tahun). Peserta magang dan freelancer tidak pernah mendapat cuti tahunan.

Saat pengajuan dibuat, tahap persetujuannya disalin dari alur yang berlaku untuk pekerja itu (`app/Services/ApprovalFlowService.php`): aturan divisinya, kalau tidak ada aturan divisi terdekat di atasnya, kalau tidak ada alur badan usaha. Alur bawaan badan usaha baru adalah satu tahap Approver untuk setiap jenis pengajuan. Setiap tahap menunjuk sebuah role atau seorang user. Superadmin tidak pernah menjadi tahap persetujuan Klien.

Tahap yang sedang aktif boleh diproses oleh:

1. akun yang role-nya sama dengan role tahap, bila pengaju ada di dalam Akses Data-nya;
2. akun yang ditunjuk langsung oleh tahap, selama masih aktif dan satu Klien dengan pengaju;
3. pemegang `ApproveAnyStage:Approval` (bawaan Admin dan Koordinator), untuk pekerja di dalam Akses Data-nya;
4. Superadmin, untuk keperluan bantuan. Superadmin tidak pernah dinotifikasi.

Batasan yang selalu berlaku:

- Pengaju tidak pernah memberi persetujuan akhir untuk pengajuannya sendiri. Superadmin dan pemegang `ApproveAnyStage:Approval` tidak boleh memproses pengajuannya sendiri sama sekali, dan kedua pekerja pada tukar shift tidak boleh memproses tahapnya.
- Bila beberapa orang berhak di tahap yang sama, persetujuan dari salah satunya sudah memajukan pengajuan. Pemegang `ApproveAllStages:Approval` (bawaan Koordinator) menutup semua tahap dengan satu persetujuan.
- Penolakan di tahap mana pun langsung menghentikan pengajuan.
- Data baru berubah setelah tahap terakhir disetujui: cuti menulis baris presensi cuti, koreksi menerapkan jam ke presensi, presensi yang dialihkan menjadi tepat waktu atau terlambat, tukar shift menukar jadwal, dan pengunduran diri menonaktifkan karyawan beserta akunnya setelah hari kerja terakhirnya lewat.
- Sebelum persetujuan akhir cuti, kuota dan tumpang tindih cuti tahunan diperiksa ulang, dan cuti ditolak bila pekerja sudah check in pada tanggalnya. Lembur tidak disetujui pada tanggal cuti yang sudah disetujui.
- Persetujuan dan penolakan berjalan dalam transaksi dengan kunci baris, jadi dua penyetuju tidak bisa memproses tahap yang sama bersamaan.

Penyetuju yang berhak mendapat notifikasi di panel dan push setiap kali pengajuan masuk ke tahapnya. Pengaju mendapat push saat pengajuannya disetujui atau ditolak. `approvals:remind-stalled` mengingatkan penyetuju untuk pengajuan yang menunggu terlalu lama. Aturan lengkapnya ada di [AKSES.md](AKSES.md).

## Arsitektur

```mermaid
flowchart LR
    Browser["Browser pengguna panel"] --> Panel["Panel Filament /admin"]
    Mobile["Aplikasi mobile Expo"] --> Api["REST API v1 /api/v1 dengan Sanctum"]
    CoreHr["Core HR"] -.-> Webhook["POST /api/webhooks/employees"]
    Panel --> Services["app/Services: presensi, jadwal, persetujuan, Akses Data"]
    Api --> Services
    Webhook --> Services
    Services --> Models["Model Eloquent"]
    Models --> Db[("SQLite atau MySQL")]
    Services --> Disk[("Disk berkas: local, public, atau s3")]
    Panel --> Queue["Antrean Redis: notifications, default, exports"]
    Services --> Queue
    Queue --> Horizon["Laravel Horizon"]
    Horizon -.-> OneSignal["OneSignal: push ke aplikasi dan browser"]
    Horizon --> Db
    Cron["Cron schedule:run tiap menit"] --> Scheduler["Scheduler: routes/console.php"]
    Scheduler --> Services
    Services -.-> Wag["WagHub: OTP dan info akun WhatsApp"]
    Services -.-> Smtp["SMTP: email login"]
    Services -.-> Face["CompreFace: verifikasi wajah dan liveness"]
    Services -.-> CoreApi["Core API: core:sync-permissions"]
    Panel -.-> Maps["Google Maps atau OpenStreetMap"]
```

Garis putus-putus adalah integrasi dengan layanan luar, semuanya opsional. Sesi dan cache disimpan di database secara bawaan (`SESSION_DRIVER=database`, `CACHE_STORE=database`); Redis dipakai untuk antrean. Push notifikasi diantrekan di `notifications`, import dan ekspor pekerja di `exports`.

### Peta source code

| Lokasi | Tanggung jawab |
|---|---|
| `app/Filament/Resources` | Resource panel: badan usaha, divisi, lokasi, tingkat jabatan, posisi, karyawan, magang, freelance, shift, jadwal shift, tukar shift, absensi, koreksi, cuti, lembur, pengunduran diri, alur persetujuan, user, dan Klien. `ApproverResource` sudah pensiun |
| `app/Filament/Pages` | Presensi Mandiri (`AbsenHariIni`), Persetujuan Masuk (`ApprovalSaya`), Jadwal Mingguan, Kalender Cuti Tim, Laporan Absensi, Panduan, dan Pengaturan Sistem |
| `app/Filament/Widgets` | Widget dasbor: `UserProfileWidget`, `PresensiWidget`, `ApproverPendingWidget`, `EmployeeStatsWidget`, `OutletTodayWidget`, `SuperadminOverviewWidget` |
| `app/Filament/Auth/Pages` | Halaman login OTP WhatsApp (`PhoneLogin`) dan email (`EmailLogin`) |
| `app/Filament/Imports`, `Exports`, `Actions`, `Concerns`, `Forms` | Import dan ekspor pekerja, aksi bersama, trait resource, dan field form (pemilih peta, foto master wajah) |
| `app/Http/Controllers/Api/V1` | Controller REST API v1. `Api/EmployeeWebhookController.php` menerima webhook karyawan |
| `app/Http/Controllers` | Unggah selfie panel, video Panduan, unduh rekap tim, tes Google Maps, dan magic link aplikasi mobile |
| `app/Http/Requests/Api/V1`, `app/Http/Resources/Api/V1` | Validasi input dan bentuk respons API |
| `app/Http/Middleware` | Penolakan akun nonaktif di Horizon dan Log Viewer, dan penjaga sesi Masuk sebagai |
| `app/Models` | Model Eloquent dan relasinya |
| `app/Services` | Logika domain: aturan presensi (`AttendanceCheckService`, `Attendance/`, `Face/`), jadwal dan sesi kerja, alur persetujuan, Akses Data, akun pekerja, OTP, WhatsApp, OneSignal, import Talenta, dan Core |
| `app/Support` | Bawaan role dan katalog permission (`RolePermissions`), akses Horizon dan Log Viewer (`ObservabilityAccess`), tautan berkas (`StorageUrl`), dan token unggah selfie |
| `app/Enums` | `SystemRole`, `DataScope`, dan `AttendanceStatus` |
| `app/Policies` | Hanya `RolePolicy`. Resource lain memeriksa permission dan Akses Data sendiri |
| `app/Notifications` | Notifikasi persetujuan, pengingat presensi, tukar shift, dan channel OneSignal |
| `app/Console/Commands` | Lima belas perintah artisan di [Perintah artisan](#perintah-artisan) |
| `app/Exports`, `app/Mail` | Ekspor Excel laporan absensi dan email login |
| `app/Providers` | `AppServiceProvider` (gate, rate limit, driver wajah), `AdminPanelProvider` (panel), dan `HorizonServiceProvider` |
| `config/` | Konfigurasi. Yang khas aplikasi: `services.php` (integrasi), `core.php`, `filament-shield.php`, `horizon.php`, `log-viewer.php`, `sanctum.php`, dan `mekaya.php` |
| `database/migrations` | Evolusi schema, termasuk role dan permission bawaan |
| `database/seeders` | `DatabaseSeeder` (data demo, hanya lokal) dan seeder pendukungnya |
| `routes/web.php` | Redirect `/`, login tanpa password, kebijakan privasi, unggah selfie, video Panduan, tes Google Maps, magic link aplikasi mobile, dan unduh rekap tim |
| `routes/api.php` | Webhook karyawan dan seluruh REST API v1 |
| `routes/console.php` | Jadwal scheduler |
| `resources/views` | Blade untuk login, halaman panel, widget, email, dan kebijakan privasi |
| `resources/css/filament/admin/theme.css` | Tema panel yang di-build Vite |
| `resources/videos/panduan` | Video dan poster menu Panduan |
| `lang/` | Terjemahan `id` dan terjemahan paket |
| `tests/` | `tests/Unit` dan `tests/Feature` (PHPUnit) |
| `mobile/` | Aplikasi mobile Expo, proyek terpisah di repositori yang sama |
| `.github/workflows/pr-to-main.yml` | Penjaga pull request `staging` ke `main` |
| [`AGENTS.md`](AGENTS.md), `CLAUDE.md`, `.claude/skills`, `.agents/skills`, `.mcp.json` | Panduan, skill, dan konfigurasi MCP untuk agen AI, dibuat Laravel Boost dari `boost.json`; perbarui dengan `php artisan boost:update` |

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

## Persiapan development

### Prasyarat

- Git.
- PHP 8.3 atau lebih baru (`composer.json` menulis `^8.3`).
- Composer 2.
- Node.js 20.19+ atau 22.12+ (Vite 8).
- SQLite (default `.env.example`) atau MySQL.
- Redis. Antrean memakai Redis, jadi Redis harus berjalan dan ekstensi `phpredis` terpasang.
- Extension PHP: `curl`, `dom`, `fileinfo`, `gd`, `iconv`, `intl`, `mbstring`, `openssl`, `pcntl`, `pdo_sqlite` (atau `pdo_mysql`), `posix`, `simplexml`, `xml`, `xmlreader`, `xmlwriter`, `zip`, dan `zlib`. `pcntl` dan `posix` diminta Laravel Horizon, dan `redis` (phpredis) dibutuhkan untuk koneksi Redis.

### Clone dan dependency

```bash
git clone https://github.com/oceanspacedev/ontime-web.git
cd ontime-web
git switch staging

composer install
npm install
cp .env.example .env
php artisan key:generate
```

Composer memasang `kungfufafa/mekaya-theme` dari repositori Git yang tercantum di `composer.json`. `composer.lock` dan `package-lock.json` ikut di-commit; jangan menjalankan `composer update` hanya untuk setup, karena `AGENTS.md` melarang mengubah dependency tanpa persetujuan.

### Konfigurasi database

Isi koneksi database di `.env`. `.env.example` memakai SQLite:

```dotenv
DB_CONNECTION=sqlite
```

Tanpa `DB_DATABASE`, berkasnya adalah `database/database.sqlite`; bila belum ada, `php artisan migrate` menawarkan untuk membuatnya. Untuk MySQL, ganti menjadi `DB_CONNECTION=mysql` lalu aktifkan dan isi baris `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, dan `DB_PASSWORD` yang dikomentari di `.env.example`.

Jalankan migrasi. Tambahkan `--seed` kalau ingin data demo.

```bash
php artisan migrate
```

Sesi dan cache memakai tabel database secara bawaan, jadi panel baru bisa dibuka setelah migrasi berjalan.

Data demo dibuat oleh `database/seeders/DatabaseSeeder.php`. Akun dan password demo bisa dilihat di file itu dan hanya untuk lokal.

> [!WARNING]
> Jangan menjalankan `php artisan migrate:fresh`, `migrate:refresh`, atau `db:wipe` pada database yang berisi data: perintah itu menghapus semua tabel. Jangan menjalankan `--seed` atau `db:seed` di server: `DatabaseSeeder` membuat akun demo dengan password yang tertulis di file itu, dan seeder itu sendiri menolak berjalan bila `APP_ENV=production`.

## Konfigurasi environment

Jangan commit `.env` atau kredensial apa pun ke Git; `.gitignore` sudah mengabaikan `.env`. Daftar berikut mengikuti [`.env.example`](.env.example).

Untuk production, komentar di `.env.example` meminta `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://ontime.oceanspace.co.id`, `SESSION_SECURE_COOKIE=true`, `APP_LOCALE=id`, dan `TRUSTED_PROXIES=*` (atau daftar IP proxy) bila proxy atau load balancer mengakhiri TLS.

| Variabel | Wajib | Fungsi |
|---|:---:|---|
| `APP_KEY` | Ya | Kunci enkripsi Laravel; dibuat dengan `php artisan key:generate`. Nilai yang disimpan dari halaman Pengaturan Sistem dienkripsi dengan kunci ini |
| `APP_NAME` | Tidak | Nama tampilan; `.env.example` mengisi `Ontime`. Prefix Redis (`ontime-database-`), prefix Horizon (`ontime_horizon:`), prefix cache, dan nama cookie sesi diturunkan dari nilai ini |
| `APP_ENV` / `APP_DEBUG` | Ya | Environment dan mode debug. Horizon hanya menjalankan worker untuk `APP_ENV` `production`, `staging`, dan `local` |
| `APP_URL` | Ya | Alamat dasar aplikasi. Bila diawali `https://`, semua tautan yang dibuat aplikasi dipaksa https |
| `TRUSTED_PROXIES` | Di belakang proxy | `*` atau daftar IP dipisah koma, supaya header proxy dipercaya dan request dihitung sebagai https |
| `APP_LOCALE` / `APP_FALLBACK_LOCALE` / `APP_FAKER_LOCALE` | Tidak | `.env.example` mengisi `id`, `en`, dan `id_ID` |
| `DB_CONNECTION` / `DB_*` | Ya | Koneksi database; bawaan `sqlite`, atau `mysql` |
| `SESSION_DRIVER` / `SESSION_LIFETIME` | Ya / Tidak | Sesi disimpan di database; masa berlakunya `43200` menit (30 hari) |
| `CACHE_STORE` / `CACHE_PREFIX` | Ya / Tidak | Cache bawaan `database`. Tantangan liveness disimpan di cache ini |
| `FILESYSTEM_DISK` | Ya | Disk untuk selfie, foto master wajah, dan lampiran: `local` (bawaan, privat di `storage/app/private`), `public`, atau `s3`. Tautan berkas di disk privat bertanda tangan dan berlaku 7 hari |
| `AWS_ACCESS_KEY_ID` / `AWS_SECRET_ACCESS_KEY` / `AWS_DEFAULT_REGION` / `AWS_BUCKET` / `AWS_USE_PATH_STYLE_ENDPOINT` | Untuk S3 | Disk `s3` di `config/filesystems.php` |
| `QUEUE_CONNECTION` | Ya | Bawaan `redis`, diproses Horizon. `REDIS_QUEUE_RETRY_AFTER=360` sengaja lebih lama dari timeout job Horizon (300 detik) supaya import yang lambat tidak dijalankan dua kali |
| `REDIS_CLIENT` / `REDIS_HOST` / `REDIS_PASSWORD` / `REDIS_PORT` | Ya | Koneksi Redis. `REDIS_CLIENT=phpredis` butuh extension PHP `redis` |
| `HORIZON_PATH` | Tidak | Path Horizon; bawaan `horizon` |
| `LOG_VIEWER_ENABLED` / `LOG_VIEWER_PATH` | Tidak | Log Viewer menyala secara bawaan di `log-viewer` |
| `SANCTUM_IDLE_EXPIRATION` | Tidak | Token API (sesi aplikasi mobile) berhenti berlaku setelah sekian menit tidak dipakai; bawaan `129600` (90 hari), `0` berarti tidak pernah |
| `LOG_CHANNEL` / `LOG_STACK` / `LOG_LEVEL` | Tidak | Bawaan `stack`, `single`, dan `debug`: log ditulis ke `storage/logs/laravel.log` |

### Integrasi opsional

Semua kunci di bawah ini boleh dikosongkan di lokal.

| Variabel | Wajib | Fungsi |
|---|:---:|---|
| `WAG_URL`, `WAG_TOKEN` | Untuk WhatsApp | Login dengan kode OTP WhatsApp dan pengiriman info akun lewat WagHub. Nama variabelnya sama dengan gais-web, dnd-web, dan helpdesk-web. `WAG_URL` berisi URL dasar WagHub dan sudah terisi bawaan, jadi cukup isi `WAG_TOKEN`. Opsional: `WHATSAPP_OTP_TTL_MINUTES` (bawaan 5 menit), `WA_CONNECT_TIMEOUT` (5 detik), `WA_API_TIMEOUT` (15 detik). Nama lama `WAG_API_KEY` masih dibaca bila `WAG_TOKEN` kosong |
| `MAIL_MAILER` (misalnya `smtp`), `MAIL_FROM_ADDRESS` | Untuk login email | Login dengan email: satu email berisi kode OTP dan magic link. Tidak tampil selama `MAIL_MAILER=log`. Opsional: `EMAIL_LOGIN_EXPIRES_IN`, masa berlaku kode dan magic link dalam detik (bawaan 600) |
| `MOBILE_APP_DEEP_LINK`, `MOBILE_APP_PLAY_STORE_URL`, `MOBILE_APP_APP_STORE_URL` | Tidak | Deep link tempat magic link email membuka aplikasi mobile (bawaan `ontime://`), dan tautan toko aplikasi yang dikirim bersama info akun baru. Tautan yang dikosongkan tidak dikirim |
| `CORE_WEBHOOK_SECRET` | Untuk webhook | Sinkronisasi karyawan dari Core HR. Webhook ditolak selama kosong |
| `CORE_BASE_URL`, `CORE_SYSTEM_CODE`, `CORE_SERVICE_TOKEN` | Untuk `core:sync-permissions` | Tidak tercantum di `.env.example`. Bawaan `config/core.php`: `http://localhost:8000`, `shelf`, dan kosong; `CORE_TIMEOUT` bawaan 10 detik. Isi `CORE_SYSTEM_CODE` dengan kode sistem OnTime di Core sebelum menjalankan perintahnya |
| `FACE_DRIVER` | Tidak | Mesin verifikasi wajah presensi. `basic` (bawaan) hanya membandingkan warna piksel foto yang diperkecil, jadi **bukan pengenalan wajah sungguhan**: cahaya dan latar belakang berpengaruh sebesar wajah. `compreface` memakai CompreFace dan wajib untuk mode liveness |
| `COMPREFACE_URL`, `COMPREFACE_VERIFICATION_KEY`, `COMPREFACE_DETECTION_KEY` | Untuk CompreFace | Alamat CompreFace (misalnya `http://compreface:8000`) dan API key layanan "Verification" (cocokkan wajah) serta "Detection" (arah kepala untuk liveness) dari dashboard CompreFace. Opsional: `COMPREFACE_TIMEOUT` (15 detik), `COMPREFACE_DET_PROB_THRESHOLD` (0.8) |
| `LIVENESS_TTL_SECONDS` | Tidak | Masa berlaku satu tantangan liveness (gerak kepala), bawaan 180 detik |
| `ONESIGNAL_APP_ID`, `ONESIGNAL_WEB_APP_ID`, `ONESIGNAL_REST_API_KEY` | Untuk push | Push ke aplikasi mobile dan browser panel lewat OneSignal. Tanpa `ONESIGNAL_REST_API_KEY` tidak ada push yang dikirim. `ONESIGNAL_WEB_APP_ID` yang kosong berarti panel memakai App ID yang sama. Web push hanya jalan di HTTPS atau localhost, dan Site URL di dashboard OneSignal harus sama persis dengan alamat panel. `.env.example` mengisi App ID production; di lokal dan staging ganti dengan aplikasi OneSignal sendiri atau kosongkan, karena push menarget ID user dan ID itu bisa sama antar-environment |
| `GOOGLE_MAPS_API_KEY` | Tidak | Google Maps untuk pemilih titik Lokasi Absensi dan Badan Usaha; kosong berarti OpenStreetMap. Key yang diisi dari halaman Pengaturan Sistem didahulukan dari nilai `.env`. Key ini terlihat di browser, jadi batasi di Google Cloud Console ke alamat panel dan ke Maps JavaScript API, Places API (New), dan Geocoding API |
| `CESA_WASTE_URL`, `CESA_WASTE_BRANDS` | Tidak | Tautan laporan waste CESA di menu panel dan daftar brand yang kru-nya mendapat tautan itu. Tidak tercantum di `.env.example`; bawaannya `https://cesa.completeselular.com/waste` dan `JCHICKEN,MOMOYO,LUUCA` |

[CompreFace](https://github.com/exadel-inc/CompreFace) berjalan sebagai layanan Docker terpisah yang di-host sendiri, tidak lewat paket composer. Pasang dengan `docker compose` dari repositorinya, buat satu layanan Verification dan satu layanan Detection di dashboard-nya, lalu isi kuncinya di `.env`. Selama `FACE_DRIVER=basic`, panel menandai mode "Foto + Wajah" sebagai tidak akurat dan mode liveness tidak bisa dipilih. Bila CompreFace tidak bisa dihubungi, check-in di mode wajah dan liveness ditolak dengan 503 sampai layanannya kembali.

## Menjalankan aplikasi

1. Build aset frontend.

   ```bash
   npm run build
   ```

2. Jalankan server, Horizon, log, dan Vite sekaligus.

   ```bash
   composer run dev
   ```

Panel admin ada di `/admin`. Import dan ekspor CSV atau Excel berjalan di antrean Redis yang diproses Horizon. Perintah `composer run dev` sudah menjalankan Horizon. Perintah ini memanggil `php artisan dev`, yang butuh Node.js 22.13+ di macOS dan Linux (`@laravel/multiplex`) dan Node.js 22+ di Windows (`concurrently`).

Dengan `php artisan serve` bawaan, alamatnya:

- Panel admin: `http://127.0.0.1:8000/admin`
- REST API v1: `http://127.0.0.1:8000/api/v1`
- Health check: `http://127.0.0.1:8000/up`
- Horizon: `http://127.0.0.1:8000/horizon`
- Log Viewer: `http://127.0.0.1:8000/log-viewer`

`composer run setup` menjalankan `composer install`, menyalin `.env` bila belum ada, `key:generate`, `migrate --force`, `npm install`, dan `npm run build` dalam satu perintah.

Scheduler tidak wajib untuk membuka panel. Saat mengerjakan pengingat atau tugas terjadwal lain, jalankan di terminal terpisah:

```bash
php artisan schedule:work
```

### Di server

Repositori ini tidak punya skrip deploy. Langkah yang dicatat `php artisan foundation:audit` untuk setiap deploy, setelah kode dan dependency diperbarui:

```bash
php artisan migrate --force
php artisan permissions:sync-super-role
php artisan optimize
php artisan horizon:terminate
```

Horizon dijalankan lewat Supervisor dan scheduler lewat cron; lihat [Horizon dan Log Viewer](#horizon-dan-log-viewer) dan [Scheduler](#scheduler).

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

> [!WARNING]
> Dua opsi mengubah data dan tidak punya langkah balik: `employees:import-talenta --deactivate-missing` menonaktifkan karyawan aktif yang tidak ada di file, dan `permissions:prune-stale --force` menghapus baris permission. Jalankan dulu dengan `--dry-run` (import Talenta) atau tanpa `--force` (prune), lalu baca hasilnya.

### Scheduler

Cron di server memanggil scheduler tiap menit, misalnya:

```cron
* * * * * cd /path/ke/ontime-web && php artisan schedule:run >> /dev/null 2>&1
```

Scheduler menyimpan snapshot metrik Horizon dan mengirim pengingat presensi setiap lima menit, lalu menjalankan tugas harian. Jadwalnya ada di `routes/console.php` dan jamnya mengikuti zona waktu aplikasi:

| Jadwal | Perintah | Tugas |
|---|---|---|
| Tiap lima menit | `horizon:snapshot` | Menyimpan snapshot metrik Horizon |
| Tiap lima menit | `attendance:send-reminders` | Mengirim pengingat presensi |
| 00:00 | `sanctum:prune-idle` | Menghapus token API yang menganggur |
| 00:05 | `shift-swaps:expire` | Menutup tukar shift yang lewat tanggal |
| 00:15 | `workers:close-expired-contracts` | Mengakhiri kontrak freelancer dan magang yang habis |
| 00:20 | `employees:apply-resignations` | Menonaktifkan karyawan yang resign-nya sudah berlaku |
| 08:00 | `approvals:remind-stalled` | Mengingatkan penyetuju |

## Dokumentasi

| Dokumen | Isi |
|---|---|
| [AKSES.md](AKSES.md) | Role, Akses Data, dan alur persetujuan. |
| [API.md](API.md) | REST API v1 dan halaman mobile per role. |
| [UAT.md](UAT.md) | Skenario uji penerimaan. |
| [QA-STAGING.md](QA-STAGING.md) | Rencana QA staging untuk web, Android, dan iOS. |
| [QA-FREELANCE-PIC.md](QA-FREELANCE-PIC.md) | Catatan QA alur PIC, freelance, absensi, lembur, dan laporan gaji. |
| [AGENTS.md](AGENTS.md), [CLAUDE.md](CLAUDE.md) | Panduan untuk AI agent, dibuat oleh Laravel Boost. |

## Workflow development

Konvensi branch (sama seperti dnd-web, gais-web, helpdesk-web, dan lms-web):

- `staging`: branch integrasi. Semua perubahan masuk ke sini dulu dan diuji di staging.
- `main`: branch release untuk production. `main` diproteksi: tidak menerima push langsung, dan hanya menerima pull request **dari `staging`** (check GitHub Actions `PR dari staging` di [`.github/workflows/pr-to-main.yml`](.github/workflows/pr-to-main.yml) wajib hijau, berlaku juga untuk admin). Tidak ada perubahan yang masuk `main` tanpa lewat staging dulu.
- Branch pekerjaan: buat dari `staging` dengan pola `feat/<scope>`, `fix/<scope>`, atau `docs/<scope>` (riwayat repositori ini juga memakai `chore/` dan `qa/`); PR ke `staging`, bukan ke `main`.

Alurnya: branch pekerjaan → PR ke `staging` → uji di staging → PR `staging` → `main`.

Test, Pint, dan build dijalankan manual sebelum merge.

### Memulai pekerjaan

```bash
git switch staging
git pull --ff-only origin staging
git switch -c feat/<nama-fitur>
```

### Lokasi perubahan berdasarkan jenis fitur

| Kebutuhan | Lokasi umum |
|---|---|
| Tambah atau ubah tabel | `database/migrations` dan `app/Models` |
| Menu, form, atau tabel panel | `app/Filament/Resources`, `app/Filament/Pages`, dan `app/Filament/Widgets` |
| Endpoint API mobile | `routes/api.php`, `app/Http/Controllers/Api/V1`, `app/Http/Requests/Api/V1`, dan `app/Http/Resources/Api/V1` |
| Aturan presensi (GPS, selfie, wajah, liveness) | `app/Services/AttendanceCheckService.php`, `CompanyPolicyService.php`, `GeofenceService.php`, `LivenessService.php`, dan `app/Services/Face` |
| Jadwal dan shift | `app/Services/WorkScheduleService.php`, `SessionResolver.php`, `ShiftAssignmentService.php`, dan `ShiftSwapService.php` |
| Alur persetujuan | `app/Services/ApprovalFlowService.php` |
| Permission dan bawaan role | `app/Support/RolePermissions.php` dan `config/filament-shield.php` |
| Jangkauan data (Klien dan Akses Data) | `app/Services/DataAccessService.php` |
| Notifikasi dan push | `app/Notifications` dan `app/Services/AttendanceReminderService.php` |
| Perintah dan jadwal | `app/Console/Commands` dan `routes/console.php` |
| Integrasi (WhatsApp, OneSignal, CompreFace, Core) | `config/services.php`, `config/core.php`, dan `app/Services` |
| Verifikasi | `tests/Feature` atau `tests/Unit` |
| Aplikasi mobile | `mobile/` |

### Aturan implementasi

Aturan berikut berasal dari [AGENTS.md](AGENTS.md), skill Laravel Boost di `.claude/skills`, dan kode repositori ini:

- Ikuti konvensi kode dan struktur direktori yang sudah ada. Jangan menambah folder dasar baru atau mengubah dependency tanpa persetujuan.
- Buat berkas baru lewat `php artisan make:...` dengan `--no-interaction`, dan komponen Filament lewat perintah artisan Filament.
- Endpoint API memakai Eloquent API Resource dan versi API, mengikuti yang sudah ada di `/api/v1`.
- Di PHP: selalu pakai kurung kurawal untuk struktur kontrol, constructor property promotion, tipe parameter dan tipe kembalian eksplisit, serta kunci enum TitleCase.
- Menu dan aksi diperiksa lewat permission, dan jangkauan datanya lewat `DataAccessService`. Policy resource tidak dibuat otomatis (`config/filament-shield.php`), dan permission baru didaftarkan di `RolePermissions`; `ShieldPermissionCatalogTest` menjaga daftar itu sama dengan katalog halaman Roles.
- Aturan check in dan check out hanya ada di `AttendanceCheckService`, yang dipakai bersama panel dan API.
- Setelah mengubah berkas PHP, rapikan dengan `vendor/bin/pint --dirty`.
- Test ditulis sebagai kelas PHPUnit, bukan Pest, dan memakai factory model. Jangan menghapus test tanpa persetujuan.

### Definition of Done

Sebelum merge, pastikan:

- Perubahan perilaku punya test, dan test yang terkait lulus lewat `php artisan test --compact --filter=...`.
- `vendor/bin/pint --dirty` sudah dijalankan.
- `npm run build` berhasil bila tema atau tampilan panel berubah.
- `npm run typecheck` dan `npm run lint` lulus bila folder `mobile/` berubah.
- `php artisan permissions:sync-super-role` masuk langkah deploy bila perubahan menambah permission.
- Tidak ada `.env` atau kredensial di commit.

## Testing dan quality check

`phpunit.xml` mengunci test ke SQLite in-memory (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`), `CACHE_STORE=array`, `SESSION_DRIVER=array`, `QUEUE_CONNECTION=sync`, dan `MAIL_MAILER=array`. `WAG_TOKEN` dan `WAG_API_KEY` dikosongkan paksa supaya test tidak pernah mengirim pesan WhatsApp sungguhan, dan `memory_limit` dinaikkan ke 512M karena suite penuh butuh lebih dari 128M bawaan PHP.

```bash
php artisan test --compact
```

Test memakai SQLite in-memory, jadi tidak menyentuh database lokal. Karena itu extension `pdo_sqlite` tetap dibutuhkan walaupun database development memakai MySQL.

Menjalankan sebagian test:

```bash
php artisan test --compact --filter=NamaTest
php artisan test --compact tests/Feature/NamaTest.php
```

`composer test` menjalankan `php artisan config:clear` lalu `php artisan test`. Suite ada di `tests/Unit` dan `tests/Feature`, termasuk subfolder `Chaos`, `Daily`, dan `QaProbe`.

Quality check backend dan panel:

```bash
vendor/bin/pint --dirty
vendor/bin/pint --test
npm run build
```

`vendor/bin/pint --dirty` merapikan berkas PHP yang berubah; `vendor/bin/pint --test` hanya memeriksa tanpa mengubah berkas.

Quality check aplikasi mobile, dari folder `mobile/`:

```bash
npm run typecheck
npm run lint
npm test
```

Ketiganya menjalankan `tsc --noEmit`, `expo lint`, dan `jest`.

## Batasan dan technical debt

Daftar ini adalah batas perilaku aktual, bukan fitur yang dijanjikan:

1. **`FACE_DRIVER=basic` bukan pengenalan wajah.** Driver bawaan hanya membandingkan warna piksel foto yang diperkecil. Selama dipakai, mode "Foto + Wajah" ditandai tidak akurat dan mode liveness tidak bisa dipilih.
2. **Mode wajah dan liveness bergantung pada CompreFace yang di-host terpisah.** Bila CompreFace tidak bisa dihubungi, check-in di kedua mode ditolak dengan 503 sampai layanannya kembali; tidak ada jalur cadangan otomatis.
3. **Alamat API aplikasi mobile ditanam saat bundle dibuat.** Alamat itu tidak bisa diganti dari dalam aplikasi; mengganti server berarti membuat bundle baru.
4. **Kamera tidak tersedia di simulator.** Alur selfie hanya bisa dicoba di perangkat fisik.
5. **Tidak ada CI maupun skrip deploy backend di repositori.** Satu-satunya workflow GitHub hanya memeriksa branch sumber pull request ke `main`; test, Pint, build, dan langkah deploy dijalankan manual.
6. **Antrean bergantung pada Redis dan Horizon.** Tanpa Horizon yang berjalan, import, ekspor, dan push tidak diproses. Horizon juga tidak menjalankan worker untuk `APP_ENV` selain `production`, `staging`, dan `local`.
7. **Push hanya lewat OneSignal.** Tanpa `ONESIGNAL_REST_API_KEY` tidak ada push yang dikirim; notifikasi di panel tetap berjalan. Endpoint `/api/v1/devices` dan tabel `device_tokens` (token push Expo) masih ada, tetapi pengiriman push tidak memakainya.
8. **Sisa mekanisme lama masih ada di kode.** Tabel `approvers`, model `Approver`, dan `ApproverResource` (tertutup untuk semua akun) disimpan sebagai riwayat. `app/Services/Core/CoreAuthService.php` masih memuat method login dan OTP Core yang tidak dipanggil lagi sejak login SSO dihapus.
9. **`AKSES.md` dan `API.md` tertinggal dari kode di beberapa bagian.** `API.md` belum memuat `/shift-swaps`, `/team/*`, `/auth/magic-link/*`, dan `/attendance/cover-options`; masih menjelaskan push lewat Expo; masih menulis bahwa izin seperti `Create:LeaveRequest` tidak diperiksa API, padahal `routes/api.php` memeriksanya; dan masih menyebut pengaturan base URL di halaman Profil aplikasi. `AKSES.md` masih menyebut login SSO, dan tabel role-nya belum memuat Koordinator. Bila dokumen berbeda dengan kode, kode yang berlaku.
10. **Variabel Core tidak ada di `.env.example`.** `CORE_BASE_URL`, `CORE_SYSTEM_CODE`, dan `CORE_SERVICE_TOKEN` hanya dibaca `config/core.php`, dan bawaan `CORE_SYSTEM_CODE` di sana adalah `shelf`.
11. **Webhook karyawan hanya memperbarui.** Aksi `created` atau `updated` untuk karyawan yang belum ada hanya dicatat di log; karyawan baru tidak dibuat dari webhook.
12. **Test hanya berjalan di SQLite in-memory.** Perilaku yang khas MySQL tidak ikut teruji oleh `php artisan test`.

## Troubleshooting

### Vite manifest not found

Panel memuat tema dan skrip Mekaya lewat Vite, sedangkan `public/build` tidak ikut di-commit. Build asetnya, atau jalankan Vite lewat `npm run dev` atau `composer run dev`:

```bash
npm install
npm run build
```

Jalankan `composer install` lebih dulu: `vite.config.js` ikut mem-bundle `vendor/kungfufafa/mekaya-theme/resources/js/mekaya.js`.

### Tombol login WhatsApp atau Email tidak muncul

- **WhatsApp** muncul bila `WAG_URL` dan `WAG_TOKEN` terisi. `WAG_URL` sudah punya nilai bawaan, jadi biasanya `WAG_TOKEN` yang masih kosong.
- **Email** muncul bila mailer yang dipakai bukan `log` atau `array` dan `MAIL_FROM_ADDRESS` terisi. `.env.example` memakai `MAIL_MAILER=log`.

Bila nilainya sudah benar tetapi tombol tetap tidak muncul, lihat [Perubahan `.env` atau config tidak terbaca](#perubahan-env-atau-config-tidak-terbaca).

### Akun ditolak masuk

Akun hanya bisa masuk bila aktif, Klien-nya aktif, dan punya minimal satu role. Untuk login WhatsApp, nomornya harus tercatat di akun atau data pekerjanya, dan hanya pada satu akun yang masih bisa masuk.

### Horizon tidak memproses job

1. Pastikan Redis berjalan, extension PHP `redis` terpasang, dan `QUEUE_CONNECTION=redis`.
2. Pastikan `php artisan horizon` berjalan. `composer run dev` sudah menjalankannya; di server Horizon dijaga Supervisor.
3. Periksa `APP_ENV`. `config/horizon.php` hanya punya blok `production`, `staging`, dan `local`; untuk nilai lain Horizon tidak menjalankan worker.
4. Setelah deploy, jalankan `php artisan horizon:terminate` supaya worker memuat kode baru.
5. Job yang gagal terlihat di `/horizon`.

### Perubahan `.env` atau config tidak terbaca

`php artisan optimize` (salah satu langkah deploy) menyimpan config ke cache, dan worker Horizon memegang config lama sampai dimulai ulang. Di lokal:

```bash
php artisan config:clear
```

Di server, bangun ulang cache lalu mulai ulang worker:

```bash
php artisan optimize
php artisan horizon:terminate
```

`php artisan optimize:clear` juga menjalankan `cache:clear`. Dengan `CACHE_STORE=database`, tantangan liveness yang sedang berjalan ikut hilang.

### Check in ditolak dengan 503

Terjadi di mode wajah dan liveness saat layanan wajah tidak bisa dipakai:

- CompreFace tidak bisa dihubungi atau membalas error. Periksa layanannya dan `COMPREFACE_URL`; log aplikasi mencatat `CompreFace unreachable` atau `CompreFace request failed`.
- `FACE_DRIVER=compreface` tetapi `COMPREFACE_URL`, `COMPREFACE_VERIFICATION_KEY`, atau `COMPREFACE_DETECTION_KEY` kosong, atau kuncinya ditolak CompreFace.
- Badan usaha memakai mode liveness tetapi server memakai `FACE_DRIVER=basic`, yang tidak bisa membaca arah kepala.

Presensi tidak tercatat selama 503; pekerja bisa mengulang setelah layanannya kembali.

### Mode liveness tidak bisa dipilih di kebijakan absensi

Liveness butuh `FACE_DRIVER=compreface`. Dengan `basic`, panel dan API menolak pilihan itu dengan pesan "Liveness butuh CompreFace (FACE_DRIVER=compreface)."

### Push notifikasi tidak terkirim

1. Isi `ONESIGNAL_APP_ID` dan `ONESIGNAL_REST_API_KEY`. Bila salah satunya kosong, push tidak dikirim sama sekali.
2. Pastikan Horizon berjalan: push diantrekan di antrean `notifications`.
3. Baris `OneSignal push not delivered` di log aplikasi berarti OneSignal tidak menemukan perangkat yang berlangganan untuk user itu.
4. Web push di panel hanya jalan di HTTPS atau localhost, dan Site URL di dashboard OneSignal harus sama persis dengan alamat panel.

### Aplikasi mobile menolak terhubung

Build selain produksi tanpa `EXPO_PUBLIC_API_URL` menolak terhubung dan menampilkan pesannya di layar login. Isi alamat API di `mobile/.env`, lalu buat ulang bundle, karena alamat itu ditanam saat bundle dibuat.

### Sesi aplikasi mobile berakhir sendiri

Token API berhenti berlaku bila tidak dipakai lebih lama dari `SANCTUM_IDLE_EXPIRATION` (bawaan 90 hari), bila akun atau Klien-nya dinonaktifkan, atau bila password akun diganti: password baru mencabut semua token akun itu.

### Webhook karyawan ditolak

- **503** berarti `CORE_WEBHOOK_SECRET` kosong.
- **401** berarti header `X-Signature` kosong atau tidak cocok. Nilainya harus HMAC-SHA256 (hex) dari body mentah dengan `CORE_WEBHOOK_SECRET` sebagai kunci.

### Horizon atau Log Viewer membalas 403

Keduanya hanya terbuka untuk Superadmin yang akunnya aktif, dan Horizon juga butuh permission `View:Horizon`. Akun lain ditolak walau diberi permission-nya; lihat [Horizon dan Log Viewer](#horizon-dan-log-viewer).

### Tautan atau aset masih `http` di belakang proxy

Isi `TRUSTED_PROXIES` dengan `*` atau IP proxy supaya header proxy dipercaya, dan pakai `APP_URL` yang diawali `https://`.
