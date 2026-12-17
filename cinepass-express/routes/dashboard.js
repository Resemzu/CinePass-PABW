const express = require('express');
const router = express.Router();
const db = require('../db');

// READ ALL: Statistik & 4 Tabel Dashboard Toolman (Gambar 4)
router.get('/', async (req, res) => {
  try {
    const [[{ count_menunggu }]] = await db.query(
      `SELECT COUNT(*) AS count_menunggu FROM t_pengajuan WHERE status = 'Diajukan'`
    );
    const [[{ count_selesai }]] = await db.query(
      `SELECT COUNT(*) AS count_selesai FROM t_pengajuan WHERE status = 'Selesai'`
    );
    const [[{ count_alat }]] = await db.query(
      `SELECT COUNT(*) AS count_alat FROM m_alat WHERE is_active = 1`
    );

    const [all] = await db.query(
      `SELECT id, kode_ajuan, nama, kelas, email, role, alasan_peminjaman, status, status_pengembalian, alasan_decline, total_harga, created_at
       FROM t_pengajuan
       ORDER BY created_at DESC`
    );

    for (const row of all) {
      const [meta] = await db.query(
        `SELECT
           MIN(pd.tgl_ambil) AS tgl_ambil,
           MAX(pd.tgl_kembali) AS tgl_kembali,
           MAX(pd.is_rusak) AS has_masalah,
           GROUP_CONCAT(DISTINCT k.nama_kategori SEPARATOR ', ') AS kategori_list
         FROM t_pengajuan_detail pd
         JOIN m_alat a ON pd.alat_id = a.id
         JOIN m_kategori k ON a.kategori_id = k.id
         WHERE pd.pengajuan_id = ?`,
        [row.id]
      );
      row.tgl_ambil = meta[0].tgl_ambil;
      row.tgl_kembali = meta[0].tgl_kembali;
      row.has_masalah = Boolean(meta[0].has_masalah);
      row.kategori_list = meta[0].kategori_list || '-';
    }

    res.json({
      stats: { menunggu: count_menunggu, selesai: count_selesai, alat: count_alat },
      diajukan: all.filter(r => r.status === 'Diajukan'),
      terambil: all.filter(r => r.status === 'Approved' || r.status === 'Terambil'),
      jadwal: all.filter(r => r.status !== 'Decline' && r.status !== 'Selesai'),
      history: all.filter(r => r.status === 'Selesai' || r.status === 'Decline')
    });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// READ DETAIL: Untuk detail.html (Gambar 5) & history-detail.html (Gambar 6)
router.get('/:id', async (req, res) => {
  try {
    const [rows] = await db.query(`SELECT * FROM t_pengajuan WHERE id = ?`, [req.params.id]);
    if (rows.length === 0) return res.status(404).json({ error: 'Data pengajuan tidak ditemukan' });

    const detail = rows[0];
    // Aturan tegas: bukti pembayaran HANYA untuk Alumni, Student selalu NULL
    if (detail.role !== 'Alumni') {
      detail.bukti_pembayaran = null;
    }

    const [items] = await db.query(
      `SELECT pd.*, a.nama_alat, a.gambar, a.harga_sewa, a.kondisi, k.nama_kategori
       FROM t_pengajuan_detail pd
       JOIN m_alat a ON pd.alat_id = a.id
       JOIN m_kategori k ON a.kategori_id = k.id
       WHERE pd.pengajuan_id = ?
       ORDER BY pd.id ASC`,
      [detail.id]
    );

    detail.items = items;
    detail.has_masalah = items.some(i => i.is_rusak === 1 || i.status_item === 'bermasalah');

    if (detail.role === 'Alumni') {
      const [tagihan] = await db.query(`SELECT * FROM t_tagihan WHERE pengajuan_id = ? LIMIT 1`, [detail.id]);
      detail.tagihan = tagihan[0] || null;
    } else {
      detail.tagihan = null;
    }

    res.json(detail);
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// UPDATE: Ubah status transaksi, alasan decline, rollback, atau minta kembalikan sekarang
router.put('/:id', async (req, res) => {
  try {
    const { status, alasan_decline, action } = req.body;

    if (action === 'minta_kembali') {
      await db.query(
        `UPDATE t_pengajuan
         SET status_pengembalian = 'Diminta Kembali', tgl_minta_kembali = NOW()
         WHERE id = ?`,
        [req.params.id]
      );
      return res.json({ message: 'Permintaan pengembalian alat telah dikirim!' });
    }

    let statusPengembalian = 'Belum Diambil';
    let statusJadwal = 'aktif';
    if (status === 'Terambil' || status === 'Approved') statusPengembalian = 'Masih Pakai';
    if (status === 'Selesai') { statusPengembalian = 'Selesai'; statusJadwal = 'selesai'; }
    if (status === 'Decline') { statusPengembalian = 'Belum Diambil'; statusJadwal = 'batal'; }

    await db.query(
      `UPDATE t_pengajuan
       SET status = ?, status_pengembalian = ?, alasan_decline = ?
       WHERE id = ?`,
      [status, statusPengembalian, alasan_decline || null, req.params.id]
    );
    await db.query(
      `UPDATE t_jadwal SET status_jadwal = ? WHERE pengajuan_id = ?`,
      [statusJadwal, req.params.id]
    );
    res.json({ message: 'Status transaksi diperbarui' });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// UPDATE PER ITEM: Update status kembali & keterangan/foto kerusakan pada history-detail.html
router.put('/:id/item/:detailId', async (req, res) => {
  try {
    const { status_item, is_rusak, keterangan_kerusakan, foto_kerusakan } = req.body;
    const tglKembaliClause = status_item === 'dikembalikan' ? 'NOW()' : 'NULL';
    await db.query(
      `UPDATE t_pengajuan_detail
       SET status_item = ?,
           is_rusak = ?,
           keterangan_kerusakan = ?,
           foto_kerusakan = ?,
           tgl_dikembalikan = ${tglKembaliClause}
       WHERE id = ? AND pengajuan_id = ?`,
      [
        status_item || 'dipinjam',
        is_rusak ? 1 : 0,
        keterangan_kerusakan || null,
        foto_kerusakan || null,
        req.params.detailId,
        req.params.id
      ]
    );
    res.json({ message: 'Data kondisi/kerusakan alat disimpan' });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// DELETE: Hapus transaksi
router.delete('/:id', async (req, res) => {
  try {
    await db.query(`DELETE FROM t_pengajuan WHERE id = ?`, [req.params.id]);
    res.json({ message: 'Transaksi dihapus' });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

module.exports = router;
