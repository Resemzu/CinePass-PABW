<?php
declare(strict_types=1);

/**
 * API Jadwal (Orang 2).
 * Endpoint: POST/GET /api/jadwal, PUT/DELETE /api/jadwal/:id.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../middleware/auth.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = request_path();
$prefix = '/api/jadwal';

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

/** Mapping status database ke status API. */
function jadwal_status_api(string $status): string
{
    return match ($status) {
        'aktif' => 'Aktif',
        'selesai' => 'Selesai',
        'batal' => 'Batal',
        default => ucfirst($status),
    };
}

/** Membangun nilai mulai/selesai dari berbagai bentuk request. */
function jadwal_waktu(array $body): array
{
    $tanggalMulai = (string) ($body['tanggal_ambil'] ?? $body['tgl_ambil'] ?? '');
    $waktuMulai = (string) ($body['waktu_ambil'] ?? '');
    $tanggalSelesai = (string) ($body['tanggal_kembali'] ?? $body['tgl_kembali'] ?? '');
    $waktuSelesai = (string) ($body['waktu_kembali'] ?? '');

    if ($tanggalMulai === '' || $waktuMulai === '' || $tanggalSelesai === '' || $waktuSelesai === '') {
        json_error('Tanggal dan waktu mulai/selesai wajib diisi.', 400);
    }

    if (str_contains($tanggalMulai, 'T')) {
        $splitMulai = explode('T', $tanggalMulai, 2);
        $tanggalMulai = $splitMulai[0];
        if ($waktuMulai === '') {
            $waktuMulai = $splitMulai[1] ?? '';
        }
    }
    if (str_contains($tanggalSelesai, 'T')) {
        $splitSelesai = explode('T', $tanggalSelesai, 2);
        $tanggalSelesai = $splitSelesai[0];
        if ($waktuSelesai === '') {
            $waktuSelesai = $splitSelesai[1] ?? '';
        }
    }

    $mulai = $tanggalMulai . ' ' . substr($waktuMulai, 0, 8);
    $selesai = $tanggalSelesai . ' ' . substr($waktuSelesai, 0, 8);

    return [$mulai, $selesai];
}

try {
    if ($method === 'POST' && $parts === []) {
        $body = request_body();
        $alatId = (int) ($body['alat_id'] ?? 0);
        $idPengajuan = isset($body['id_pengajuan']) ? (int) $body['id_pengajuan'] : null;
        $jenis = (string) ($body['jenis_jadwal'] ?? 'sewa_alat');
        $keterangan = (string) ($body['keterangan'] ?? '');
        [$mulai, $selesai] = jadwal_waktu($body);

        if ($alatId < 1) {
            json_error('Alat wajib dipilih.', 400);
        }

        $pdo = db();
        $alatStmt = $pdo->prepare('SELECT id FROM m_alat WHERE id = ? AND is_active = 1 LIMIT 1');
        $alatStmt->execute([$alatId]);
        if ($alatStmt->fetchColumn() === false) {
            json_error('Alat tidak ditemukan atau tidak aktif.', 400);
        }

        $statusJadwal = 'aktif';
        $keterangan = $keterangan !== '' ? $keterangan : 'Jadwal ' . $alatId;

        $insert = $pdo->prepare(
            'INSERT INTO t_jadwal
                (pengajuan_id, alat_id, jenis_jadwal, keterangan, waktu_mulai, waktu_selesai, jumlah_unit, status_jadwal)
             VALUES (?, ?, ?, ?, ?, ?, 1, ?)'
        );
        $insert->execute([
            $idPengajuan,
            $alatId,
            $jenis,
            $keterangan,
            $mulai,
            $selesai,
            $statusJadwal,
        ]);

        json_response(['message' => 'Jadwal berhasil ditambahkan', 'id' => (int) $pdo->lastInsertId()], 201);
    }

    if ($method === 'GET' && $parts === []) {
        $stmt = db()->query(
            'SELECT j.*, p.kode_ajuan, p.nama, a.nama_alat
             FROM t_jadwal j
             LEFT JOIN t_pengajuan p ON p.id = j.pengajuan_id
             LEFT JOIN m_alat a ON a.id = j.alat_id
             ORDER BY j.waktu_mulai DESC'
        );
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $row['status'] = jadwal_status_api($row['status_jadwal']);
        }
        unset($row);
        json_response($rows);
    }

    if (count($parts) === 1 && ctype_digit($parts[0]) && in_array($method, ['PUT', 'DELETE'], true)) {
        $id = (int) $parts[0];
        $stmt = db()->prepare('SELECT id FROM t_jadwal WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        if ($stmt->fetchColumn() === false) {
            json_error('Jadwal tidak ditemukan', 404);
        }

        if ($method === 'PUT') {
            $body = request_body();
            $alatId = isset($body['alat_id']) ? (int) $body['alat_id'] : null;
            $idPengajuan = isset($body['id_pengajuan']) ? (int) $body['id_pengajuan'] : null;
            $jenis = isset($body['jenis_jadwal']) ? (string) $body['jenis_jadwal'] : null;
            $keterangan = isset($body['keterangan']) ? (string) $body['keterangan'] : null;
            [$mulai, $selesai] = jadwal_waktu($body);

            $update = db()->prepare(
                'UPDATE t_jadwal
                 SET alat_id = ?, pengajuan_id = ?, jenis_jadwal = ?, keterangan = ?,
                     waktu_mulai = ?, waktu_selesai = ?, status_jadwal = ?
                 WHERE id = ?'
            );
            $update->execute([
                $alatId ?? 1,
                $idPengajuan,
                $jenis ?? 'sewa_alat',
                $keterangan ?? 'Jadwal',
                $mulai,
                $selesai,
                isset($body['status_jadwal']) ? (string) $body['status_jadwal'] : 'aktif',
                $id,
            ]);

            json_response(['message' => 'Jadwal berhasil diperbarui']);
        }

        if ($method === 'DELETE') {
            $delete = db()->prepare('DELETE FROM t_jadwal WHERE id = ?');
            $delete->execute([$id]);
            json_response(['message' => 'Jadwal berhasil dihapus']);
        }
    }

    json_error('Endpoint API tidak ditemukan: ' . $method . ' ' . $path, 404);
} catch (Throwable $e) {
    json_error($e->getMessage(), 500);
}
