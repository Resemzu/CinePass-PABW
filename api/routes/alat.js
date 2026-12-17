const router = require('express').Router();
const db = require('../config/db');

const queryAlat = `SELECT a.id_alat AS id, a.id_kategori, k.nama_kategori AS kategori,
  a.nama_alat AS nama, a.deskripsi_alat AS deskripsi, a.foto AS gambar,
  a.harga_sewa, a.stok_total AS stok, a.kondisi_alat AS kondisi,
  a.spesifikasi, a.alat_pendukung, a.paket_alat
  FROM m_alat a JOIN m_kategori k ON k.id_kategori = a.id_kategori`;

router.get('/', async (_req, res, next) => {
  try { const [rows] = await db.query(`${queryAlat} ORDER BY a.id_alat`); res.json(rows); }
  catch (error) { next(error); }
});
router.get('/:id', async (req, res, next) => {
  try {
    const [rows] = await db.execute(`${queryAlat} WHERE a.id_alat = ?`, [req.params.id]);
    if (!rows.length) return res.status(404).json({ error: 'Alat tidak ditemukan' });
    res.json(rows[0]);
  } catch (error) { next(error); }
});
module.exports = router;
