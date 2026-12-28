<?php
declare(strict_types=1);

/**
 * API Keranjang (Orang 2).
 * Endpoint: POST/GET /api/keranjang, PUT/DELETE /api/keranjang/:id.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../middleware/auth.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = request_path();
$prefix = '/api/keranjang';

if ($path !== $prefix && !str_starts_with($path, $prefix . '/')) {
    json_error('Endpoint API tidak ditemukan: ' . $method . ' ' . $path, 404);
}

$session = attachSession();
$error = requireApiRole($session, ['student', 'alumni', 'toolman']);
if ($error !== null) {
    json_response($error, (int) $error['status']);
}

$rest = substr($path, strlen($prefix));
$parts = array_values(array_filter(explode('/', trim($rest, '/')), static fn (string $v): bool => $v !== ''));

/** Owner keranjang: user_id Toolman, atau jti/tokens untuk Student/Alumni. */
function keranjang_owner(?array $session): ?array
{
    $userId = $session['user_id'] ?? null;
    $token = $session['jti'] ?? null;

    if ($userId === null && $token === null) {
        return null;
    }

    return [
        'user_id' => $userId === null ? null : (int) $userId,
        'session_token' => $token === null ? null : (string) $token,
    ];
}

function keranjang_owner_clause(array $owner): array
{
    if ($owner['user_id'] !== null) {
        return [
            'sql' => '(k.user_id = ? OR k.session_token = ?)',
            'params' => [$owner['user_id'], $owner['session_token']],
        ];
    }

    return [
        'sql' => 'k.session_token = ?',
        'params' => [$owner['session_token']],
    ];
}

/** Format tanggal saja: YYYY-MM-DD. */
function parse_date_only(string $value): ?string
{
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
}

/** Format waktu saja: HH:MM. */
function parse_time_only(string $value): ?string
{
    return preg_match('/^(\d{2}:\d{2})(?::\d{2})?$/', trim($value)) === 1
        ? substr(trim($value), 0, 5)
        : null;
}

/** Normalisasi datetime-local / datetime ke "YYYY-MM-DD HH:MM:SS". */
function parse_datetime(string $value): ?string
{
    $pattern = '/^(\d{4}-\d{2}-\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?/';
    if (!preg_match($pattern, $value, $m)) {
        return null;
    }

    return $m[1] . ' ' . $m[2] . ':' . $m[3] . ':' . ($m[4] ?? '00');
}

/** Gabungkan tanggal + waktu ke DATETIME. */
function to_date_time(string $date, string $time): string
{
    return $date . ' ' . substr($time, 0, 8);
}

$owner = keranjang_owner($session);
if ($owner === null) {
    json_error('Token JWT tidak valid', 401);
}

