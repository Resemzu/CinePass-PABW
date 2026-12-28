<?php
declare(strict_types=1);

/**
 * Konfigurasi database CinePass PHP (native, tanpa Composer).
 * Koneksi PDO/MySQLi ke database cinepass_db.
 */

const DB_HOST = 'localhost';
const DB_NAME = 'cinepass_db';
const DB_USER = 'root';
const DB_PASS = '';

/** @return PDO */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    // localhost pada beberapa lingkungan menunjuk ke socket MySQL yang tidak ada;
    // fallback ke 127.0.0.1 (TCP) bila koneksi socket gagal.
    $dsns = [
        'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
        'mysql:host=127.0.0.1;dbname=' . DB_NAME . ';charset=utf8mb4',
    ];

    $lastError = null;
    foreach ($dsns as $dsn) {
        try {
            return new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            $lastError = $e;
        }
    }

    throw $lastError ?? new PDOException('Koneksi database gagal.');
}

/** Kirim respons JSON lalu hentikan request. */
function json_response(mixed $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Kirim respons error JSON. */
function json_error(string $message, int $status = 500): void
{
    json_response(['error' => $message], $status);
}

/** Baca body JSON, atau $_POST untuk multipart/form-data. */
function request_body(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'multipart/form-data') !== false) {
        return $_POST;
    }

    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }

    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

/** Path request tanpa query string. */
function request_path(): string
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    return rtrim($path, '/') ?: '/';
}

/**
 * Pastikan akun Toolman default punya password_hash yang dapat dipassword_verify().
 * Database seed memakai placeholder "hashed_demo_pass", sehingga diganti saat pertama kali dipakai.
 */
function ensure_default_toolman(): void
{
    $pdo = db();
    $email = 'toolman@cinepass.sch.id';

    $stmt = $pdo->prepare(
        "SELECT id, password_hash FROM users WHERE LOWER(email) = ? AND role = 'toolman' LIMIT 1"
    );
    $stmt->execute([$email]);
    $row = $stmt->fetch();

    if ($row === false) {
        $stmt = $pdo->prepare(
            "INSERT INTO users (nama_lengkap, email, password_hash, role, no_identitas, kelas_angkatan)
             VALUES (?, ?, ?, 'toolman', ?, ?)"
        );
        $stmt->execute([
            'Staf Toolman TeFa',
            $email,
            password_hash('toolman123', PASSWORD_DEFAULT),
            'NIP-198801',
            'TeFa Perfilman',
        ]);
        return;
    }

    $hash = (string) $row['password_hash'];
    $info = password_get_info($hash);
    $isPhpHash = !empty($info['algo']) && $info['algo'] !== 0;
    if (!$isPhpHash || !password_verify('toolman123', $hash)) {
        $stmt = $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ?");
        $stmt->execute([password_hash('toolman123', PASSWORD_DEFAULT), $row['id']]);
    }
}
