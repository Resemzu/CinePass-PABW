<?php
declare(strict_types=1);

/**
 * API Alat (Orang 1).
 * Endpoint: GET /api/alat/kategori, GET /api/alat, GET /api/alat/:id,
 *          POST/PUT/DELETE /api/alat/:id (Toolman).
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../middleware/auth.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = request_path();
$prefix = '/api/alat';

if ($path !== $prefix && !str_starts_with($path, $prefix . '/')) {
    json_error('Endpoint API tidak ditemukan: ' . $method . ' ' . $path, 404);
}

$session = attachSession();
$rest = substr($path, strlen($prefix));
$parts = array_values(array_filter(explode('/', trim($rest, '/')), static fn (string $v): bool => $v !== ''));

/** Slug aman untuk nama kategori. */
function to_slug(string $text): string
{
    $slug = strtolower(trim($text));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    return $slug !== '' ? $slug : 'kategori';
}

/** Dapatkan id kategori, membuat kategori baru bila belum ada. */
function get_or_create_kategori(PDO $pdo, string $namaKategori): int
{
    $namaKategori = trim($namaKategori);
    if ($namaKategori === '') {
        json_error('Nama kategori wajib diisi.', 400);
    }

    $stmt = $pdo->prepare(
        'SELECT id FROM m_kategori WHERE LOWER(nama_kategori) = LOWER(?) LIMIT 1'
    );
    $stmt->execute([$namaKategori]);
    $kategori = $stmt->fetch();

    if ($kategori !== false) {
        return (int) $kategori['id'];
    }

    $slug = to_slug($namaKategori);
    try {
        $insert = $pdo->prepare('INSERT INTO m_kategori (nama_kategori, slug) VALUES (?, ?)');
        $insert->execute([$namaKategori, $slug]);
        return (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        $stmt->execute([$namaKategori]);
        $kategori = $stmt->fetch();
        if ($kategori === false) {
            json_error('Gagal membuat kategori: ' . $e->getMessage(), 500);
        }
        return (int) $kategori['id'];
    }
}

/** Nilai kondisi yang valid untuk enum m_alat. */
function normalize_kondisi(string $kondisi): string
{
    $allowed = ['Baru', 'Sangat Baik', 'Baik', 'Perlu Servis', 'Rusak'];
    $kondisi = trim($kondisi);

    return in_array($kondisi, $allowed, true) ? $kondisi : 'Baik';
}

/** Split relasi alat dari string/array menjadi daftar nama unik. */
function relation_names(string|array|null $value): array
{
    if (is_array($value)) {
        $value = implode(',', array_map(static fn ($v) => (string) $v, $value));
    }

    return array_values(array_unique(array_filter(
        preg_split('/[\n,]+/', (string) $value) ?: [],
        static fn (string $name): bool => trim($name) !== '' && strtolower(trim($name)) !== 'tidak ada'
    )));
}

/** Sinkronkan data pendukung/paket alat (nama, bukan id). */
function sync_alat_relations(PDO $pdo, int $alatId, string|array|null $pendukung, string|array|null $paket): void
{
    if ($pendukung === null && $paket === null) {
        return;
    }

    $pdo->prepare('DELETE FROM m_alat_pendukung WHERE alat_id = ?')->execute([$alatId]);
    $pdo->prepare('DELETE FROM m_paket_alat WHERE alat_id = ?')->execute([$alatId]);

    $insertPendukung = $pdo->prepare('INSERT INTO m_alat_pendukung (alat_id, nama_pendukung) VALUES (?, ?)');
    foreach (relation_names($pendukung) as $nama) {
        $insertPendukung->execute([$alatId, trim($nama)]);
    }

    $insertPaket = $pdo->prepare('INSERT INTO m_paket_alat (alat_id, nama_paket) VALUES (?, ?)');
    foreach (relation_names($paket) as $nama) {
        $insertPaket->execute([$alatId, trim($nama)]);
    }
}

$defaultGambar = 'data:image/svg+xml;base64,' . base64_encode(
    '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 300"><rect width="400" height="300" fill="#e5e7eb"/><text x="200" y="160" font-family="sans-serif" font-size="24" text-anchor="middle" fill="#6b7280">Alat</text></svg>'
);

try {
    // Kategori: dibaca semua peran.
    if ($method === 'GET' && $parts === ['kategori']) {
        $stmt = db()->query('SELECT id, nama_kategori FROM m_kategori ORDER BY nama_kategori ASC');
        json_response($stmt->fetchAll());
    }

    if ($method === 'GET' && $parts === []) {
        $search = trim((string) ($_GET['search'] ?? ''));
        $stmt = db()->prepare(
            "SELECT a.*, a.nama_alat AS nama, k.nama_kategori, k.nama_kategori AS kategori,
                    NULL AS spesifikasi,
                    (SELECT GROUP_CONCAT(p.nama_pendukung SEPARATOR '\\n')
                     FROM m_alat_pendukung p WHERE p.alat_id = a.id) AS alat_pendukung,
                    (SELECT GROUP_CONCAT(pk.nama_paket SEPARATOR '\\n')
                     FROM m_paket_alat pk WHERE pk.alat_id = a.id) AS paket_alat
             FROM m_alat a
             JOIN m_kategori k ON a.kategori_id = k.id
             WHERE a.is_active = 1
               AND (a.nama_alat LIKE ? OR k.nama_kategori LIKE ?)
             ORDER BY k.nama_kategori ASC, a.nama_alat ASC"
        );
        $stmt->execute(['%' . $search . '%', '%' . $search . '%']);
        $rows = $stmt->fetchAll();

        if ($session['role'] === 'student') {
            foreach ($rows as &$row) {
                unset($row['harga_sewa']);
            }
            unset($row);
        }

        json_response($rows);
    }

    if ($method === 'GET' && count($parts) === 1 && ctype_digit($parts[0])) {
        $id = (int) $parts[0];
        $stmt = db()->prepare(
            "SELECT a.*, a.nama_alat AS nama, k.nama_kategori AS kategori,
                    (SELECT GROUP_CONCAT(p.nama_pendukung SEPARATOR ' | ')
                     FROM m_alat_pendukung p WHERE p.alat_id = a.id) AS alat_pendukung,
                    (SELECT GROUP_CONCAT(pk.nama_paket SEPARATOR ' | ')
                     FROM m_paket_alat pk WHERE pk.alat_id = a.id) AS paket_alat,
                    NULL AS spesifikasi
             FROM m_alat a
             JOIN m_kategori k ON a.kategori_id = k.id
             WHERE a.id = ?
             LIMIT 1"
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();

        if ($row === false) {
            json_error('Alat tidak ditemukan', 404);
        }

        if ($session['role'] === 'student') {
            unset($row['harga_sewa']);
        }

        json_response($row);
    }

    if ($method === 'GET' && count($parts) === 1 && !ctype_digit($parts[0])) {
        json_error('Alat tidak ditemukan', 404);
    }

    if ($method === 'POST' && $parts === []) {
        $error = requireApiRole($session, ['toolman']);
        if ($error !== null) {
            json_response($error, (int) $error['status']);
        }

        $body = request_body();
        $namaAlat = trim((string) ($body['nama_alat'] ?? ''));
        $kodeAlat = trim((string) ($body['kode_alat'] ?? ''));
        $kategori = trim((string) ($body['kategori'] ?? ''));
        $kondisi = normalize_kondisi((string) ($body['kondisi'] ?? 'Baik'));
        $deskripsi = (string) ($body['deskripsi'] ?? '');
        $gambar = is_string($body['gambar'] ?? null) ? $body['gambar'] : $defaultGambar;
        $harga = (int) ($body['harga_sewa'] ?? 0);
        $stok = (int) ($body['stok'] ?? 0);
        $pendukung = $body['alat_pendukung'] ?? [];
        $paket = $body['paket_alat'] ?? [];

        if ($namaAlat === '' || $kategori === '') {
            json_error('Nama alat dan kategori wajib diisi.', 400);
        }

        $pdo = db();
        $pdo->beginTransaction();

        try {
            $kategoriId = get_or_create_kategori($pdo, $kategori);
            $kodeAlat = $kodeAlat !== '' ? $kodeAlat : 'ALT-' . random_int(100, 999) . '-' . random_int(100, 999);

            $insert = $pdo->prepare(
                'INSERT INTO m_alat
                    (kode_alat, nama_alat, kategori_id, kondisi, deskripsi, harga_sewa, stok, gambar, is_active)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)'
            );
            $insert->execute([
                $kodeAlat,
                $namaAlat,
                $kategoriId,
                $kondisi,
                $deskripsi,
                $harga,
                $stok,
                $gambar,
            ]);
            $alatId = (int) $pdo->lastInsertId();

            sync_alat_relations(
                $pdo,
                $alatId,
                is_array($pendukung) || is_string($pendukung) ? $pendukung : null,
                is_array($paket) || is_string($paket) ? $paket : null
            );

            $pdo->commit();
            json_response(['message' => 'Alat berhasil ditambahkan', 'id' => $alatId], 201);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            json_error($e->getMessage(), 500);
        }
    }

    if (count($parts) === 1 && ctype_digit($parts[0]) && in_array($method, ['PUT', 'DELETE'], true)) {
        $error = requireApiRole($session, ['toolman']);
        if ($error !== null) {
            json_response($error, (int) $error['status']);
        }

        $id = (int) $parts[0];
        $pdo = db();

        if ($method === 'PUT') {
            $body = request_body();
            $stmt = $pdo->prepare('SELECT * FROM m_alat WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $old = $stmt->fetch();

            if ($old === false) {
                json_error('Alat tidak ditemukan', 404);
            }

            $hasFields = array_key_exists('nama_alat', $body)
                || array_key_exists('kategori', $body)
                || array_key_exists('kondisi', $body)
                || array_key_exists('deskripsi', $body)
                || array_key_exists('harga_sewa', $body)
                || array_key_exists('stok', $body)
                || array_key_exists('gambar', $body)
                || array_key_exists('is_active', $body)
                || array_key_exists('alat_pendukung', $body)
                || array_key_exists('paket_alat', $body);

            if (!$hasFields) {
                json_error('Tidak ada data yang diubah.', 400);
            }

            $pdo->beginTransaction();

            try {
                $kategoriId = (int) $old['kategori_id'];
                if (array_key_exists('kategori', $body)) {
                    $kategoriId = get_or_create_kategori($pdo, (string) ($body['kategori'] ?? ''));
                }

                $namaAlat = array_key_exists('nama_alat', $body) ? trim((string) $body['nama_alat']) : (string) $old['nama_alat'];
                $kondisi = array_key_exists('kondisi', $body)
                    ? normalize_kondisi((string) $body['kondisi'])
                    : normalize_kondisi((string) $old['kondisi']);
                $deskripsi = array_key_exists('deskripsi', $body) ? (string) $body['deskripsi'] : (string) $old['deskripsi'];
                $harga = array_key_exists('harga_sewa', $body) ? (int) $body['harga_sewa'] : (int) $old['harga_sewa'];
                $stok = array_key_exists('stok', $body) ? (int) $body['stok'] : (int) $old['stok'];
                $gambar = array_key_exists('gambar', $body) ? (string) $body['gambar'] : (string) $old['gambar'];
                $isAktif = array_key_exists('is_active', $body) ? (int) (bool) $body['is_active'] : (int) $old['is_active'];

                $update = $pdo->prepare(
                    'UPDATE m_alat SET nama_alat = ?, kategori_id = ?, kondisi = ?, deskripsi = ?,
                            harga_sewa = ?, stok = ?, gambar = ?, is_active = ?
                     WHERE id = ?'
                );
                $update->execute([
                    $namaAlat,
                    $kategoriId,
                    $kondisi,
                    $deskripsi,
                    $harga,
                    $stok,
                    $gambar,
                    $isAktif,
                    $id,
                ]);

                if (array_key_exists('alat_pendukung', $body) || array_key_exists('paket_alat', $body)) {
                    sync_alat_relations(
                        $pdo,
                        $id,
                        array_key_exists('alat_pendukung', $body)
                            ? (is_array($body['alat_pendukung']) || is_string($body['alat_pendukung']) ? $body['alat_pendukung'] : null)
                            : null,
                        array_key_exists('paket_alat', $body)
                            ? (is_array($body['paket_alat']) || is_string($body['paket_alat']) ? $body['paket_alat'] : null)
                            : null
                    );
                }

                $pdo->commit();
                json_response(['message' => 'Data alat berhasil diperbarui']);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                json_error($e->getMessage(), 500);
            }
        }

        if ($method === 'DELETE') {
            try {
                $delete = $pdo->prepare('DELETE FROM m_alat WHERE id = ?');
                $delete->execute([$id]);
                json_response(['message' => 'Alat berhasil dihapus']);
            } catch (PDOException $e) {
                $code = (int) ($e->errorInfo[1] ?? 0);
                if ($code === 1451 || $e->getCode() === '23000') {
                    $deactivate = $pdo->prepare('UPDATE m_alat SET is_active = 0 WHERE id = ?');
                    $deactivate->execute([$id]);
                    json_response(['message' => 'Alat masih terpasang pada data lain, sehingga dinonaktifkan.']);
                }
                json_error($e->getMessage(), 500);
            }
        }
    }

    json_error('Endpoint API tidak ditemukan: ' . $method . ' ' . $path, 404);
} catch (Throwable $e) {
    json_error($e->getMessage(), 500);
}
