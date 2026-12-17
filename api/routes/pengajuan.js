const express = require('express');
const crypto = require('crypto');
const db = require('../config/db');
const { requireAuth } = require('../middleware/auth');

const router = express.Router();
router.use(requireAuth);
const OTP_TTL_MINUTES = 10;
const validEmail = value => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(value || '').trim());
const toDateTime = value => {
  const text = String(value || '').trim().replace('T', ' ');
  return /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(?::\d{2})?$/.test(text)
    ? `${text.length === 16 ? `${text}:00` : text}`
    : null;
};

async function getOwner(userId, executor = db) {
  const [rows] = await executor.execute(
    "SELECT id_user,nama,email,no_wa,role FROM users WHERE id_user=? AND role IN ('siswa','alumni') LIMIT 1",
    [userId]
  );
  return rows[0] || null;
}

router.post('/send-otp', async (req, res, next) => {
  try {
    const owner = await getOwner(req.auth.user_id);
    const email = String(req.body.email || '').trim().toLowerCase();
    if (!owner) return res.status(401).json({ error: 'Akun peminjam tidak valid.' });
    if (!validEmail(email) || email.toLowerCase() !== String(owner.email || '').toLowerCase()) {
      return res.status(400).json({ error: 'Gunakan email yang terdaftar pada akun Student.' });
    }
    const otp = String(crypto.randomInt(0, 1000000)).padStart(6, '0');
    await db.execute(
      'INSERT INTO t_otp_verifikasi (email,kode_otp,expired_at,is_used) VALUES (?,?,DATE_ADD(NOW(),INTERVAL ? MINUTE),0)',
      [email, otp, OTP_TTL_MINUTES]
    );
    const response = { message: 'Kode verifikasi dibuat dan berlaku 10 menit.' };
    if (process.env.NODE_ENV !== 'production') response.kode_otp_demo = otp;
    res.json(response);
  } catch (error) { next(error); }
});

router.post('/verify-otp', async (req, res, next) => {
  try {
    const owner = await getOwner(req.auth.user_id);
    const email = String(req.body.email || '').trim().toLowerCase();
    const code = String(req.body.kode_otp || '').trim();
    if (!owner || email.toLowerCase() !== String(owner.email || '').toLowerCase()) {
      return res.status(400).json({ verified: false, error: 'Email tidak cocok dengan akun.' });
    }
    if (!/^\d{6}$/.test(code)) return res.status(400).json({ verified: false, error: 'Kode OTP harus enam digit.' });
    const [rows] = await db.execute(
      'SELECT id_otp FROM t_otp_verifikasi WHERE email=? AND kode_otp=? AND is_used=0 AND expired_at>=NOW() ORDER BY id_otp DESC LIMIT 1',
      [email, code]
    );
    if (!rows.length) return res.json({ verified: false });
    res.json({ verified: true });
  } catch (error) { next(error); }
});

router.get('/', async (req, res, next) => {
  try {
    const [rows] = await db.execute(
      `SELECT p.id_pengajuan,p.kode_pengajuan,p.nama_peminjam AS nama,p.kelas,p.no_wa,
              p.alasan_pinjam AS alasan_peminjaman,p.tgl_pengajuan,p.status_verifikasi,
              p.catatan_toolman
       FROM t_pengajuan p WHERE p.id_user=? ORDER BY p.tgl_pengajuan DESC`,
      [req.auth.user_id]
    );
    for (const row of rows) {
      const [items] = await db.execute(
        `SELECT d.id_detail,d.id_alat AS alat_id,d.jumlah,d.jadwal_mulai AS tgl_ambil,
                d.jadwal_selesai AS tgl_kembali,d.subtotal,a.nama_alat,k.nama_kategori
         FROM t_pengajuan_detail d JOIN m_alat a USING(id_alat)
         JOIN m_kategori k USING(id_kategori) WHERE d.id_pengajuan=? ORDER BY d.id_detail`,
        [row.id_pengajuan]
      );
      row.items = items;
    }
    res.json(rows);
  } catch (error) { next(error); }
});

