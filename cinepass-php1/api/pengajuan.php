<?php
declare(strict_types=1);

/**
 * API Pengajuan (Orang 1).
 * Endpoint: GET/POST /api/pengajuan, POST send-otp/verify-otp,
 *          PUT/DELETE /api/pengajuan/:id, PUT /api/pengajuan/:id/bukti (Alumni).
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../middleware/auth.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = request_path();
$prefix = '/api/pengajuan';

if ($path !== $prefix && !str_starts_with($path, $prefix . '/')) {
    json_error('Endpoint API tidak ditemukan: ' . $method . ' ' . $path, 404);
}

$session = attachSession();
$error = requireApiRole($session, ['student', 'alumni']);
if ($error !== null) {
    json_response($error, (int) $error['status']);
}

$role = $session['role'] === 'alumni' ? 'Alumni' : 'Student';
$rest = substr($path, strlen($prefix));
$parts = array_values(array_filter(explode('/', trim($rest, '/')), static fn (string $v): bool => $v !== ''));

/**
 * Daftar pengajuan berdasarkan role, dengan detail dan tagihan Alumni.
 */
function pengajuan_list(string $role, string $search): array
{
    $pdo = db();
    $like = '%' . $search . '%';
    $stmt = $pdo->prepare(
        'SELECT * FROM t_pengajuan
         WHERE role = ?
           AND (kode_ajuan LIKE ? OR nama LIKE ? OR kelas LIKE ? OR email LIKE ?)
         ORDER BY created_at DESC'
    );
    $stmt->execute([$role, $like, $like, $like, $like]);
    $rows = $stmt->fetchAll();

    foreach ($rows as &$row) {
        if ($role === 'Student') {
            $row['bukti_pembayaran'] = null;
            $row['total_harga'] = null;
            $row['tagihan'] = null;
        } else {
            $tagihanStmt = $pdo->prepare(
                'SELECT status_tagihan, batas_waktu_24jam FROM t_tagihan WHERE pengajuan_id = ? LIMIT 1'
            );
            $tagihanStmt->execute([(int) $row['id']]);
            $tagihan = $tagihanStmt->fetch();
            $row['tagihan'] = $tagihan === false ? null : $tagihan;
        }

        $itemsStmt = $pdo->prepare(
            'SELECT pd.*, a.nama_alat, a.gambar, k.nama_kategori
             FROM t_pengajuan_detail pd
             JOIN m_alat a ON pd.alat_id = a.id
             JOIN m_kategori k ON a.kategori_id = k.id
             WHERE pd.pengajuan_id = ?'
        );
        $itemsStmt->execute([(int) $row['id']]);
        $items = $itemsStmt->fetchAll();

        if ($role === 'Student') {
            foreach ($items as &$item) {
                unset($item['harga_satuan']);
            }
            unset($item);
        }

        $row['items'] = $items;
    }
    unset($row);

    return $rows;
}

/**
 * Buat pengajuan baru + detail + jadwal (+ tagihan Alumni) dalam satu transaksi.
 */