try {
    if ($method === 'POST' && $parts === []) {
        $body = request_body();
        $alatId = (int) ($body['id_alat'] ?? 0);
        $qty = (int) ($body['jumlah'] ?? 1);
        $tanggalAmbil = parse_date_only((string) ($body['tanggal_ambil'] ?? $body['tgl_ambil'] ?? ''));
        $tanggalKembali = parse_date_only((string) ($body['tanggal_kembali'] ?? $body['tgl_kembali'] ?? ''));
        $waktuAmbil = parse_time_only((string) ($body['waktu_ambil'] ?? ''));
        $waktuKembali = parse_time_only((string) ($body['waktu_kembali'] ?? ''));

        if ($alatId < 1) {
            json_error('ID alat tidak valid.', 400);
        }
        if ($tanggalAmbil === null || $tanggalKembali === null || $waktuAmbil === null || $waktuKembali === null) {
            json_error('Lengkapi tanggal dan waktu peminjaman.', 400);
        }
        if ($qty < 1) {
            json_error('Jumlah harus angka minimal 1.', 400);
        }
        if (strtotime($tanggalKembali . ' ' . $waktuKembali . ':00') <= strtotime($tanggalAmbil . ' ' . $waktuAmbil . ':00')) {
            json_error('Waktu kembali harus setelah waktu ambil.', 400);
        }

        $pdo = db();
        $alatStmt = $pdo->prepare('SELECT id, is_active FROM m_alat WHERE id = ? LIMIT 1');
        $alatStmt->execute([$alatId]);
        $alat = $alatStmt->fetch();
        if ($alat === false) {
            json_error('Alat tidak ditemukan.', 404);
        }
        if ((int) $alat['is_active'] !== 1) {
            json_error('Alat sedang tidak tersedia.', 400);
        }

        $insertCart = $pdo->prepare('INSERT INTO keranjang_pinjam (user_id, session_token) VALUES (?, ?)');
        $insertCart->execute([$owner['user_id'], $owner['session_token']]);
        $kartuId = (int) $pdo->lastInsertId();

        $insertDetail = $pdo->prepare(
            'INSERT INTO keranjang_pinjam_detail (keranjang_id, alat_id, jumlah, tgl_ambil, tgl_kembali)
             VALUES (?, ?, ?, ?, ?)'
        );
        $insertDetail->execute([
            $kartuId,
            $alatId,
            $qty,
            to_date_time($tanggalAmbil, $waktuAmbil),
            to_date_time($tanggalKembali, $waktuKembali),
        ]);

        json_response([
            'id_keranjang' => $kartuId,
            'id' => $kartuId,
            'keranjang_id' => $kartuId,
            'id_alat' => $alatId,
            'jumlah' => $qty,
            'tanggal_ambil' => $tanggalAmbil,
            'waktu_ambil' => $waktuAmbil,
            'tanggal_kembali' => $tanggalKembali,
            'waktu_kembali' => $waktuKembali,
        ], 201);
    }

    if ($method === 'GET' && $parts === []) {
        $ownerSql = keranjang_owner_clause($owner);
        $stmt = db()->prepare(
            "SELECT d.id AS id,
                    k.id AS keranjang_id,
                    d.alat_id,
                    d.alat_id AS id_alat,
                    d.jumlah,
                    DATE_FORMAT(d.tgl_ambil, '%Y-%m-%d') AS tanggal_ambil,
                    TIME_FORMAT(d.tgl_ambil, '%H:%i') AS waktu_ambil,
                    DATE_FORMAT(d.tgl_kembali, '%Y-%m-%d') AS tanggal_kembali,
                    TIME_FORMAT(d.tgl_kembali, '%H:%i') AS waktu_kembali,
                    a.nama_alat AS nama,
                    a.gambar,
                    a.kondisi,
                    a.harga_sewa,
                    a.is_active
             FROM keranjang_pinjam k
             JOIN keranjang_pinjam_detail d ON d.keranjang_id = k.id
             JOIN m_alat a ON a.id = d.alat_id
             WHERE {$ownerSql['sql']}
             ORDER BY d.id DESC"
        );
        $stmt->execute($ownerSql['params']);
        $rows = $stmt->fetchAll();

        if ($session['role'] === 'student') {
            foreach ($rows as &$row) {
                unset($row['harga_sewa']);
            }
            unset($row);
        }

        json_response($rows);
    }

    if (count($parts) === 1 && ctype_digit($parts[0]) && in_array($method, ['PUT', 'DELETE'], true)) {
        $id = (int) $parts[0];
        $ownerSql = keranjang_owner_clause($owner);

        if ($method === 'PUT') {
            $body = request_body();
            $sets = [];
            $params = [];

            if (array_key_exists('jumlah', $body)) {
                $qty = (int) $body['jumlah'];
                if ($qty < 1) {
                    json_error('Jumlah harus angka minimal 1.', 400);
                }
                $sets[] = 'd.jumlah = ?';
                $params[] = $qty;
            }

            $mulai = null;
            $selesai = null;

            if (isset($body['jadwal_mulai'])) {
                $mulai = parse_datetime((string) $body['jadwal_mulai']);
                if ($mulai === null) {
                    json_error('Format waktu ambil tidak valid.', 400);
                }
            }
            if (isset($body['jadwal_selesai'])) {
                $selesai = parse_datetime((string) $body['jadwal_selesai']);
                if ($selesai === null) {
                    json_error('Format waktu kembali tidak valid.', 400);
                }
            }

            if (isset($body['tanggal_ambil']) || isset($body['waktu_ambil'])) {
                $tanggal = isset($body['tanggal_ambil']) ? parse_date_only((string) $body['tanggal_ambil']) : null;
                $waktu = isset($body['waktu_ambil']) ? parse_time_only((string) $body['waktu_ambil']) : null;
                if ($tanggal === null || $waktu === null) {
                    json_error('Format tanggal/waktu ambil tidak valid.', 400);
                }
                $mulai = to_date_time($tanggal, $waktu);
            }

            if (isset($body['tanggal_kembali']) || isset($body['waktu_kembali'])) {
                $tanggal = isset($body['tanggal_kembali']) ? parse_date_only((string) $body['tanggal_kembali']) : null;
                $waktu = isset($body['waktu_kembali']) ? parse_time_only((string) $body['waktu_kembali']) : null;
                if ($tanggal === null || $waktu === null) {
                    json_error('Format tanggal/waktu kembali tidak valid.', 400);
                }
                $selesai = to_date_time($tanggal, $waktu);
            }

            if ($mulai !== null) {
                $sets[] = 'd.tgl_ambil = ?';
                $params[] = $mulai;
            }
            if ($selesai !== null) {
                $sets[] = 'd.tgl_kembali = ?';
                $params[] = $selesai;
            }
            if ($sets === []) {
                json_error('Tidak ada data yang diubah.', 400);
            }

            $params[] = $id;
            $params = [...$params, ...$ownerSql['params']];

            $stmt = db()->prepare(
                'UPDATE keranjang_pinjam_detail d
                 JOIN keranjang_pinjam k ON k.id = d.keranjang_id
                 SET ' . implode(', ', $sets) . '
                 WHERE d.id = ? AND ' . $ownerSql['sql']
            );
            $stmt->execute($params);

            if ($stmt->rowCount() === 0) {
                json_error('Item keranjang tidak ditemukan.', 404);
            }

            json_response(['message' => 'Keranjang diperbarui.']);
        }

        if ($method === 'DELETE') {
            $pdo = db();
            $select = $pdo->prepare(
                'SELECT d.keranjang_id
                 FROM keranjang_pinjam_detail d
                 JOIN keranjang_pinjam k ON k.id = d.keranjang_id
                 WHERE d.id = ? AND ' . $ownerSql['sql'] . '
                 LIMIT 1'
            );
            $select->execute([$id, ...$ownerSql['params']]);
            $detail = $select->fetch();

            if ($detail === false) {
                json_error('Item tidak ditemukan.', 404);
            }

            $keranjangId = (int) $detail['keranjang_id'];
            $deleteDetail = $pdo->prepare('DELETE FROM keranjang_pinjam_detail WHERE id = ?');
            $deleteDetail->execute([$id]);

            $deleteCart = $pdo->prepare(
                'DELETE k FROM keranjang_pinjam k
                 LEFT JOIN keranjang_pinjam_detail d ON d.keranjang_id = k.id
                 WHERE k.id = ? AND d.id IS NULL'
            );
            $deleteCart->execute([$keranjangId]);

            json_response(['message' => 'Item dihapus.']);
        }
    }

    json_error('Endpoint API tidak ditemukan: ' . $method . ' ' . $path, 404);
} catch (Throwable $e) {
    json_error($e->getMessage(), 500);
}
