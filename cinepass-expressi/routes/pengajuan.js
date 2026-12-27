const express = require('express');
const router = express.Router();
const db = require('../db');

// Kirim OTP Email (tersimpan di t_otp_verifikasi)
router.post('/send-otp', async (req, res) => {
  try {
    const email = (req.body.email || '').trim();
    if (!email) return res.status(400).json({ error: 'Email wajib diisi' });
    const kode = String(Math.floor(100000 + Math.random() * 900000));
    await db.query(
      `INSERT INTO t_otp_verifikasi (email, kode_otp, expired_at)
       VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE))`,
      [email, kode]
    );
    res.json({ message: 'Kode OTP berhasil dibuat', kode_otp_demo: kode });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// Verifikasi OTP Email
router.post('/verify-otp', async (req, res) => {
  try {
    const { email, kode_otp } = req.body;
    const [rows] = await db.query(
      `SELECT id FROM t_otp_verifikasi
       WHERE email = ? AND kode_otp = ? AND is_used = 0 AND expired_at >= NOW()
       ORDER BY id DESC LIMIT 1`,
      [email, kode_otp]
    );
    if (rows.length === 0) return res.json({ verified: false });
    await db.query(`UPDATE t_otp_verifikasi SET is_used = 1 WHERE id = ?`, [rows[0].id]);
    res.json({ verified: true });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// READ: Ambil daftar / cari pengajuan sesuai role session
router.get('/', async (req, res) => {
  try {
    const search = (req.query.search || '').trim();
    const activeRole = req.session.role === 'alumni' ? 'Alumni' : 'Student';

    const [rows] = await db.query(
      `SELECT * FROM t_pengajuan
       WHERE role = ? AND (kode_ajuan LIKE ? OR nama LIKE ? OR kelas LIKE ? OR email LIKE ?)
       ORDER BY created_at DESC`,
      [activeRole, `%${search}%`, `%${search}%`, `%${search}%`, `%${search}%`]
    );

    for (const row of rows) {
      if (activeRole === 'Student') {
        row.bukti_pembayaran = null;
        row.total_harga = null;
        row.tagihan = null;
      } else {
        const [tagRows] = await db.query(
          `SELECT status_tagihan, batas_waktu_24jam FROM t_tagihan WHERE pengajuan_id = ? LIMIT 1`,
          [row.id]
        );
        row.tagihan = tagRows[0] || null;
      }

      const [items] = await db.query(
        `SELECT pd.*, a.nama_alat, a.gambar, k.nama_kategori
         FROM t_pengajuan_detail pd
         JOIN m_alat a ON pd.alat_id = a.id
         JOIN m_kategori k ON a.kategori_id = k.id
         WHERE pd.pengajuan_id = ?`,
        [row.id]
      );
      row.items = activeRole === 'Student'
        ? items.map(({ harga_satuan, ...rest }) => rest)
        : items;
    }
    res.json(rows);
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// CREATE: Tambah pengajuan baru (tanpa upload bukti bayar di tahap ini)
router.post('/', async (req, res) => {
  const conn = await db.getConnection();
  try {
    const { nama, kelas, email, alasan_peminjaman, items, email_verified } = req.body;

    if (!nama || !kelas || !email || !alasan_peminjaman) {
      return res.status(400).json({ error: 'Semua kolom form wajib diisi.' });
    }
    if (!Array.isArray(items) || items.length === 0) {
      return res.status(400).json({ error: 'Pilih minimal 1 alat.' });
    }

    await conn.beginTransaction();

    const finalRole = req.session.role === 'alumni' ? 'Alumni' : 'Student';
    const kode_ajuan = String(Math.floor(10000000000 + Math.random() * 89999999999));

    const [uRows] = await conn.query(`SELECT id FROM users WHERE email = ? LIMIT 1`, [email]);
    const user_id = uRows.length > 0 ? uRows[0].id : null;

    let totalHarga = 0;
    const detailPayloads = [];
    for (const item of items) {
      const [aRows] = await conn.query(`SELECT harga_sewa FROM m_alat WHERE id = ?`, [item.alat_id]);
      const hargaSatuan = finalRole === 'Alumni' && aRows[0] ? Number(aRows[0].harga_sewa) : 0;
      const qty = Number(item.jumlah || 1);
      totalHarga += hargaSatuan * qty;
      detailPayloads.push({
        alat_id: item.alat_id,
        jumlah: qty,
        harga_satuan: hargaSatuan,
        tgl_ambil: item.tgl_ambil || '2026-01-09 07:00:00',
        tgl_kembali: item.tgl_kembali || '2026-01-09 18:00:00'
      });
    }

    const [ins] = await conn.query(
      `INSERT INTO t_pengajuan
        (kode_ajuan, user_id, nama, kelas, email, role, alasan_peminjaman, status, status_pengembalian, total_harga, bukti_pembayaran, email_verified)
       VALUES (?, ?, ?, ?, ?, ?, ?, 'Diajukan', 'Belum Diambil', ?, NULL, ?)`,
      [kode_ajuan, user_id, nama, kelas, email, finalRole, alasan_peminjaman, totalHarga, email_verified ? 1 : 0]
    );

    for (const d of detailPayloads) {
      await conn.query(
        `INSERT INTO t_pengajuan_detail (pengajuan_id, alat_id, jumlah, harga_satuan, tgl_ambil, tgl_kembali, status_item)
         VALUES (?, ?, ?, ?, ?, ?, 'dipinjam')`,
        [ins.insertId, d.alat_id, d.jumlah, d.harga_satuan, d.tgl_ambil, d.tgl_kembali]
      );
      await conn.query(
        `INSERT INTO t_jadwal (pengajuan_id, alat_id, jenis_jadwal, keterangan, waktu_mulai, waktu_selesai, jumlah_unit, status_jadwal)
         VALUES (?, ?, 'sewa_alat', ?, ?, ?, ?, 'aktif')`,
        [ins.insertId, d.alat_id, `Pengajuan ${nama}`, d.tgl_ambil, d.tgl_kembali, d.jumlah]
      );
    }

    if (finalRole === 'Alumni') {
      await conn.query(
        `INSERT INTO t_tagihan (pengajuan_id, nominal_tagihan, batas_waktu_24jam, status_tagihan, bukti_transfer)
         VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR), 'Menunggu Pembayaran', NULL)`,
        [ins.insertId, totalHarga]
      );
    }

    await conn.commit();
    res.status(201).json({
      message: 'Pengajuan berhasil dibuat',
      id: ins.insertId,
      kode_ajuan,
      total_harga: finalRole === 'Alumni' ? totalHarga : null
    });
  } catch (err) {
    await conn.rollback();
    res.status(500).json({ error: err.message });
  } finally {
    conn.release();
  }
});

// UPDATE: Edit data form pengajuan (hanya saat status masih Diajukan)
router.put('/:id', async (req, res) => {
  try {
    const { nama, kelas, email, alasan_peminjaman } = req.body;
    const [cek] = await db.query(`SELECT status, role FROM t_pengajuan WHERE id = ?`, [req.params.id]);
    if (cek.length === 0) return res.status(404).json({ error: 'Pengajuan tidak ditemukan' });

    const activeRole = req.session.role === 'alumni' ? 'Alumni' : 'Student';
    if (cek[0].role !== activeRole) {
      return res.status(403).json({ error: 'Akses ditolak untuk pengajuan ini.' });
    }
    if (cek[0].status !== 'Diajukan') {
      return res.status(400).json({ error: 'Hanya pengajuan berstatus Diajukan yang dapat diubah.' });
    }
    await db.query(
      `UPDATE t_pengajuan SET nama=?, kelas=?, email=?, alasan_peminjaman=? WHERE id=?`,
      [nama, kelas, email, alasan_peminjaman, req.params.id]
    );
    res.json({ message: 'Data form berhasil diubah!' });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// UPDATE BUKTI PEMBAYARAN (KHUSUS ALUMNI — dari halaman pengajuan.html)
router.put('/:id/bukti', async (req, res) => {
  const conn = await db.getConnection();
  try {
    if (req.session.role !== 'alumni') {
      return res.status(403).json({ error: 'Upload bukti pembayaran hanya untuk Alumni.' });
    }
    const { bukti_pembayaran } = req.body;
    if (!bukti_pembayaran || typeof bukti_pembayaran !== 'string' || !bukti_pembayaran.startsWith('data:image/')) {
      return res.status(400).json({ error: 'Pilih file gambar bukti pembayaran terlebih dahulu.' });
    }

    const [cek] = await conn.query(`SELECT id, role, status, total_harga FROM t_pengajuan WHERE id = ?`, [req.params.id]);
    if (cek.length === 0) return res.status(404).json({ error: 'Pengajuan tidak ditemukan.' });
    if (cek[0].role !== 'Alumni') {
      return res.status(403).json({ error: 'Hanya pengajuan Alumni yang memiliki bukti pembayaran.' });
    }

    await conn.beginTransaction();
    await conn.query(
      `UPDATE t_pengajuan SET bukti_pembayaran = ? WHERE id = ?`,
      [bukti_pembayaran, req.params.id]
    );
    await conn.query(
      `INSERT INTO t_tagihan (pengajuan_id, nominal_tagihan, batas_waktu_24jam, status_tagihan, bukti_transfer)
       VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR), 'Menunggu Verifikasi', ?)
       ON DUPLICATE KEY UPDATE status_tagihan = 'Menunggu Verifikasi', bukti_transfer = VALUES(bukti_transfer)`,
      [req.params.id, cek[0].total_harga || 0, bukti_pembayaran]
    );
    await conn.commit();

    res.json({ message: 'Bukti pembayaran berhasil diupload dan menunggu verifikasi!' });
  } catch (err) {
    await conn.rollback();
    res.status(500).json({ error: err.message });
  } finally {
    conn.release();
  }
});

// DELETE: Hapus pengajuan
router.delete('/:id', async (req, res) => {
  try {
    const activeRole = req.session.role === 'alumni' ? 'Alumni' : 'Student';
    await db.query(`DELETE FROM t_pengajuan WHERE id=? AND role=?`, [req.params.id, activeRole]);
    res.json({ message: 'Ajuan berhasil dihapus!' });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

module.exports = router;