function pengajuan_create(array $session, array $body): void
{
    $nama = trim((string) ($body['nama'] ?? ''));
    $kelas = trim((string) ($body['kelas'] ?? ''));
    $email = trim((string) ($body['email'] ?? ''));
    $alasan = trim((string) ($body['alasan_peminjaman'] ?? ''));
    $items = $body['items'] ?? null;
    $emailVerified = !empty($body['email_verified']);

    if ($nama === '' || $kelas === '' || $email === '' || $alasan === '') {
        json_error('Semua kolom form wajib diisi.', 400);
    }
    if (!is_array($items) || $items === []) {
        json_error('Pilih minimal 1 alat.', 400);
    }

    $pdo = db();
    $role = $session['role'] === 'alumni' ? 'Alumni' : 'Student';
    $finalRole = $role;

    $details = [];
    $totalHarga = 0;

    foreach ($items as $item) {
        $alatId = (int) ($item['alat_id'] ?? 0);
        $qty = (int) ($item['jumlah'] ?? 1);
        if ($alatId < 1 || $qty < 1) {
            json_error('Data item alat tidak valid.', 400);
        }

        $alatStmt = $pdo->prepare('SELECT harga_sewa FROM m_alat WHERE id = ? LIMIT 1');
        $alatStmt->execute([$alatId]);
        $alat = $alatStmt->fetch();
        if ($alat === false) {
            json_error('Alat tidak ditemukan.', 400);
        }

        $hargaSatuan = $finalRole === 'Alumni' ? (int) $alat['harga_sewa'] : 0;
        $totalHarga += $hargaSatuan * $qty;

        $details[] = [
            'alat_id' => $alatId,
            'jumlah' => $qty,
            'harga_satuan' => $hargaSatuan,
            'tgl_ambil' => (string) ($item['tgl_ambil'] ?? '2026-01-09 07:00:00'),
            'tgl_kembali' => (string) ($item['tgl_kembali'] ?? '2026-01-09 18:00:00'),
        ];
    }

    $kodeAjuan = (string) random_int(10000000000, 99999999999);

    $userId = null;
    $userStmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $userStmt->execute([$email]);
    $user = $userStmt->fetch();
    if ($user !== false) {
        $userId = (int) $user['id'];
    }

    $pdo->beginTransaction();

    try {
        $insert = $pdo->prepare(
            'INSERT INTO t_pengajuan
                (kode_ajuan, user_id, nama, kelas, email, role, alasan_peminjaman, status, status_pengembalian, total_harga, bukti_pembayaran, email_verified)
             VALUES (?, ?, ?, ?, ?, ?, ?, \'Diajukan\', \'Belum Diambil\', ?, NULL, ?)'
        );
        $insert->execute([
            $kodeAjuan,
            $userId,
            $nama,
            $kelas,
            $email,
            $finalRole,
            $alasan,
            $totalHarga,
            $emailVerified ? 1 : 0,
        ]);
        $pengajuanId = (int) $pdo->lastInsertId();

        $detailStmt = $pdo->prepare(
            'INSERT INTO t_pengajuan_detail
                (pengajuan_id, alat_id, jumlah, harga_satuan, tgl_ambil, tgl_kembali, status_item)
             VALUES (?, ?, ?, ?, ?, ?, \'dipinjam\')'
        );
        $jadwalStmt = $pdo->prepare(
            'INSERT INTO t_jadwal
                (pengajuan_id, alat_id, jenis_jadwal, keterangan, waktu_mulai, waktu_selesai, jumlah_unit, status_jadwal)
             VALUES (?, ?, \'sewa_alat\', ?, ?, ?, ?, \'aktif\')'
        );

        foreach ($details as $detail) {
            $detailStmt->execute([
                $pengajuanId,
                $detail['alat_id'],
                $detail['jumlah'],
                $detail['harga_satuan'],
                $detail['tgl_ambil'],
                $detail['tgl_kembali'],
            ]);

            $jadwalStmt->execute([
                $pengajuanId,
                $detail['alat_id'],
                'Pengajuan ' . $nama,
                $detail['tgl_ambil'],
                $detail['tgl_kembali'],
                $detail['jumlah'],
            ]);
        }

        if ($finalRole === 'Alumni') {
            $tagihanStmt = $pdo->prepare(
                'INSERT INTO t_tagihan
                    (pengajuan_id, nominal_tagihan, batas_waktu_24jam, status_tagihan, bukti_transfer)
                 VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR), \'Menunggu Pembayaran\', NULL)'
            );
            $tagihanStmt->execute([$pengajuanId, $totalHarga]);
        }

        $pdo->commit();

        json_response([
            'message' => 'Pengajuan berhasil dibuat',
            'id' => $pengajuanId,
            'kode_ajuan' => $kodeAjuan,
            'total_harga' => $finalRole === 'Alumni' ? $totalHarga : null,
        ], 201);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_error($e->getMessage(), 500);
    }
}

try {
    if ($method === 'GET' && $parts === []) {
        $search = trim((string) ($_GET['search'] ?? ''));
        json_response(pengajuan_list($role, $search));
    }

    if ($method === 'POST' && $parts === []) {
        pengajuan_create($session, request_body());
    }

    if ($method === 'POST' && $parts === ['send-otp']) {
        $body = request_body();
        $email = trim((string) ($body['email'] ?? ''));
        if ($email === '') {
            json_error('Email wajib diisi', 400);
        }

        $kode = (string) random_int(100000, 999999);
        $stmt = db()->prepare(
            'INSERT INTO t_otp_verifikasi (email, kode_otp, expired_at)
             VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))'
        );
        $stmt->execute([$email, $kode]);

        json_response(['message' => 'Kode OTP berhasil dibuat', 'kode_otp_demo' => $kode]);
    }

    if ($method === 'POST' && $parts === ['verify-otp']) {
        $body = request_body();
        $email = trim((string) ($body['email'] ?? ''));
        $kodeOtp = trim((string) ($body['kode_otp'] ?? ''));

        $stmt = db()->prepare(
            'SELECT id FROM t_otp_verifikasi
             WHERE email = ? AND kode_otp = ? AND is_used = 0 AND expired_at >= NOW()
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([$email, $kodeOtp]);
        $otp = $stmt->fetch();

        if ($otp === false) {
            json_response(['verified' => false]);
        }

        $update = db()->prepare('UPDATE t_otp_verifikasi SET is_used = 1 WHERE id = ?');
        $update->execute([(int) $otp['id']]);

        json_response(['verified' => true]);
    }

    if (count($parts) === 1 && ctype_digit($parts[0])) {
        $id = (int) $parts[0];

        if ($method === 'PUT') {
            $body = request_body();
            $stmt = db()->prepare('SELECT status, role FROM t_pengajuan WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $pengajuan = $stmt->fetch();

            if ($pengajuan === false) {
                json_error('Pengajuan tidak ditemukan', 404);
            }
            if ($pengajuan['role'] !== $role) {
                json_error('Akses ditolak untuk pengajuan ini.', 403);
            }
            if ($pengajuan['status'] !== 'Diajukan') {
                json_error('Hanya pengajuan berstatus Diajukan yang dapat diubah.', 400);
            }

            $update = db()->prepare(
                'UPDATE t_pengajuan SET nama = ?, kelas = ?, email = ?, alasan_peminjaman = ? WHERE id = ?'
            );
            $update->execute([
                trim((string) ($body['nama'] ?? '')),
                trim((string) ($body['kelas'] ?? '')),
                trim((string) ($body['email'] ?? '')),
                trim((string) ($body['alasan_peminjaman'] ?? '')),
                $id,
            ]);

            json_response(['message' => 'Data form berhasil diubah!']);
        }

        if ($method === 'DELETE') {
            $check = db()->prepare('SELECT role FROM t_pengajuan WHERE id = ? LIMIT 1');
            $check->execute([$id]);
            $owner = $check->fetch();

            if ($owner === false) {
                json_error('Pengajuan tidak ditemukan', 404);
            }
            if ($owner['role'] !== $role) {
                json_error('Akses ditolak untuk pengajuan ini.', 403);
            }

            $delete = db()->prepare('DELETE FROM t_pengajuan WHERE id = ? AND role = ?');
            $delete->execute([$id, $role]);
            if ($delete->rowCount() === 0) {
                json_error('Ajuan tidak ditemukan atau bukan milik Anda.', 404);
            }

            json_response(['message' => 'Ajuan berhasil dihapus!']);
        }
    }

    if (count($parts) === 2 && $parts[1] === 'bukti' && ctype_digit($parts[0]) && $method === 'PUT') {
        if ($session['role'] !== 'alumni') {
            json_error('Upload bukti pembayaran hanya untuk Alumni.', 403);
        }

        $id = (int) $parts[0];
        $body = request_body();
        $bukti = $body['bukti_pembayaran'] ?? null;

        if (!is_string($bukti) || !str_starts_with($bukti, 'data:image/')) {
            json_error('Pilih file gambar bukti pembayaran terlebih dahulu.', 400);
        }

        $stmt = db()->prepare(
            'SELECT id, role, status, total_harga FROM t_pengajuan WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$id]);
        $pengajuan = $stmt->fetch();

        if ($pengajuan === false) {
            json_error('Pengajuan tidak ditemukan.', 404);
        }
        if ($pengajuan['role'] !== 'Alumni') {
            json_error('Hanya pengajuan Alumni yang memiliki bukti pembayaran.', 403);
        }

        $pdo = db();
        $pdo->beginTransaction();

        try {
            $update = $pdo->prepare('UPDATE t_pengajuan SET bukti_pembayaran = ? WHERE id = ?');
            $update->execute([$bukti, $id]);

            $tagihan = $pdo->prepare(
                'INSERT INTO t_tagihan
                    (pengajuan_id, nominal_tagihan, batas_waktu_24jam, status_tagihan, bukti_transfer)
                 VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR), \'Menunggu Verifikasi\', ?)
                 ON DUPLICATE KEY UPDATE
                    status_tagihan = \'Menunggu Verifikasi\',
                    bukti_transfer = VALUES(bukti_transfer)'
            );
            $tagihan->execute([$id, (int) $pengajuan['total_harga'], $bukti]);

            $pdo->commit();
            json_response(['message' => 'Bukti pembayaran berhasil diupload dan menunggu verifikasi!']);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            json_error($e->getMessage(), 500);
        }
    }

    json_error('Endpoint API tidak ditemukan: ' . $method . ' ' . $path, 404);
} catch (Throwable $e) {
    json_error($e->getMessage(), 500);
}
