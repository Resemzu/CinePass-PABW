-- Additive migration for CinePass local schema; no existing tables or rows are dropped.
CREATE TABLE IF NOT EXISTS t_otp_verifikasi (
  id_otp BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email VARCHAR(150) NOT NULL,
  kode_otp CHAR(6) NOT NULL,
  expired_at DATETIME NOT NULL,
  is_used TINYINT(1) NOT NULL DEFAULT 0,
  dibuat_pada TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id_otp),
  KEY idx_otp_email_expiry (email, expired_at),
  KEY idx_otp_lookup (email, kode_otp, is_used)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
