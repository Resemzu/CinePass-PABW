const express = require('express');
const router = express.Router();
const db = require('../db');
const { requireApiRole } = require('../middleware/auth');

function toSlug(text) {
  return text.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '') || 'kategori';
}

// Helper: cek kategori manual; jika belum ada di m_kategori, buat baru otomatis
async function getOrCreateKategori(conn, namaKategori) {
  const cleanName = namaKategori.trim();
  const [existing] = await conn.query(
    `SELECT id FROM m_kategori WHERE LOWER(nama_kategori) = LOWER(?) LIMIT 1`,
    [cleanName]
  );
  if (existing.length > 0) return existing[0].id;
  const slug = toSlug(cleanName);
  const [created] = await conn.query(
    `INSERT INTO m_kategori (nama_kategori, slug) VALUES (?, ?)`,
    [cleanName, slug]
  );
  return created.insertId;
}

// Helper: simpan ulang list alat pendukung & paket alat ke tabel relasi
async function syncRelasiAlat(conn, alatId, alatPendukungStr, paketAlatStr) {
  await conn.query(`DELETE FROM m_alat_pendukung WHERE alat_id = ?`, [alatId]);
  await conn.query(`DELETE FROM m_paket_alat WHERE alat_id = ?`, [alatId]);

  const splitClean = (str) => String(str || '')
    .split(/[\n,]+/)
    .map(s => s.trim())
    .filter(s => s && s.toLowerCase() !== 'tidak ada');

  for (const nama of splitClean(alatPendukungStr)) {
    await conn.query(`INSERT INTO m_alat_pendukung (alat_id, nama_pendukung) VALUES (?, ?)`, [alatId, nama]);
  }
  for (const nama of splitClean(paketAlatStr)) {
    await conn.query(`INSERT INTO m_paket_alat (alat_id, nama_paket) VALUES (?, ?)`, [alatId, nama]);
  }
}

