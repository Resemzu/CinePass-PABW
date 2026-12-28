<?php
declare(strict_types=1);

/**
 * API autentikasi CinePass PHP.
 * Endpoint: POST /api/auth/student, /alumni, /toolman,
 *          GET /api/auth/me, POST /api/auth/logout,
 *          PUT /api/auth/kode-student (Toolman).
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../middleware/auth.php';

const SESSION_HOURS = 12;

/** Buat JWT + baris t_sessions + cookie HttpOnly cp_token. */
function issue_token(
    PDO $pdo,
    string $role,
    ?string $nama = null,
    ?string $email = null,
    ?int $userId = null,
    ?string $kartuIdentitas = null
): string {
    $jti = bin2hex(random_bytes(32));

    $stmt = $pdo->prepare(
        'INSERT INTO t_sessions (token, user_id, role, nama, email, kartu_identitas, expired_at)
         VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? HOUR))'
    );
    $stmt->execute([$jti, $userId, $role, $nama, $email, $kartuIdentitas, SESSION_HOURS]);

    $token = jwtEncode([
        'jti' => $jti,
        'user_id' => $userId,
        'role' => $role,
        'nama' => $nama,
        'email' => $email,
        'has_kartu' => $kartuIdentitas !== null,
    ]);

    setcookie(CP_TOKEN_COOKIE, $token, [
        'expires' => time() + (SESSION_HOURS * 3600),
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => false,
    ]);

    return $token;
}

/** Hapus cookie cp_token. */
function clear_session_cookie(): void
{
    setcookie(CP_TOKEN_COOKIE, '', [
        'expires' => time() - 3600,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => false,
    ]);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = request_path();
$session = attachSession();

try {
    ensure_default_toolman();

    if ($method === 'GET' && $path === '/api/auth/me') {
        if ($session === null) {
            json_response(['authenticated' => false], 401);
        }

        json_response([
            'authenticated' => true,
            'role' => $session['role'],
            'nama' => $session['nama'],
            'email' => $session['email'],
            'has_kartu' => $session['has_kartu'],
        ]);
    }

    if ($method === 'POST' && $path === '/api/auth/student') {
        $body = request_body();
        $code = trim((string) ($body['code'] ?? ''));

        if (!preg_match('/^\d{5}$/', $code)) {
            json_error('Kode verifikasi harus 5 digit angka.', 400);
        }

        $stmt = db()->prepare(
            "SELECT nilai FROM m_pengaturan_akses WHERE kunci = 'kode_student' LIMIT 1"
        );
        $stmt->execute();
        $row = $stmt->fetch();
        $validCode = $row !== false ? (string) $row['nilai'] : '11111';

        if (!hash_equals($validCode, $code)) {
            json_error('Kode verifikasi tidak valid. Hubungi Toolman.', 401);
        }

        $token = issue_token(db(), 'student', 'Peserta Didik', null, null);
        json_response([
            'message' => 'Login Student berhasil',
            'role' => 'student',
            'token' => $token,
            'redirect' => '/index.html',
        ]);
    }

    if ($method === 'POST' && $path === '/api/auth/alumni') {
        $body = request_body();
        $fotoKartu = $body['foto_kartu'] ?? null;
        $fileName = (string) ($body['file_name'] ?? '');

        if (!is_string($fotoKartu) || !preg_match('#^data:image/(jpeg|png|gif|webp|heic|heif);base64,#', $fotoKartu)) {
            json_error('Upload 1 file foto berformat jpg, png, atau heic.', 400);
        }
        if (strlen($fotoKartu) > 10 * 1024 * 1024) {
            json_error('Ukuran foto maksimal sekitar 7 MB.', 400);
        }
        if (!preg_match('/\.(jpe?g|png|heic|heif|webp)$/i', $fileName) && $fileName !== '') {
            json_error('Nama file foto harus jpg, png, heic, atau webp.', 400);
        }

        $token = issue_token(db(), 'alumni', 'Alumni', null, null, $fotoKartu);
        json_response([
            'message' => 'Login Alumni berhasil',
            'role' => 'alumni',
            'token' => $token,
            'redirect' => '/index.html',
        ]);
    }

    if ($method === 'POST' && $path === '/api/auth/toolman') {
        $body = request_body();
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $password = (string) ($body['password'] ?? '');

        if ($email === '' || $password === '') {
            json_error('Email dan password wajib diisi.', 400);
        }

        $stmt = db()->prepare(
            "SELECT id, nama_lengkap, email, password_hash FROM users
             WHERE LOWER(email) = ? AND role = 'toolman' LIMIT 1"
        );
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user === false || !password_verify($password, (string) $user['password_hash'])) {
            json_error('Email atau password Toolman salah.', 401);
        }

        $token = issue_token(
            db(),
            'toolman',
            (string) $user['nama_lengkap'],
            (string) $user['email'],
            (int) $user['id'],
            null
        );
        json_response([
            'message' => 'Login Toolman berhasil',
            'role' => 'toolman',
            'token' => $token,
            'redirect' => '/dashboard.html',
        ]);
    }

    if ($method === 'POST' && $path === '/api/auth/logout') {
        $oldRole = $session['role'] ?? null;

        if ($session !== null && $session['jti'] !== null) {
            $stmt = db()->prepare('DELETE FROM t_sessions WHERE token = ?');
            $stmt->execute([$session['jti']]);
        }

        clear_session_cookie();

        json_response([
            'message' => 'Berhasil logout',
            'redirect' => $oldRole === 'toolman' ? '/toolman-login.html' : '/login.html',
        ]);
    }

    if ($method === 'PUT' && $path === '/api/auth/kode-student') {
        $error = requireApiRole($session, ['toolman']);
        if ($error !== null) {
            json_response($error, (int) $error['status']);
        }

        $body = request_body();
        $kodeBaru = trim((string) ($body['kode'] ?? ''));

        if (!preg_match('/^\d{5}$/', $kodeBaru)) {
            json_error('Kode Student harus 5 digit angka.', 400);
        }

        $stmt = db()->prepare(
            "INSERT INTO m_pengaturan_akses (kunci, nilai, keterangan)
             VALUES ('kode_student', ?, 'Kode verifikasi 5 digit Peserta Didik')
             ON DUPLICATE KEY UPDATE nilai = VALUES(nilai)"
        );
        $stmt->execute([$kodeBaru]);

        json_response(['message' => 'Kode akses Student diperbarui.', 'kode' => $kodeBaru]);
    }

    json_error('Endpoint API tidak ditemukan: ' . $method . ' ' . $path, 404);
} catch (Throwable $e) {
    json_error($e->getMessage(), 500);
}
