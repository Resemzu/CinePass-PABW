USE cinepass_db;

-- ============================================================
-- FITUR PENGEMBALIAN (dengan foto kerusakan & catatan Toolman)
-- Tabel disesuaikan dengan skema base utama: alat_id merujuk m_alat(id).
-- ============================================================
CREATE TABLE IF NOT EXISTS pengembalian (
  id_pengembalian INT AUTO_INCREMENT PRIMARY KEY,
  alat_id INT NOT NULL,
  peminjam VARCHAR(150) NOT NULL,
  tanggal_kembali DATE NOT NULL,
  waktu_kembali TIME NOT NULL,
  kondisi VARCHAR(80) NOT NULL,
  laporan_kerusakan TEXT NULL,
  catatan_toolman TEXT NULL,
  foto_kerusakan LONGTEXT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (alat_id) REFERENCES m_alat(id) ON DELETE CASCADE,
  INDEX idx_pengembalian_alat (alat_id),
  INDEX idx_pengembalian_tanggal (tanggal_kembali)
) ENGINE=InnoDB;