// READ daftar kategori untuk saran autocomplete
router.get('/kategori', requireApiRole(['student', 'alumni', 'toolman']), async (req, res) => {
  try {
    const [rows] = await db.query(`SELECT id, nama_kategori FROM m_kategori ORDER BY nama_kategori ASC`);
    res.json(rows);
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// READ daftar alat aktif + relasi pendukung & paket (anti-duplikat)
router.get('/', requireApiRole(['student', 'alumni', 'toolman']), async (req, res) => {
  try {
    const search = (req.query.search || '').trim();
    const [rows] = await db.query(
      `SELECT a.*, a.nama_alat AS nama, k.nama_kategori, k.nama_kategori AS kategori,
        NULL AS spesifikasi,
        (SELECT GROUP_CONCAT(p.nama_pendukung SEPARATOR '\n')
         FROM m_alat_pendukung p WHERE p.alat_id = a.id) AS alat_pendukung,
        (SELECT GROUP_CONCAT(pk.nama_paket SEPARATOR '\n')
         FROM m_paket_alat pk WHERE pk.alat_id = a.id) AS paket_alat
       FROM m_alat a
       JOIN m_kategori k ON a.kategori_id = k.id
       WHERE a.is_active = 1 AND (a.nama_alat LIKE ? OR k.nama_kategori LIKE ?)
       ORDER BY k.nama_kategori ASC, a.nama_alat ASC`,
      [`%${search}%`, `%${search}%`]
    );

    // Aturan tegas: Student tidak menerima data harga sewa sama sekali
    if (req.session.role === 'student') {
      return res.json(rows.map(({ harga_sewa, ...tanpaHarga }) => tanpaHarga));
    }
    res.json(rows);
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// READ detail 1 alat (katalog / halaman detail) — m_alat JOIN m_kategori
router.get('/:id', requireApiRole(['student', 'alumni', 'toolman']), async (req, res) => {
  try {
    const [rows] = await db.query(
      `SELECT a.*, a.nama_alat AS nama, k.nama_kategori AS kategori,
        (SELECT GROUP_CONCAT(p.nama_pendukung SEPARATOR ' | ')
         FROM m_alat_pendukung p WHERE p.alat_id = a.id) AS alat_pendukung,
        (SELECT GROUP_CONCAT(pk.nama_paket SEPARATOR ' | ')
         FROM m_paket_alat pk WHERE pk.alat_id = a.id) AS paket_alat,
        NULL AS spesifikasi
       FROM m_alat a
       JOIN m_kategori k ON a.kategori_id = k.id
       WHERE a.id = ?`,
      [req.params.id]
    );
    if (rows.length === 0) return res.status(404).json({ error: 'Alat tidak ditemukan' });

    // Aturan tegas yang sama dengan daftar alat: Student tidak melihat harga sewa.
    if (req.session.role === 'student') {
      const { harga_sewa, ...tanpaHarga } = rows[0];
      return res.json(tanpaHarga);
    }
    res.json(rows[0]);
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// CREATE alat baru (kategori diketik manual, otomatis masuk m_kategori jika baru)
router.post('/', requireApiRole(['toolman']), async (req, res) => {
  const conn = await db.getConnection();
  try {
    const { nama_alat, kategori, kondisi, alat_pendukung, paket_alat, stok, harga_sewa, deskripsi, gambar } = req.body;
    if (!nama_alat || !kategori) {
      return res.status(400).json({ error: 'Nama Alat dan Kategori wajib diisi.' });
    }
    await conn.beginTransaction();
    const kategori_id = await getOrCreateKategori(conn, kategori);
    const kode_alat = 'ALT-' + String(Math.floor(100 + Math.random() * 900)) + '-' + String(Date.now()).slice(-3);

    const [ins] = await conn.query(
      `INSERT INTO m_alat (kode_alat, kategori_id, nama_alat, kondisi, harga_sewa, stok, deskripsi, gambar)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?)`,
      [
        kode_alat,
        kategori_id,
        nama_alat.trim(),
        kondisi || 'Baru',
        Number(harga_sewa || 0),
        Number(stok || 1),
        deskripsi || '',
        gambar || 'data:image/svg+xml;utf8,<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 220 150"><rect width="220" height="150" fill="whitesmoke"/><text x="110" y="80" font-family="monospace" font-size="16" text-anchor="middle" fill="gray">ALAT</text></svg>'
      ]
    );
    await syncRelasiAlat(conn, ins.insertId, alat_pendukung, paket_alat);
    await conn.commit();
    res.status(201).json({ message: 'Alat berhasil ditambahkan', id: ins.insertId, kategori_id });
  } catch (err) {
    await conn.rollback();
    res.status(500).json({ error: err.message });
  } finally {
    conn.release();
  }
});

// UPDATE alat (partial update aman: field yang tidak dikirim dipertahankan)
router.put('/:id', requireApiRole(['toolman']), async (req, res) => {
  const conn = await db.getConnection();
  try {
    const { nama_alat, kategori, kondisi, alat_pendukung, paket_alat, stok, harga_sewa, deskripsi, gambar } = req.body;
    const hasAny = [nama_alat, kategori, kondisi, alat_pendukung, paket_alat, stok, harga_sewa, deskripsi, gambar]
      .some(v => v !== undefined);
    if (!hasAny) return res.status(400).json({ error: 'Tidak ada data untuk diubah.' });

    const [rows] = await conn.query(
      'SELECT id, nama_alat, kategori_id, kondisi, harga_sewa, stok, deskripsi, gambar FROM m_alat WHERE id = ? LIMIT 1',
      [req.params.id]
    );
    if (rows.length === 0) return res.status(404).json({ error: 'Alat tidak ditemukan.' });
    const old = rows[0];

    const kategori_id = kategori !== undefined && kategori !== null && String(kategori).trim() !== ''
      ? await getOrCreateKategori(conn, kategori)
      : old.kategori_id;

    await conn.beginTransaction();
    await conn.query(
      `UPDATE m_alat
       SET kategori_id=?, nama_alat=?, kondisi=?, harga_sewa=?, stok=?, deskripsi=?, gambar=?
       WHERE id=?`,
      [
        kategori_id,
        nama_alat !== undefined ? String(nama_alat).trim() : old.nama_alat,
        kondisi !== undefined ? (kondisi || 'Baik') : old.kondisi,
        harga_sewa !== undefined ? Number(harga_sewa || 0) : old.harga_sewa,
        stok !== undefined ? Number(stok || 1) : old.stok,
        deskripsi !== undefined ? (deskripsi || '') : old.deskripsi,
        gambar !== undefined ? gambar : old.gambar,
        req.params.id
      ]
    );
    if (alat_pendukung !== undefined || paket_alat !== undefined) {
      await syncRelasiAlat(conn, req.params.id, alat_pendukung, paket_alat);
    }
    await conn.commit();
    res.json({ message: 'Alat berhasil diperbarui' });
  } catch (err) {
    await conn.rollback();
    res.status(500).json({ error: err.message });
  } finally {
    conn.release();
  }
});

// DELETE alat (jika sudah pernah dipakai transaksi, otomatis nonaktifkan / soft-delete agar riwayat aman)
router.delete('/:id', requireApiRole(['toolman']), async (req, res) => {
  try {
    await db.query(`DELETE FROM m_alat WHERE id = ?`, [req.params.id]);
    res.json({ message: 'Alat berhasil dihapus permanen' });
  } catch (err) {
    if (err.code === 'ER_ROW_IS_REFERENCED_2') {
      await db.query(`UPDATE m_alat SET is_active = 0 WHERE id = ?`, [req.params.id]);
      return res.json({ message: 'Alat dinonaktifkan karena masih tercatat di riwayat peminjaman' });
    }
    res.status(500).json({ error: err.message });
  }
});

module.exports = router;
