<?php
declare(strict_types=1);

/**
 * API Pengembalian (Orang 2).
 * Endpoint: POST/GET /api/pengembalian, PUT/DELETE /api/pengembalian/:id.
 * Upload foto pengembalian ke public/uploads/returns/ (maks 5 MB, tipe gambar).
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../middleware/auth.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = request_path();
$prefix = '/api/pengembalian';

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

const UPLOAD_DIR = __DIR__ . '/../public/uploads/returns';

/** Simpan upload gambar dan kembalikan path relatif. */
function simpan_foto(array $file): string
{
    if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        json_error('Upload foto gagal (error kode ' . (int) ($file['error'] ?? -1) . ').', 400);
    }
    if (!is_uploaded_file($file['tmp_name'] ?? '')) {
        json_error('File tidak valid sebagai upload.', 400);
    }
    if ((int) ($file['size'] ?? 0) > 5 * 1024 * 1024) {
        json_error('Ukuran foto maksimal 5 MB.', 400);
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $allowed = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];
    if (!isset($allowed[$mime])) {
        json_error('Format foto harus jpg, png, gif, atau webp.', 400);
    }

    $dir = UPLOAD_DIR;
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        json_error('Gagal membuat folder upload.', 500);
    }

    $nama = date('YmdHis') . '-' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
    $target = $dir . '/' . $nama;
    if (!move_uploaded_file($file['tmp_name'], $target)) {
        json_error('Gagal menyimpan foto.', 500);
    }

    return '/uploads/returns/' . $nama;
}

try {
    if ($method === 'POST' && $parts === []) {
        $body = request_body();
        $alatId = (int) ($body['alat_id'] ?? 0);
        $peminjam = (int) ($body['peminjam'] ?? 0);
        $tanggalKembali = (string) ($body['tanggal_kembali'] ?? '');
        $waktuKembali = (string) ($body['waktu_kembali'] ?? '');
        $kondisi = (string) ($body['kondisi'] ?? 'Baik');
        $laporan = $body['laporan_kerusakan'] ?? null;
        $catatan = $body['catatan_toolman'] ?? null;

        if ($alatId < 1 || $peminjam < 1 || $tanggalKembali === '' || $waktuKembali === '') {
            json_error('Data pengembalian tidak lengkap.', 400);
        }

        $file = $_FILES['foto'] ?? $_FILES['foto_kerusakan'] ?? null;
        if (!is_array($file)) {
            json_error('Foto pengembalian wajib diunggah.', 400);
        }

        $pathFoto = simpan_foto($file);

        $pdo = db();
        $insert = $pdo->prepare(
            'INSERT INTO pengembalian
                (alat_id, peminjam, tanggal_kembali, waktu_kembali, kondisi, laporan_kerusakan, catatan_toolman, foto_kerusakan)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $insert->execute([
            $alatId,
            $peminjam,
            $tanggalKembali,
            $waktuKembali,
            $kondisi,
            $laporan,
            $catatan,
            $pathFoto,
        ]);
        $idPengembalian = (int) $pdo->lastInsertId();

        json_response(['message' => 'Pengembalian berhasil dicatat!', 'id' => $idPengembalian], 201);
    }

    if ($method === 'GET' && $parts === []) {
        $stmt = db()->query('SELECT * FROM pengembalian ORDER BY id_pengembalian DESC');
        json_response($stmt->fetchAll());
    }

    if (count($parts) === 1 && ctype_digit($parts[0]) && in_array($method, ['PUT', 'DELETE'], true)) {
        $id = (int) $parts[0];
        $stmt = db()->prepare('SELECT * FROM pengembalian WHERE id_pengembalian = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if ($row === false) {
            json_error('Data pengembalian tidak ditemukan', 404);
        }

        if ($method === 'PUT') {
            $body = request_body();
            $kondisi = array_key_exists('kondisi', $body) ? (string) $body['kondisi'] : (string) $row['kondisi'];
            $laporan = array_key_exists('laporan_kerusakan', $body) ? $body['laporan_kerusakan'] : $row['laporan_kerusakan'];

            if ($row['catatan_toolman'] !== null && $row['catatan_toolman'] !== '') {
                json_error('Catatan Toolman sudah diisi; laporan tidak dapat diubah.', 400);
            }

            $update = db()->prepare(
                'UPDATE pengembalian SET kondisi = ?, laporan_kerusakan = ? WHERE id_pengembalian = ?'
            );
            $update->execute([$kondisi, $laporan, $id]);

            json_response(['message' => 'Data pengembalian diperbarui']);
        }

        if ($method === 'DELETE') {
            $pdo = db();
            $pdo->beginTransaction();

            try {
                $lock = $pdo->prepare('SELECT * FROM pengembalian WHERE id_pengembalian = ? FOR UPDATE');
                $lock->execute([$id]);
                $locked = $lock->fetch();
                if ($locked === false) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    json_error('Data pengembalian tidak ditemukan', 404);
                }

                $schedule = $pdo->prepare(
                    'SELECT j.* FROM t_jadwal j
                     JOIN t_pengajuan p ON p.id = j.pengajuan_id
                     WHERE j.alat_id = ? AND p.id = ?
                       AND DATE_FORMAT(j.waktu_mulai, "%Y-%m-%d") = DATE_FORMAT(?, "%Y-%m-%d")
                       AND TIME_FORMAT(j.waktu_mulai, "%H:%i:%s") = TIME_FORMAT(?, "%H:%i:%s")
                     LIMIT 1'
                );
                $schedule->execute([
                    (int) $locked['alat_id'],
                    (int) $locked['peminjam'],
                    $locked['tanggal_kembali'],
                    $locked['waktu_kembali'],
                ]);
                $jadwal = $schedule->fetch();

                if ($jadwal !== false) {
                    $updateJadwal = $pdo->prepare('UPDATE t_jadwal SET status_jadwal = \'aktif\' WHERE id = ?');
                    $updateJadwal->execute([(int) $jadwal['id']]);
                }

                $delete = $pdo->prepare('DELETE FROM pengembalian WHERE id_pengembalian = ?');
                $delete->execute([$id]);

                $pdo->commit();
                json_response(['message' => 'Data pengembalian berhasil dihapus']);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                json_error($e->getMessage(), 500);
            }
        }
    }

    json_error('Endpoint API tidak ditemukan: ' . $method . ' ' . $path, 404);
} catch (Throwable $e) {
    json_error($e->getMessage(), 500);
}
