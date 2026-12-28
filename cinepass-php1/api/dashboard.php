<?php
declare(strict_types=1);

/**
 * API Dashboard Toolman (Orang 1).
 * Endpoint: GET /api/dashboard, GET/PUT /api/dashboard/:id,
 *          PUT /api/dashboard/:id/item/:detailId, DELETE /api/dashboard/:id.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../middleware/auth.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = request_path();
$prefix = '/api/dashboard';

if ($path !== $prefix && !str_starts_with($path, $prefix . '/')) {
    json_error('Endpoint API tidak ditemukan: ' . $method . ' ' . $path, 404);
}

$session = attachSession();
$error = requireApiRole($session, ['toolman']);
if ($error !== null) {
    json_response($error, (int) $error['status']);
}

$rest = substr($path, strlen($prefix));
$parts = array_values(array_filter(explode('/', trim($rest, '/')), static fn (string $v): bool => $v !== ''));

try {
    if ($method === 'GET' && $parts === []) {
        $pdo = db();

        $menunggu = (int) $pdo->query(
            "SELECT COUNT(*) FROM t_pengajuan WHERE status = 'Diajukan'"
        )->fetchColumn();
        $selesai = (int) $pdo->query(
            "SELECT COUNT(*) FROM t_pengajuan WHERE status = 'Selesai'"
        )->fetchColumn();
        $countAlat = (int) $pdo->query(
            'SELECT COUNT(*) FROM m_alat WHERE is_active = 1'
        )->fetchColumn();

        $stmt = $pdo->prepare(
            'SELECT id, kode_ajuan, nama, kelas, email, role, alasan_peminjaman, status,
                    status_pengembalian, alasan_decline, total_harga, created_at
             FROM t_pengajuan ORDER BY created_at DESC'
        );
        $stmt->execute();
        $all = $stmt->fetchAll();

        foreach ($all as &$row) {
            $metaStmt = $pdo->prepare(
                'SELECT MIN(pd.tgl_ambil) AS tgl_ambil,
                        MAX(pd.tgl_kembali) AS tgl_kembali,
                        MAX(pd.is_rusak) AS has_masalah,
                        GROUP_CONCAT(DISTINCT k.nama_kategori SEPARATOR \', \') AS kategori_list
                 FROM t_pengajuan_detail pd
                 JOIN m_alat a ON pd.alat_id = a.id
                 JOIN m_kategori k ON a.kategori_id = k.id
                 WHERE pd.pengajuan_id = ?'
            );
            $metaStmt->execute([(int) $row['id']]);
            $meta = $metaStmt->fetch() ?: [];

            $row['tgl_ambil'] = $meta['tgl_ambil'] ?? null;
            $row['tgl_kembali'] = $meta['tgl_kembali'] ?? null;
            $row['has_masalah'] = !empty($meta['has_masalah']);
            $row['kategori_list'] = $meta['kategori_list'] ?? '-';
        }
        unset($row);

        json_response([
            'stats' => [
                'menunggu' => $menunggu,
                'selesai' => $selesai,
                'alat' => $countAlat,
            ],
            'diajukan' => array_values(array_filter($all, static fn (array $r): bool => $r['status'] === 'Diajukan')),
            'terambil' => array_values(array_filter($all, static fn (array $r): bool => in_array($r['status'], ['Approved', 'Terambil'], true))),
            'jadwal' => array_values(array_filter($all, static fn (array $r): bool => $r['status'] !== 'Decline' && $r['status'] !== 'Selesai')),
            'history' => array_values(array_filter($all, static fn (array $r): bool => $r['status'] === 'Selesai' || $r['status'] === 'Decline')),
        ]);
    }

    if (count($parts) === 2 && ctype_digit($parts[0]) && ctype_digit($parts[1]) && $parts[1] === 'item') {
        // This branch is handled below with the detailId path.
    }

    if (count($parts) === 3 && $parts[1] === 'item' && ctype_digit($parts[0]) && ctype_digit($parts[2]) && $method === 'PUT') {
        $id = (int) $parts[0];
        $detailId = (int) $parts[2];
        $body = request_body();

        $statusItem = (string) ($body['status_item'] ?? 'dipinjam');
        $isRusak = !empty($body['is_rusak']) ? 1 : 0;
        $keterangan = $body['keterangan_kerusakan'] ?? null;
        $foto = $body['foto_kerusakan'] ?? null;
        $tglKembali = $statusItem === 'dikembalikan' ? 'NOW()' : 'NULL';

        $update = db()->prepare(
            "UPDATE t_pengajuan_detail
             SET status_item = ?, is_rusak = ?, keterangan_kerusakan = ?, foto_kerusakan = ?, tgl_dikembalikan = $tglKembali
             WHERE id = ? AND pengajuan_id = ?"
        );
        $update->execute([$statusItem, $isRusak, $keterangan, $foto, $detailId, $id]);

        json_response(['message' => 'Data kondisi/kerusakan alat disimpan']);
    }

    if (count($parts) === 1 && ctype_digit($parts[0])) {
        $id = (int) $parts[0];

        if ($method === 'GET') {
            $stmt = db()->prepare('SELECT * FROM t_pengajuan WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $detail = $stmt->fetch();

            if ($detail === false) {
                json_error('Data pengajuan tidak ditemukan', 404);
            }

            if ($detail['role'] !== 'Alumni') {
                $detail['bukti_pembayaran'] = null;
            }

            $itemsStmt = db()->prepare(
                'SELECT pd.*, a.nama_alat, a.gambar, a.harga_sewa, a.kondisi, k.nama_kategori
                 FROM t_pengajuan_detail pd
                 JOIN m_alat a ON pd.alat_id = a.id
                 JOIN m_kategori k ON a.kategori_id = k.id
                 WHERE pd.pengajuan_id = ?
                 ORDER BY pd.id ASC'
            );
            $itemsStmt->execute([$id]);
            $detail['items'] = $itemsStmt->fetchAll();
            $detail['has_masalah'] = false;
            foreach ($detail['items'] as $item) {
                if ((int) $item['is_rusak'] === 1 || $item['status_item'] === 'bermasalah') {
                    $detail['has_masalah'] = true;
                    break;
                }
            }

            if ($detail['role'] === 'Alumni') {
                $tagihanStmt = db()->prepare('SELECT * FROM t_tagihan WHERE pengajuan_id = ? LIMIT 1');
                $tagihanStmt->execute([$id]);
                $detail['tagihan'] = $tagihanStmt->fetch() ?: null;
            } else {
                $detail['tagihan'] = null;
            }

            json_response($detail);
        }

        if ($method === 'PUT') {
            $body = request_body();
            $status = $body['status'] ?? null;
            $alasanDecline = $body['alasan_decline'] ?? null;
            $action = $body['action'] ?? null;

            if ($action === 'minta_kembali') {
                $update = db()->prepare(
                    "UPDATE t_pengajuan
                     SET status_pengembalian = 'Diminta Kembali', tgl_minta_kembali = NOW()
                     WHERE id = ?"
                );
                $update->execute([$id]);
                json_response(['message' => 'Permintaan pengembalian alat telah dikirim!']);
            }

            $statusPengembalian = 'Belum Diambil';
            $statusJadwal = 'aktif';

            if ($status === 'Terambil' || $status === 'Approved') {
                $statusPengembalian = 'Masih Pakai';
            }
            if ($status === 'Selesai') {
                $statusPengembalian = 'Selesai';
                $statusJadwal = 'selesai';
            }
            if ($status === 'Decline') {
                $statusPengembalian = 'Belum Diambil';
                $statusJadwal = 'batal';
            }

            $update = db()->prepare(
                'UPDATE t_pengajuan SET status = ?, status_pengembalian = ?, alasan_decline = ? WHERE id = ?'
            );
            $update->execute([$status, $statusPengembalian, $alasanDecline ?: null, $id]);

            $jadwal = db()->prepare('UPDATE t_jadwal SET status_jadwal = ? WHERE pengajuan_id = ?');
            $jadwal->execute([$statusJadwal, $id]);

            json_response(['message' => 'Status transaksi diperbarui']);
        }

        if ($method === 'DELETE') {
            $delete = db()->prepare('DELETE FROM t_pengajuan WHERE id = ?');
            $delete->execute([$id]);
            json_response(['message' => 'Transaksi dihapus']);
        }
    }

    json_error('Endpoint API tidak ditemukan: ' . $method . ' ' . $path, 404);
} catch (Throwable $e) {
    json_error($e->getMessage(), 500);
}