router.post('/', async (req, res, next) => {
  let connection;
  try {
    const owner = await getOwner(req.auth.user_id);
    if (!owner) return res.status(401).json({ error: 'Akun peminjam tidak valid.' });
    const kelas = String(req.body.kelas || '').trim();
    const alasan = String(req.body.alasan_peminjaman || '').trim();
    const email = String(req.body.email || '').trim().toLowerCase();
    const otp = String(req.body.kode_otp || '').trim();
    const items = req.body.items;
    if (!kelas || !alasan || !validEmail(email)) return res.status(400).json({ error: 'Lengkapi kelas, email akun, dan alasan peminjaman.' });
    if (email !== String(owner.email || '').toLowerCase()) return res.status(400).json({ error: 'Email harus sesuai akun yang sedang login.' });
    if (otp.length !== 6 || [...otp].some(char => char < '0' || char > '9')) return res.status(400).json({ error: 'Verifikasi email terlebih dahulu.' });
    if (!Array.isArray(items) || !items.length) return res.status(400).json({ error: 'Pilih minimal satu alat.' });

    const normalized = items.map(item => ({
      id_alat: Number(item.alat_id),
      jumlah: Number(item.jumlah || 1),
      mulai: toDateTime(item.tgl_ambil),
      selesai: toDateTime(item.tgl_kembali)
    }));
    if (normalized.some(x => !Number.isInteger(x.id_alat) || x.id_alat < 1 || !Number.isInteger(x.jumlah) || x.jumlah < 1 || !x.mulai || !x.selesai || new Date(x.selesai) <= new Date(x.mulai))) {
      return res.status(400).json({ error: 'Data alat, jumlah, atau jadwal tidak valid.' });
    }

    connection = await db.getConnection();
    await connection.beginTransaction();
    const [otpRows] = await connection.execute(
      'SELECT id_otp FROM t_otp_verifikasi WHERE email=? AND kode_otp=? AND is_used=0 AND expired_at>=NOW() ORDER BY id_otp DESC LIMIT 1 FOR UPDATE',
      [email, otp]
    );
    if (!otpRows.length) {
      await connection.rollback();
      return res.status(400).json({ error: 'Kode OTP tidak valid atau sudah kedaluwarsa.' });
    }
    await connection.execute('UPDATE t_otp_verifikasi SET is_used=1 WHERE id_otp=?', [otpRows[0].id_otp]);
    const code = crypto.randomInt(10000000000, 100000000000).toString();
    const [application] = await connection.execute(
      `INSERT INTO t_pengajuan (kode_pengajuan,id_user,nama_peminjam,kelas,no_wa,alasan_pinjam,tgl_pengajuan,status_verifikasi)
       VALUES (?,?,?,?,?,?,NOW(),'pending')`,
      [code, owner.id_user, owner.nama, kelas, owner.no_wa || '-', alasan]
    );
    let total = 0;
    for (const item of normalized) {
      const [tools] = await connection.execute('SELECT id_alat,harga_sewa FROM m_alat WHERE id_alat=? FOR UPDATE', [item.id_alat]);
      if (!tools.length) throw Object.assign(new Error(`Alat ${item.id_alat} tidak ditemukan.`), { status: 400 });
      const subtotal = owner.role === 'alumni' ? Number(tools[0].harga_sewa) * item.jumlah : 0;
      total += subtotal;
      await connection.execute(
        'INSERT INTO t_pengajuan_detail (id_pengajuan,id_alat,jadwal_mulai,jadwal_selesai,jumlah,subtotal) VALUES (?,?,?,?,?,?)',
        [application.insertId, item.id_alat, item.mulai, item.selesai, item.jumlah, subtotal]
      );
      await connection.execute(
        "INSERT INTO t_jadwal (id_alat,id_pengajuan,jadwal_mulai,jadwal_selesai,status_jadwal) VALUES (?,?,?,?,'booking')",
        [item.id_alat, application.insertId, item.mulai, item.selesai]
      );
    }
    if (owner.role === 'alumni') {
      await connection.execute(
        "INSERT INTO t_tagihan (id_pengajuan,total_bayar,batas_pembayaran,status_pembayaran) VALUES (?,?,DATE_ADD(NOW(),INTERVAL 24 HOUR),'belum_bayar')",
        [application.insertId, total]
      );
    }
    await connection.commit();
    res.status(201).json({ message: 'Pengajuan tercatat dan menunggu verifikasi.', id_pengajuan: application.insertId, kode_pengajuan: code, total_bayar: owner.role === 'alumni' ? total : null });
  } catch (error) {
    if (connection) await connection.rollback();
    next(error);
  } finally { if (connection) connection.release(); }
});

router.put('/:id', async (req, res, next) => {
  try {
    const kelas = String(req.body.kelas || '').trim();
    const alasan = String(req.body.alasan_peminjaman || '').trim();
    if (!kelas || !alasan) return res.status(400).json({ error: 'Kelas dan alasan wajib diisi.' });
    const [result] = await db.execute(
      "UPDATE t_pengajuan SET kelas=?,alasan_pinjam=? WHERE id_pengajuan=? AND id_user=? AND status_verifikasi='pending'",
      [kelas, alasan, req.params.id, req.auth.user_id]
    );
    if (!result.affectedRows) return res.status(404).json({ error: 'Pengajuan pending milik akun ini tidak ditemukan.' });
    res.json({ message: 'Pengajuan diperbarui.' });
  } catch (error) { next(error); }
});

router.delete('/:id', async (req, res, next) => {
  let connection;
  try {
    connection = await db.getConnection();
    await connection.beginTransaction();
    const [applications] = await connection.execute(
      "SELECT id_pengajuan FROM t_pengajuan WHERE id_pengajuan=? AND id_user=? AND status_verifikasi='pending' FOR UPDATE",
      [req.params.id, req.auth.user_id]
    );
    if (!applications.length) {
      await connection.rollback();
      return res.status(404).json({ error: 'Pengajuan pending milik akun ini tidak ditemukan.' });
    }
    const id = applications[0].id_pengajuan;
    await connection.execute('DELETE FROM t_tagihan WHERE id_pengajuan=?', [id]);
    await connection.execute('DELETE FROM t_jadwal WHERE id_pengajuan=?', [id]);
    await connection.execute('DELETE FROM t_pengajuan_detail WHERE id_pengajuan=?', [id]);
    const [result] = await connection.execute(
      "DELETE FROM t_pengajuan WHERE id_pengajuan=? AND id_user=? AND status_verifikasi='pending'",
      [id, req.auth.user_id]
    );
    if (!result.affectedRows) throw new Error('Pengajuan berubah saat proses penghapusan.');
    await connection.commit();
    res.json({ message: 'Pengajuan dan item jadwal terkait dihapus.' });
  } catch (error) {
    if (connection) await connection.rollback();
    next(error);
  } finally { if (connection) connection.release(); }
});

module.exports = router;
