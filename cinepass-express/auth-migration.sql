USE cinepass_db;

-- 1. Tabel pengaturan kode akses (menyimpan kode default Student: 11111)
CREATE TABLE IF NOT EXISTS m_pengaturan_akses (
    kunci VARCHAR(50) PRIMARY KEY,
    nilai VARCHAR(100) NOT NULL,
    keterangan VARCHAR(255) NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

INSERT INTO m_pengaturan_akses (kunci, nilai, keterangan)
VALUES ('kode_student', '11111', 'Kode verifikasi default 5 digit untuk login Peserta Didik')
ON DUPLICATE KEY UPDATE keterangan = VALUES(keterangan);

-- 2. Tabel session login asli (server-side)
CREATE TABLE IF NOT EXISTS t_sessions (
    token CHAR(64) PRIMARY KEY,
    user_id INT NULL,
    role ENUM('student','alumni','toolman') NOT NULL,
    nama VARCHAR(150) NULL,
    email VARCHAR(150) NULL,
    kartu_identitas LONGTEXT NULL COMMENT 'Foto Kartu Pelajar/Buku Saku khusus session Alumni',
    expired_at DATETIME NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
    INDEX idx_session_exp (expired_at)
) ENGINE=InnoDB;
