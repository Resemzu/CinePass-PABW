CREATE DATABASE IF NOT EXISTS cinepass_db
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE cinepass_db;

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS t_tagihan;
DROP TABLE IF EXISTS t_jadwal;
DROP TABLE IF EXISTS t_pengajuan_detail;
DROP TABLE IF EXISTS t_pengajuan;
DROP TABLE IF EXISTS t_otp_verifikasi;
DROP TABLE IF EXISTS keranjang_pinjam_detail;
DROP TABLE IF EXISTS keranjang_pinjam;
DROP TABLE IF EXISTS m_paket_alat;
DROP TABLE IF EXISTS m_alat_pendukung;
DROP TABLE IF EXISTS m_alat;
DROP TABLE IF EXISTS m_kategori;
DROP TABLE IF EXISTS users;
SET FOREIGN_KEY_CHECKS = 1;

-- 1. Master Pengguna
CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nama_lengkap VARCHAR(150) NOT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('student','alumni','toolman','pemilik_jasa') NOT NULL DEFAULT 'student',
    no_identitas VARCHAR(50) NULL,
    kelas_angkatan VARCHAR(100) NULL,
    no_telepon VARCHAR(30) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 2. Master Kategori (otomatis bertambah jika Toolman mengetik kategori baru)
CREATE TABLE m_kategori (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nama_kategori VARCHAR(100) NOT NULL UNIQUE,
    slug VARCHAR(120) NOT NULL UNIQUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- 3. Master Alat Produksi
CREATE TABLE m_alat (
    id INT AUTO_INCREMENT PRIMARY KEY,
    kode_alat VARCHAR(30) NOT NULL UNIQUE,
    kategori_id INT NOT NULL,
    nama_alat VARCHAR(150) NOT NULL,
    kondisi ENUM('Baru','Sangat Baik','Baik','Perlu Servis','Rusak') NOT NULL DEFAULT 'Baik',
    harga_sewa INT NOT NULL DEFAULT 0,
    stok INT NOT NULL DEFAULT 1,
    deskripsi TEXT NULL,
    gambar LONGTEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (kategori_id) REFERENCES m_kategori(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- 4. Relasi Alat Pendukung
CREATE TABLE m_alat_pendukung (
    id INT AUTO_INCREMENT PRIMARY KEY,
    alat_id INT NOT NULL,
    nama_pendukung VARCHAR(150) NOT NULL,
    FOREIGN KEY (alat_id) REFERENCES m_alat(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 5. Relasi Paket Alat
CREATE TABLE m_paket_alat (
    id INT AUTO_INCREMENT PRIMARY KEY,
    alat_id INT NOT NULL,
    nama_paket VARCHAR(150) NOT NULL,
    FOREIGN KEY (alat_id) REFERENCES m_alat(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 6. Keranjang Peminjaman Sementara (bagian skema penuh CinePass)
CREATE TABLE keranjang_pinjam (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    session_token VARCHAR(120) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE keranjang_pinjam_detail (
    id INT AUTO_INCREMENT PRIMARY KEY,
    keranjang_id INT NOT NULL,
    alat_id INT NOT NULL,
    jumlah INT NOT NULL DEFAULT 1,
    tgl_ambil DATETIME NULL,
    tgl_kembali DATETIME NULL,
    FOREIGN KEY (keranjang_id) REFERENCES keranjang_pinjam(id) ON DELETE CASCADE,
    FOREIGN KEY (alat_id) REFERENCES m_alat(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 7. Tabel Verifikasi OTP Email
CREATE TABLE t_otp_verifikasi (
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(150) NOT NULL,
    kode_otp VARCHAR(10) NOT NULL,
    expired_at DATETIME NOT NULL,
    is_used TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_otp_email (email)
) ENGINE=InnoDB;

-- 8. Transaksi Pengajuan Peminjaman / Penyewaan Alat
CREATE TABLE t_pengajuan (
    id INT AUTO_INCREMENT PRIMARY KEY,
    kode_ajuan VARCHAR(20) NOT NULL UNIQUE,
    user_id INT NULL,
    nama VARCHAR(150) NOT NULL,
    kelas VARCHAR(100) NOT NULL,
    email VARCHAR(150) NOT NULL,
    role ENUM('Student','Alumni') NOT NULL DEFAULT 'Student',
    alasan_peminjaman TEXT NOT NULL,
    status ENUM('Diajukan','Approved','Terambil','Selesai','Decline') NOT NULL DEFAULT 'Diajukan',
    status_pengembalian ENUM('Belum Diambil','Masih Pakai','Diminta Kembali','Selesai','Bermasalah') NOT NULL DEFAULT 'Belum Diambil',
    alasan_decline TEXT NULL,
    total_harga INT NOT NULL DEFAULT 0,
    bukti_pembayaran LONGTEXT NULL COMMENT 'Wajib NULL untuk Student, berisi gambar bukti transfer hanya untuk Alumni',
    email_verified TINYINT(1) NOT NULL DEFAULT 0,
    tgl_minta_kembali DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_pengajuan_status (status),
    INDEX idx_pengajuan_kode (kode_ajuan)
) ENGINE=InnoDB;

-- 9. Detail Item per Pengajuan (mendukung status kembali & laporan kerusakan per alat)
CREATE TABLE t_pengajuan_detail (
    id INT AUTO_INCREMENT PRIMARY KEY,
    pengajuan_id INT NOT NULL,
    alat_id INT NOT NULL,
    jumlah INT NOT NULL DEFAULT 1,
    harga_satuan INT NOT NULL DEFAULT 0,
    tgl_ambil DATETIME NOT NULL,
    tgl_kembali DATETIME NOT NULL,
    status_item ENUM('dipinjam','dikembalikan','harus_dikembalikan','bermasalah') NOT NULL DEFAULT 'dipinjam',
    tgl_dikembalikan DATETIME NULL,
    is_rusak TINYINT(1) NOT NULL DEFAULT 0,
    keterangan_kerusakan TEXT NULL,
    foto_kerusakan LONGTEXT NULL,
    FOREIGN KEY (pengajuan_id) REFERENCES t_pengajuan(id) ON DELETE CASCADE,
    FOREIGN KEY (alat_id) REFERENCES m_alat(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- 10. Jadwal Penggunaan Alat & Materi Pengajaran (cegah double booking)
CREATE TABLE t_jadwal (
    id INT AUTO_INCREMENT PRIMARY KEY,
    pengajuan_id INT NULL,
    alat_id INT NOT NULL,
    jenis_jadwal ENUM('sewa_alat','materi_pengajaran') NOT NULL DEFAULT 'sewa_alat',
    keterangan VARCHAR(200) NULL,
    waktu_mulai DATETIME NOT NULL,
    waktu_selesai DATETIME NOT NULL,
    jumlah_unit INT NOT NULL DEFAULT 1,
    status_jadwal ENUM('aktif','selesai','batal') NOT NULL DEFAULT 'aktif',
    FOREIGN KEY (pengajuan_id) REFERENCES t_pengajuan(id) ON DELETE CASCADE,
    FOREIGN KEY (alat_id) REFERENCES m_alat(id) ON DELETE CASCADE,
    INDEX idx_jadwal_waktu (alat_id, waktu_mulai, waktu_selesai)
) ENGINE=InnoDB;

-- 11. Tagihan Sewa Alumni (batas waktu 24 jam)
CREATE TABLE t_tagihan (
    id INT AUTO_INCREMENT PRIMARY KEY,
    pengajuan_id INT NOT NULL UNIQUE,
    nominal_tagihan INT NOT NULL,
    waktu_terbit DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    batas_waktu_24jam DATETIME NOT NULL,
    status_tagihan ENUM('Menunggu Pembayaran','Menunggu Verifikasi','Lunas','Kedaluwarsa') NOT NULL DEFAULT 'Menunggu Pembayaran',
    bukti_transfer LONGTEXT NULL,
    verified_by INT NULL,
    FOREIGN KEY (pengajuan_id) REFERENCES t_pengajuan(id) ON DELETE CASCADE,
    FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- =========================================================
-- DATA SEED REPRESENTATIF CINEPASS
-- =========================================================
INSERT INTO users (nama_lengkap, email, password_hash, role, no_identitas, kelas_angkatan, no_telepon) VALUES
('Reihan Muhammad Ikhlas', 'reihan@student.sch.id', 'hashed_demo_pass', 'student', '2500101', '11 BP 1 (2025)', '081234567801'),
('Bara Pratama', 'bara@student.sch.id', 'hashed_demo_pass', 'student', '2500102', '11 BP 1 (2025)', '081234567802'),
('Andira Wijaya', 'andira@student.sch.id', 'hashed_demo_pass', 'student', '2500103', '11 BP 2 (2025)', '081234567803'),
('Fajar Putra', 'fajar@alumni.sch.id', 'hashed_demo_pass', 'alumni', '2300011', 'XI-2 (2023)', '081234567811'),
('Raka Pratama', 'raka@alumni.sch.id', 'hashed_demo_pass', 'alumni', '2200015', 'XII-1 (2022)', '081234567815'),
('Staf Toolman TeFa', 'toolman@cinepass.sch.id', 'hashed_demo_pass', 'toolman', 'NIP-198801', 'TeFa Perfilman', '081200000000');

INSERT INTO m_kategori (nama_kategori, slug) VALUES
('Kamera', 'kamera'),
('Lensa', 'lensa'),
('Tripod/Gimbal', 'tripod-gimbal'),
('Lighting', 'lighting'),
('Aksesoris Kamera', 'aksesoris-kamera'),
('Drone', 'drone');

INSERT INTO m_alat (kode_alat, kategori_id, nama_alat, kondisi, harga_sewa, stok, deskripsi, gambar) VALUES
('ALT-001', 1, 'Lumix DC-S9', 'Baru', 150000, 1, 'Kamera mirrorless full-frame ringkas dengan sensor 24.2MP untuk produksi film pendek, konten vertikal, dan dokumentasi lapangan.', 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 220 150"><rect width="220" height="150" fill="white"/><rect x="42" y="42" width="136" height="78" rx="10" fill="dimgray" stroke="black" stroke-width="3"/><rect x="64" y="28" width="46" height="16" rx="4" fill="black"/><circle cx="112" cy="82" r="32" fill="black" stroke="gainsboro" stroke-width="4"/><circle cx="112" cy="82" r="20" fill="darkslategray"/><circle cx="105" cy="75" r="5" fill="lightgray"/><circle cx="158" cy="56" r="6" fill="silver"/></svg>'),
('ALT-002', 1, 'Sony Alpha A6400', 'Sangat Baik', 120000, 1, 'Kamera mirrorless APS-C dengan autofokus cepat real-time tracking, andal untuk liputan dan tugas sinematografi.', 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 220 150"><rect width="220" height="150" fill="white"/><rect x="38" y="44" width="144" height="76" rx="8" fill="black"/><rect x="82" y="26" width="54" height="20" rx="4" fill="black"/><circle cx="112" cy="84" r="30" fill="dimgray" stroke="silver" stroke-width="3"/><circle cx="112" cy="84" r="18" fill="black"/><circle cx="105" cy="77" r="4" fill="white"/></svg>'),
('ALT-003', 2, 'Lumix S 50mm f/1.8', 'Baik', 75000, 2, 'Lensa prime full-frame bukaan besar f/1.8 yang ringan dengan bokeh sinematik untuk wawancara dan close-up.', 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 220 150"><rect width="220" height="150" fill="white"/><rect x="66" y="34" width="88" height="84" rx="12" fill="black"/><rect x="62" y="54" width="96" height="22" fill="dimgray"/><ellipse cx="110" cy="36" rx="40" ry="8" fill="darkslategray" stroke="gray" stroke-width="2"/><ellipse cx="110" cy="116" rx="40" ry="7" fill="black"/></svg>'),
('ALT-004', 2, 'Sony FE 50mm', 'Baik', 70000, 1, 'Lensa prime standar untuk sistem E-mount, tajam untuk foto produk dan kebutuhan film pendek.', 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 220 150"><rect width="220" height="150" fill="white"/><rect x="70" y="38" width="80" height="78" rx="10" fill="darkslategray" stroke="black" stroke-width="3"/><rect x="66" y="58" width="88" height="20" fill="black"/><ellipse cx="110" cy="39" rx="36" ry="7" fill="dimgray"/></svg>'),
('ALT-005', 3, 'DJI RS 3', 'Sangat Baik', 110000, 1, 'Gimbal stabilizer 3-axis untuk kamera mirrorless dengan layar OLED sentuh dan penguncian axis otomatis.', 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 220 150"><rect width="220" height="150" fill="white"/><path d="M108 134 L108 82 L138 72 L138 42 L94 42 L94 64" fill="none" stroke="black" stroke-width="10" stroke-linecap="round" stroke-linejoin="round"/><rect x="98" y="88" width="20" height="46" rx="5" fill="dimgray"/><circle cx="138" cy="42" r="10" fill="black"/><circle cx="94" cy="42" r="8" fill="dimgray"/></svg>'),
('ALT-006', 3, 'Gitzo GT1545T Traveler', 'Baik', 80000, 2, 'Tripod travel karbon ringan dan kokoh untuk kamera full-frame maupun setup ringan lapangan.', 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 220 150"><rect width="220" height="150" fill="white"/><rect x="100" y="20" width="20" height="24" rx="3" fill="black"/><line x1="110" y1="42" x2="64" y2="132" stroke="black" stroke-width="6" stroke-linecap="round"/><line x1="110" y1="42" x2="110" y2="134" stroke="dimgray" stroke-width="6" stroke-linecap="round"/><line x1="110" y1="42" x2="156" y2="132" stroke="black" stroke-width="6" stroke-linecap="round"/></svg>'),
('ALT-007', 4, 'Zhiyun MOLUS B-Series', 'Baik', 100000, 1, 'Lampu COB studio ringkas berdaya tinggi dengan sistem pendingin aktif untuk pemotretan dan syuting indoor.', 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 220 150"><rect width="220" height="150" fill="white"/><polygon points="62,48 118,56 118,98 62,106" fill="gainsboro" stroke="black" stroke-width="3"/><rect x="118" y="54" width="52" height="46" rx="6" fill="dimgray" stroke="black" stroke-width="3"/><line x1="142" y1="100" x2="142" y2="136" stroke="black" stroke-width="6"/><circle cx="154" cy="77" r="10" fill="black"/></svg>'),
('ALT-008', 5, 'Lumix HA-BLH7 Battery', 'Baik', 25000, 3, 'Baterai cadangan original Panasonic untuk daya tahan tambahan saat sesi produksi panjang.', 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 220 150"><rect width="220" height="150" fill="white"/><rect x="64" y="42" width="92" height="68" rx="8" fill="black"/><rect x="76" y="56" width="68" height="40" rx="4" fill="dimgray"/><rect x="156" y="64" width="10" height="24" rx="2" fill="black"/></svg>'),
('ALT-009', 6, 'DJI Mini 4K', 'Baru', 250000, 1, 'Drone lipat ringan dengan perekaman 4K stabil untuk pengambilan aerial shot company profile dan dokumenter.', 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 220 150"><rect width="220" height="150" fill="white"/><ellipse cx="110" cy="78" rx="34" ry="18" fill="lightgray" stroke="black" stroke-width="3"/><line x1="84" y1="68" x2="48" y2="48" stroke="black" stroke-width="5"/><line x1="136" y1="68" x2="172" y2="48" stroke="black" stroke-width="5"/><line x1="84" y1="88" x2="48" y2="112" stroke="black" stroke-width="5"/><line x1="136" y1="88" x2="172" y2="112" stroke="black" stroke-width="5"/><line x1="28" y1="48" x2="68" y2="48" stroke="dimgray" stroke-width="4"/><line x1="152" y1="48" x2="192" y2="48" stroke="dimgray" stroke-width="4"/><circle cx="110" cy="84" r="7" fill="black"/></svg>');

INSERT INTO m_alat_pendukung (alat_id, nama_pendukung) VALUES
(1, 'Tripod Gitzo GT1545T'),
(1, 'DJI RS 3'),
(1, 'Lumix S 50mm f/1.8'),
(1, 'Lumix HA-BLH7 Battery'),
(2, 'Tripod Gitzo GT1545T'),
(2, 'DJI RS 3'),
(2, 'Sony FE 50mm'),
(2, 'Charger Sony BC-QZ1');

INSERT INTO m_paket_alat (alat_id, nama_paket) VALUES
(1, '1x Lumix HA-BLH7 Battery'),
(1, 'Panasonic 128GB SD Card'),
(2, 'Sony NP-FW50 Battery'),
(7, 'Kabel Power DC 2m'),
(9, 'RC-N1C Controller');

-- Pengajuan contoh: Student (bukti_pembayaran NULL), Alumni (dengan bukti_pembayaran), Terambil (Bara Pratama), Selesai, Decline
INSERT INTO t_pengajuan (kode_ajuan, user_id, nama, kelas, email, role, alasan_peminjaman, status, status_pengembalian, alasan_decline, total_harga, bukti_pembayaran, email_verified) VALUES
('23456789012', 1, 'Reihan Muhammad Ikhlas', '11 BP 1 (2025)', 'reihan@student.sch.id', 'Student',
 'Untuk keperluan tugas mapel perfilman yang mana tugasnya membuat sebuah film pendek berdurasi 5 menit.',
 'Diajukan', 'Belum Diambil', NULL, 0, NULL, 1),

('23456789014', 4, 'Fajar Putra', 'XI-2 (2023)', 'fajar@alumni.sch.id', 'Alumni',
 'Saya butuh kamera dan drone untuk proyek company profile PT Teknik di area pabrik. Saya bertanggung jawab penuh atas kondisi alat.',
 'Diajukan', 'Belum Diambil', NULL, 250000,
 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 360 440"><rect width="360" height="440" rx="14" fill="white" stroke="gainsboro" stroke-width="2"/><text x="180" y="48" font-family="monospace" font-size="18" font-weight="bold" text-anchor="middle" fill="black">TRANSFER BERHASIL</text><line x1="30" y1="68" x2="330" y2="68" stroke="silver" stroke-dasharray="5,5"/><text x="34" y="108" font-family="monospace" font-size="13" fill="dimgray">Tanggal</text><text x="326" y="108" font-family="monospace" font-size="13" text-anchor="end" fill="black">17 Des 2026, 09:42</text><text x="34" y="140" font-family="monospace" font-size="13" fill="dimgray">No. Referensi</text><text x="326" y="140" font-family="monospace" font-size="13" text-anchor="end" fill="black">CP-TRF-998241</text><text x="34" y="172" font-family="monospace" font-size="13" fill="dimgray">Pengirim</text><text x="326" y="172" font-family="monospace" font-size="13" text-anchor="end" fill="black">FAJAR PUTRA</text><text x="34" y="204" font-family="monospace" font-size="13" fill="dimgray">Tujuan</text><text x="326" y="204" font-family="monospace" font-size="13" text-anchor="end" fill="black">TEFA CINEPASS</text><text x="34" y="236" font-family="monospace" font-size="13" fill="dimgray">Layanan</text><text x="326" y="236" font-family="monospace" font-size="13" text-anchor="end" fill="black">Sewa DJI Mini 4K</text><line x1="30" y1="274" x2="330" y2="274" stroke="silver" stroke-dasharray="5,5"/><text x="34" y="318" font-family="monospace" font-size="15" font-weight="bold" fill="black">Total Bayar</text><text x="326" y="318" font-family="monospace" font-size="17" font-weight="bold" text-anchor="end" fill="black">Rp 250.000</text><rect x="85" y="358" width="190" height="42" rx="21" fill="black"/><text x="180" y="384" font-family="monospace" font-size="13" font-weight="bold" text-anchor="middle" fill="white">TERVERIFIKASI BANK</text></svg>',
 1),

('23456789020', 2, 'Bara Pratama', '11 BP 1 (2025)', 'bara@student.sch.id', 'Student',
 'Saya butuh stock video B-Roll untuk keperluan footage film yang bertema Bioskop Tua yang mana berasal dari tugas mapel perfilman. Pengambilan gambar di jalan raya menggunakan motor.',
 'Terambil', 'Masih Pakai', NULL, 0, NULL, 1),

('23456789030', 3, 'Andira Wijaya', '11 BP 2 (2025)', 'andira@student.sch.id', 'Student',
 'Dokumentasi acara pensi sekolah dan liputan wawancara panitia di aula utama.',
 'Selesai', 'Selesai', NULL, 0, NULL, 1),

('23456789040', 5, 'Raka Pratama', 'XII-1 (2022)', 'raka@alumni.sch.id', 'Alumni',
 'Penyewaan kamera untuk proyek komersial di luar kota selama akhir pekan.',
 'Decline', 'Belum Diambil', 'Jadwal berbenturan dengan jadwal materi praktik pengajaran kelas XI BP 1.', 120000,
 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 360 440"><rect width="360" height="440" rx="14" fill="white" stroke="gainsboro" stroke-width="2"/><text x="180" y="48" font-family="monospace" font-size="18" font-weight="bold" text-anchor="middle" fill="black">BUKTI TRANSFER</text><line x1="30" y1="68" x2="330" y2="68" stroke="silver" stroke-dasharray="5,5"/><text x="34" y="120" font-family="monospace" font-size="13" fill="dimgray">Pengirim</text><text x="326" y="120" font-family="monospace" font-size="13" text-anchor="end" fill="black">RAKA PRATAMA</text><text x="34" y="160" font-family="monospace" font-size="13" fill="dimgray">Item</text><text x="326" y="160" font-family="monospace" font-size="13" text-anchor="end" fill="black">Sony Alpha A6400</text><line x1="30" y1="240" x2="330" y2="240" stroke="silver" stroke-dasharray="5,5"/><text x="34" y="290" font-family="monospace" font-size="15" font-weight="bold" fill="black">Total Bayar</text><text x="326" y="290" font-family="monospace" font-size="17" font-weight="bold" text-anchor="end" fill="black">Rp 120.000</text></svg>',
 1);

-- Detail item pengajuan
INSERT INTO t_pengajuan_detail (pengajuan_id, alat_id, jumlah, harga_satuan, tgl_ambil, tgl_kembali, status_item, tgl_dikembalikan, is_rusak, keterangan_kerusakan, foto_kerusakan) VALUES
-- Reihan (Diajukan)
(1, 1, 1, 0, '2026-01-09 07:00:00', '2026-01-09 18:00:00', 'dipinjam', NULL, 0, NULL, NULL),
(1, 3, 1, 0, '2026-01-09 07:00:00', '2026-01-09 18:00:00', 'dipinjam', NULL, 0, NULL, NULL),
(1, 6, 1, 0, '2026-01-09 07:00:00', '2026-01-09 18:00:00', 'dipinjam', NULL, 0, NULL, NULL),
-- Fajar Alumni (Diajukan)
(2, 9, 1, 250000, '2026-01-12 08:00:00', '2026-01-12 18:00:00', 'dipinjam', NULL, 0, NULL, NULL),
-- Bara Pratama (Terambil - semua 3 kelompok persis seperti gambar referensi!)
(3, 5, 1, 0, '2026-01-29 07:00:00', '2026-01-29 18:00:00', 'dikembalikan', '2026-01-29 17:45:00', 1, 'Pengunci axis tilt terasa longgar dan muncul goresan kecil di bagian motor arm kanan akibat getaran saat syuting.', NULL),
(3, 6, 1, 0, '2026-01-29 07:00:00', '2026-01-29 18:00:00', 'dikembalikan', '2026-01-29 17:45:00', 0, NULL, NULL),
(3, 1, 1, 0, '2026-01-29 07:00:00', '2026-01-29 18:00:00', 'dipinjam', NULL, 0, NULL, NULL),
(3, 8, 1, 0, '2026-01-29 07:00:00', '2026-01-29 18:00:00', 'dipinjam', NULL, 0, NULL, NULL),
(3, 3, 1, 0, '2026-01-29 07:00:00', '2026-01-29 18:00:00', 'dipinjam', NULL, 0, NULL, NULL),
(3, 7, 1, 0, '2026-01-28 07:00:00', '2026-01-28 18:00:00', 'harus_dikembalikan', NULL, 0, NULL, NULL),
-- Andira Wijaya (History Selesai + contoh catatan kerusakan)
(4, 2, 1, 0, '2026-01-15 08:00:00', '2026-01-15 17:00:00', 'dikembalikan', '2026-01-15 16:50:00', 1, 'Terdapat baret halus pada layar LCD kamera dan tombol shutter sedikit keras saat ditekan.', NULL),
(4, 4, 1, 0, '2026-01-15 08:00:00', '2026-01-15 17:00:00', 'dikembalikan', '2026-01-15 16:50:00', 0, NULL, NULL),
-- Raka Pratama (History Decline)
(5, 2, 1, 120000, '2026-01-18 09:00:00', '2026-01-19 17:00:00', 'dipinjam', NULL, 0, NULL, NULL);

-- Jadwal aktif & materi pengajaran
INSERT INTO t_jadwal (pengajuan_id, alat_id, jenis_jadwal, keterangan, waktu_mulai, waktu_selesai, jumlah_unit, status_jadwal) VALUES
(1, 1, 'sewa_alat', 'Pengajuan Reihan Muhammad Ikhlas', '2026-01-09 07:00:00', '2026-01-09 18:00:00', 1, 'aktif'),
(3, 1, 'sewa_alat', 'Terambil Bara Pratama', '2026-01-29 07:00:00', '2026-01-29 18:00:00', 1, 'aktif'),
(3, 7, 'sewa_alat', 'Terambil Bara Pratama (terlambat)', '2026-01-28 07:00:00', '2026-01-28 18:00:00', 1, 'aktif'),
(NULL, 2, 'materi_pengajaran', 'Praktik Kelas XI BP 1', '2026-01-18 08:00:00', '2026-01-18 15:00:00', 1, 'aktif');

-- Tagihan 24 jam khusus Alumni
INSERT INTO t_tagihan (pengajuan_id, nominal_tagihan, waktu_terbit, batas_waktu_24jam, status_tagihan, bukti_transfer) VALUES
(2, 250000, NOW(), DATE_ADD(NOW(), INTERVAL 24 HOUR), 'Menunggu Verifikasi', NULL),
(5, 120000, NOW(), DATE_ADD(NOW(), INTERVAL 24 HOUR), 'Kedaluwarsa', NULL);
