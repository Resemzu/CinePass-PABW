const express = require('express');
const db = require('../db');
const multer = require('multer');
const path = require('path');
const fs = require('fs');

const router = express.Router();

// Foto kerusakan disimpan di public/uploads/returns dan dipertahankan 5 MB per file.
const returnPhotos = path.join(__dirname, '..', 'public', 'uploads', 'returns');
fs.mkdirSync(returnPhotos, { recursive: true });
const upload = multer({
  storage: multer.diskStorage({
    destination: (_req, _file, done) => done(null, returnPhotos),
    filename: (_req, file, done) => done(
      null,
      `${Date.now()}-${Math.random().toString(36).slice(2)}${path.extname(file.originalname).toLowerCase()}`
    )
  }),
  limits: { fileSize: 5 * 1024 * 1024 },
  fileFilter: (_req, file, done) => done(null, file.mimetype.startsWith('image/'))
});
const uploadReturnPhoto = upload.single('foto');

// Skema base utama memakai waktu DATETIME (tgl_ambil/tgl_kembali),
// sedangkan frontend mengirim tanggal + waktu terpisah.
const toDateTime = (date, time) => `${date} ${String(time || '00:00:00').slice(0, 8)}`;

// Normalisasi input datetime-local ("YYYY-MM-DDTHH:mm") atau "YYYY-MM-DD HH:mm:ss".
function parseDateTime(value) {
  const m = String(value || '').trim().match(/^(\d{4}-\d{2}-\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?/);
  if (!m) return null;
  return `${m[1]} ${m[2]}:${m[3]}:${m[4] || '00'}`;
}

// t_jadwal.base memakai enum 'aktif' | 'selesai' | 'batal'; frontend Node memakai
// label 'booking' | 'dikembalikan' | 'batal'. Peta kedua arah supaya keduanya bersaing.
const JADWAL_IN = {
  booking: 'aktif', dipinjam: 'aktif', aktif: 'aktif', berjalan: 'aktif',
  dikembalikan: 'selesai', selesai: 'selesai', returned: 'selesai',
  batal: 'batal', cancelled: 'batal'
};
const JADWAL_OUT = {
  aktif: 'booking', selesai: 'dikembalikan', batal: 'batal'
};

// Identitas pemilik dari JWT (base tidak mengisi user_id untuk student/alumni,
// sehingga session_token/jti dipakai sebagai pemilik keranjang).
function owner(req) {
  if (!req.session) return null;
  const userId = req.session.user_id ? req.session.user_id : null;
  const token = req.session.jti ? req.session.jti : null;
  if (!userId && !token) return null;
  return { userId, token };
}

function ownerSql(o) {
  if (o.userId && o.token) return { sql: '(k.user_id = ? OR k.session_token = ?)', params: [o.userId, o.token] };
  if (o.userId) return { sql: 'k.user_id = ?', params: [o.userId] };
  return { sql: 'k.session_token = ?', params: [o.token] };
}

function parseDateOnly(value) {
  return /^\d{4}-\d{2}-\d{2}$/.test(String(value || '')) ? String(value) : null;
}

function parseTimeOnly(value) {
  const m = String(value || '').trim().match(/^(\d{2}:\d{2})(?::\d{2})?$/);
  return m ? m[1] : null;
}

// ---------------- KERANJANG ----------------

router.post('/keranjang', async (req, res, next) => {
  try {
    const o = owner(req);
    if (!o) return res.status(401).json({ error: 'Token JWT tidak ada, tidak valid, atau sudah kedaluwarsa.' });

    const { id_alat, jumlah = 1, tanggal_ambil, waktu_ambil, tanggal_kembali, waktu_kembali } = req.body;
    const alatId = Number(id_alat);
    const qty = Number(jumlah);
    const tglAmbil = parseDateOnly(tanggal_ambil);
    const tglKembali = parseDateOnly(tanggal_kembali);
    const jamAmbil = parseTimeOnly(waktu_ambil);
    const jamKembali = parseTimeOnly(waktu_kembali);

    if (!Number.isInteger(alatId) || alatId < 1) return res.status(400).json({ error: 'ID alat tidak valid.' });
    if (!tglAmbil || !tglKembali || !jamAmbil || !jamKembali) {
      return res.status(400).json({ error: 'Lengkapi tanggal dan waktu peminjaman.' });
    }
    if (!Number.isInteger(qty) || qty < 1) return res.status(400).json({ error: 'Jumlah harus angka minimal 1.' });
    if (new Date(`${tglKembali} ${jamKembali}:00`) <= new Date(`${tglAmbil} ${jamAmbil}:00`)) {
      return res.status(400).json({ error: 'Waktu kembali harus setelah waktu ambil.' });
    }

    const [alat] = await db.query('SELECT id, is_active FROM m_alat WHERE id = ? LIMIT 1', [alatId]);
    if (alat.length === 0) return res.status(404).json({ error: 'Alat tidak ditemukan.' });
    if (!alat[0].is_active) return res.status(400).json({ error: 'Alat sedang tidak tersedia.' });

    const [cart] = await db.query(
      'INSERT INTO keranjang_pinjam (user_id, session_token) VALUES (?, ?)',
      [o.userId, o.token]
    );
    await db.query(
      `INSERT INTO keranjang_pinjam_detail (keranjang_id, alat_id, jumlah, tgl_ambil, tgl_kembali)
       VALUES (?, ?, ?, ?, ?)`,
      [cart.insertId, alatId, qty, toDateTime(tglAmbil, jamAmbil), toDateTime(tglKembali, jamKembali)]
    );

    res.status(201).json({
      id_keranjang: cart.insertId,
      id: cart.insertId,
      keranjang_id: cart.insertId,
      id_alat: alatId,
      jumlah: qty,
      tanggal_ambil: tglAmbil,
      waktu_ambil: jamAmbil,
      tanggal_kembali: tglKembali,
      waktu_kembali: jamKembali
    });
  } catch (error) {
    next(error);
  }
});

router.get('/keranjang', async (req, res, next) => {
  try {
    const o = owner(req);
    if (!o) return res.status(401).json({ error: 'Token JWT tidak ada, tidak valid, atau sudah kedaluwarsa.' });
    const own = ownerSql(o);

    const [rows] = await db.query(
      `SELECT d.id AS id,
              k.id AS keranjang_id,
              d.alat_id,
              d.alat_id AS id_alat,
              d.jumlah,
              DATE_FORMAT(d.tgl_ambil, '%Y-%m-%d') AS tanggal_ambil,
              TIME_FORMAT(d.tgl_ambil, '%H:%i') AS waktu_ambil,
              DATE_FORMAT(d.tgl_kembali, '%Y-%m-%d') AS tanggal_kembali,
              TIME_FORMAT(d.tgl_kembali, '%H:%i') AS waktu_kembali,
              a.nama_alat AS nama,
              a.gambar,
              a.kondisi,
              a.harga_sewa,
              a.is_active
       FROM keranjang_pinjam k
       JOIN keranjang_pinjam_detail d ON d.keranjang_id = k.id
       JOIN m_alat a ON a.id = d.alat_id
       WHERE ${own.sql}
       ORDER BY d.id DESC`,
      own.params
    );
    rows.forEach(row => { if (req.session.role === 'student') delete row.harga_sewa; });
    res.json(rows);
  } catch (error) {
    next(error);
  }
});

router.put('/keranjang/:id', async (req, res, next) => {
  try {
    const o = owner(req);
    if (!o) return res.status(401).json({ error: 'Token JWT tidak ada, tidak valid, atau sudah kedaluwarsa.' });
    const own = ownerSql(o);

    const sets = [];
    const params = [];
    const { jumlah, tanggal_ambil, waktu_ambil, tanggal_kembali, waktu_kembali, jadwal_mulai, jadwal_selesai } = req.body;

    if (jumlah !== undefined) {
      const qty = Number(jumlah);
      if (!Number.isInteger(qty) || qty < 1) return res.status(400).json({ error: 'Jumlah harus angka minimal 1.' });
      sets.push('d.jumlah = ?');
      params.push(qty);
    }

    let mulai = null;
    let selesai = null;
    if (jadwal_mulai) {
      mulai = parseDateTime(jadwal_mulai);
      if (!mulai) return res.status(400).json({ error: 'Format waktu ambil tidak valid.' });
    }
    if (jadwal_selesai) {
      selesai = parseDateTime(jadwal_selesai);
      if (!selesai) return res.status(400).json({ error: 'Format waktu kembali tidak valid.' });
    }
    if (tanggal_ambil && waktu_ambil) {
      mulai = toDateTime(parseDateOnly(tanggal_ambil) || '', parseTimeOnly(waktu_ambil) || '00:00:00');
    }
    if (tanggal_kembali && waktu_kembali) {
      selesai = toDateTime(parseDateOnly(tanggal_kembali) || '', parseTimeOnly(waktu_kembali) || '00:00:00');
    }
    if (mulai) { sets.push('d.tgl_ambil = ?'); params.push(mulai); }
    if (selesai) { sets.push('d.tgl_kembali = ?'); params.push(selesai); }
    if (sets.length === 0) return res.status(400).json({ error: 'Tidak ada data yang diubah.' });

    params.push(req.params.id);
    const [result] = await db.query(
      `UPDATE keranjang_pinjam_detail d
       JOIN keranjang_pinjam k ON k.id = d.keranjang_id
       SET ${sets.join(', ')}
       WHERE d.id = ? AND ${own.sql}`,
      [...params, ...own.params]
    );
    if (!result.affectedRows) return res.status(404).json({ error: 'Item keranjang tidak ditemukan.' });
    res.json({ message: 'Keranjang diperbarui.' });
  } catch (error) {
    next(error);
  }
});

router.delete('/keranjang/:id', async (req, res, next) => {
  try {
    const o = owner(req);
    if (!o) return res.status(401).json({ error: 'Token JWT tidak ada, tidak valid, atau sudah kedaluwarsa.' });
    const own = ownerSql(o);

    const [rows] = await db.query(
      `SELECT d.keranjang_id
       FROM keranjang_pinjam_detail d
       JOIN keranjang_pinjam k ON k.id = d.keranjang_id
       WHERE d.id = ? AND ${own.sql}
       LIMIT 1`,
      [req.params.id, ...own.params]
    );
    if (rows.length === 0) return res.status(404).json({ error: 'Item tidak ditemukan.' });

    const keranjangId = rows[0].keranjang_id;
    await db.query('DELETE FROM keranjang_pinjam_detail WHERE id = ?', [req.params.id]);
    // Bersihkan keranjang header bila tidak ada item lagi.
    await db.query(
      `DELETE k FROM keranjang_pinjam k
       LEFT JOIN keranjang_pinjam_detail d ON d.keranjang_id = k.id
       WHERE k.id = ? AND d.id IS NULL`,
      [keranjangId]
    );
    res.json({ message: 'Item dihapus.' });
  } catch (error) {
    next(error);
  }
});

// ---------------- JADWAL ----------------

router.post('/jadwal', async (req, res, next) => {
  try {
    const {
      id_alat,
      id_pengajuan,
      jadwal_mulai,
      jadwal_selesai,
      tanggal_ambil,
      waktu_ambil,
      tanggal_kembali,
      waktu_kembali,
      status_jadwal = 'booking',
      kondisi_kembali = null
    } = req.body;

    const alatId = Number(id_alat);
    const mulai = jadwal_mulai ? parseDateTime(jadwal_mulai) : (tanggal_ambil && waktu_ambil ? toDateTime(tanggal_ambil, waktu_ambil) : null);
    const selesai = jadwal_selesai ? parseDateTime(jadwal_selesai) : (tanggal_kembali && waktu_kembali ? toDateTime(tanggal_kembali, waktu_kembali) : null);

    if (!Number.isInteger(alatId) || alatId < 1 || !mulai || !selesai) {
      return res.status(400).json({ error: 'Isi id_alat, jadwal_mulai, dan jadwal_selesai.' });
    }
    if (new Date(selesai) <= new Date(mulai)) {
      return res.status(400).json({ error: 'Waktu kembali harus setelah waktu ambil.' });
    }

    const [alat] = await db.query('SELECT id FROM m_alat WHERE id = ? AND is_active = 1 LIMIT 1', [alatId]);
    if (alat.length === 0) return res.status(404).json({ error: 'Alat tidak ditemukan atau tidak tersedia.' });

    let pengajuanId = null;
    if (id_pengajuan !== undefined && id_pengajuan !== null && id_pengajuan !== '') {
      if (!Number.isInteger(Number(id_pengajuan))) {
        return res.status(400).json({ error: 'ID Pengajuan harus berupa angka yang valid.' });
      }
      pengajuanId = Number(id_pengajuan);
      const [pengajuan] = await db.query('SELECT id FROM t_pengajuan WHERE id = ? LIMIT 1', [pengajuanId]);
      if (pengajuan.length === 0) return res.status(404).json({ error: 'Pengajuan tidak ditemukan.' });
    }

    const status = JADWAL_IN[String(status_jadwal || 'booking').toLowerCase()] || 'aktif';
    const [result] = await db.query(
      `INSERT INTO t_jadwal
        (pengajuan_id, alat_id, jenis_jadwal, keterangan, waktu_mulai, waktu_selesai, jumlah_unit, status_jadwal)
       VALUES (?, ?, 'sewa_alat', ?, ?, ?, 1, ?)`,
      [pengajuanId, alatId, kondisi_kembali, mulai, selesai, status]
    );

    res.status(201).json({
      id_jadwal: result.insertId,
      id: result.insertId,
      id_alat: alatId,
      id_pengajuan: pengajuanId,
      jadwal_mulai: mulai,
      jadwal_selesai: selesai,
      status_jadwal: JADWAL_OUT[status]
    });
  } catch (error) {
    next(error);
  }
});

router.get('/jadwal', async (req, res, next) => {
  try {
    const [rows] = await db.query(
      `SELECT j.id AS id_jadwal,
              j.id AS id,
              j.alat_id AS id_alat,
              j.pengajuan_id AS id_pengajuan,
              p.nama AS peminjam,
              p.kelas,
              DATE_FORMAT(j.waktu_mulai, '%Y-%m-%d %H:%i:%s') AS jadwal_mulai,
              DATE_FORMAT(j.waktu_selesai, '%Y-%m-%d %H:%i:%s') AS jadwal_selesai,
              j.status_jadwal,
              j.jenis_jadwal,
              j.keterangan,
              j.jumlah_unit
       FROM t_jadwal j
       LEFT JOIN t_pengajuan p ON p.id = j.pengajuan_id
       ORDER BY j.waktu_mulai ASC`
    );
    res.json(rows.map(j => ({ ...j, status_jadwal: JADWAL_OUT[j.status_jadwal] || j.status_jadwal })));
  } catch (error) {
    next(error);
  }
});

router.put('/jadwal/:id', async (req, res, next) => {
  try {
    const sets = [];
    const params = [];

    if (req.body.id_alat !== undefined) {
      const alatId = Number(req.body.id_alat);
      if (!Number.isInteger(alatId) || alatId < 1) return res.status(400).json({ error: 'ID alat tidak valid.' });
      sets.push('alat_id = ?');
      params.push(alatId);
    }
    if (req.body.id_pengajuan !== undefined) {
      if (req.body.id_pengajuan === '' || req.body.id_pengajuan === null) {
        sets.push('pengajuan_id = NULL');
      } else if (!Number.isInteger(Number(req.body.id_pengajuan))) {
        return res.status(400).json({ error: 'ID Pengajuan harus berupa angka yang valid.' });
      } else {
        sets.push('pengajuan_id = ?');
        params.push(Number(req.body.id_pengajuan));
      }
    }
    if (req.body.jadwal_mulai !== undefined) {
      const mulai = parseDateTime(req.body.jadwal_mulai);
      if (!mulai) return res.status(400).json({ error: 'Format waktu ambil tidak valid.' });
      sets.push('waktu_mulai = ?');
      params.push(mulai);
    }
    if (req.body.jadwal_selesai !== undefined) {
      const selesai = parseDateTime(req.body.jadwal_selesai);
      if (!selesai) return res.status(400).json({ error: 'Format waktu kembali tidak valid.' });
      sets.push('waktu_selesai = ?');
      params.push(selesai);
    }
    if (req.body.status_jadwal !== undefined) {
      const status = JADWAL_IN[String(req.body.status_jadwal).toLowerCase()] || 'aktif';
      sets.push('status_jadwal = ?');
      params.push(status);
    }

    if (sets.length === 0) return res.status(400).json({ error: 'Tidak ada data untuk diubah.' });

    params.push(req.params.id);
    const [result] = await db.query(
      `UPDATE t_jadwal SET ${sets.join(', ')} WHERE id = ?`,
      params
    );
    if (!result.affectedRows) return res.status(404).json({ error: 'Jadwal tidak ditemukan.' });
    res.json({ message: 'Jadwal diperbarui.' });
  } catch (error) {
    next(error);
  }
});

router.delete('/jadwal/:id', async (req, res, next) => {
  try {
    const [result] = await db.query('DELETE FROM t_jadwal WHERE id = ?', [req.params.id]);
    if (!result.affectedRows) return res.status(404).json({ error: 'Jadwal tidak ditemukan.' });
    res.json({ message: 'Jadwal dihapus.' });
  } catch (error) {
    next(error);
  }
});

// ---------------- PENGEMBALIAN ----------------

router.post('/pengembalian', uploadReturnPhoto, async (req, res, next) => {
  try {
    const { alat_id, peminjam, tanggal_kembali, waktu_kembali, kondisi, laporan_kerusakan = null } = req.body;
    const alatId = Number(alat_id);
    const tglKembali = parseDateOnly(tanggal_kembali);
    const jamKembali = parseTimeOnly(waktu_kembali);

    if (!Number.isInteger(alatId) || alatId < 1) return res.status(400).json({ error: 'ID alat tidak valid.' });
    if (!peminjam || !tglKembali || !jamKembali || !kondisi) {
      return res.status(400).json({ error: 'Lengkapi data pengembalian.' });
    }

    const [alat] = await db.query('SELECT id FROM m_alat WHERE id = ? LIMIT 1', [alatId]);
    if (alat.length === 0) return res.status(404).json({ error: 'Alat tidak ditemukan.' });

    const foto = req.file ? `/uploads/returns/${req.file.filename}` : null;
    const [result] = await db.query(
      `INSERT INTO pengembalian
        (alat_id, peminjam, tanggal_kembali, waktu_kembali, kondisi, laporan_kerusakan, catatan_toolman, foto_kerusakan)
       VALUES (?, ?, ?, ?, ?, ?, NULL, ?)`,
      [alatId, peminjam, tglKembali, jamKembali, kondisi, laporan_kerusakan, foto]
    );

    res.status(201).json({
      id_pengembalian: result.insertId,
      id: result.insertId,
      alat_id: alatId,
      peminjam,
      tanggal_kembali: tglKembali,
      waktu_kembali: jamKembali,
      kondisi,
      laporan_kerusakan,
      catatan_toolman: null,
      foto_kerusakan: foto
    });
  } catch (error) {
    next(error);
  }
});

router.get('/pengembalian', async (req, res, next) => {
  try {
    const [rows] = await db.query(
      `SELECT id_pengembalian,
              alat_id,
              peminjam,
              DATE_FORMAT(tanggal_kembali, '%Y-%m-%d') AS tanggal_kembali,
              TIME_FORMAT(waktu_kembali, '%H:%i:%s') AS waktu_kembali,
              kondisi,
              laporan_kerusakan,
              catatan_toolman,
              foto_kerusakan,
              created_at
       FROM pengembalian
       ORDER BY id_pengembalian DESC`
    );
    res.json(rows);
  } catch (error) {
    next(error);
  }
});

router.put('/pengembalian/:id', async (req, res, next) => {
  try {
    const allowed = ['kondisi', 'laporan_kerusakan'];
    const fields = allowed.filter(k => req.body[k] !== undefined);
    if (fields.length === 0) return res.status(400).json({ error: 'Tidak ada data untuk dikoreksi.' });

    const [result] = await db.query(
      `UPDATE pengembalian
       SET ${fields.map(k => `${k} = ?`).join(', ')}
       WHERE id_pengembalian = ? AND (catatan_toolman IS NULL OR TRIM(catatan_toolman) = '')`,
      [...fields.map(k => req.body[k]), req.params.id]
    );
    if (!result.affectedRows) {
      return res.status(404).json({ error: 'Laporan pending tidak ditemukan atau sudah dikonfirmasi Toolman.' });
    }
    res.json({ message: 'Koreksi laporan pending tersimpan; status tetap menunggu Toolman.' });
  } catch (error) {
    next(error);
  }
});

router.delete('/pengembalian/:id', async (req, res, next) => {
  let connection;
  try {
    connection = await db.getConnection();
    await connection.beginTransaction();

    const [reports] = await connection.query(
      `SELECT id_pengembalian,
              alat_id,
              peminjam,
              DATE_FORMAT(tanggal_kembali, '%Y-%m-%d') AS tanggal_kembali,
              TIME_FORMAT(waktu_kembali, '%H:%i:%s') AS waktu_kembali,
              kondisi,
              laporan_kerusakan,
              catatan_toolman,
              foto_kerusakan,
              created_at
       FROM pengembalian
       WHERE id_pengembalian = ?
       FOR UPDATE`,
      [req.params.id]
    );
    if (reports.length === 0) {
      await connection.rollback();
      return res.status(404).json({ error: 'Data tidak ditemukan.' });
    }
    const report = reports[0];

    // Pulihkan jadwal yang sesuai (alat + peminjam + tanggal/waktu kembali) menjadi aktif.
    const [schedules] = await connection.query(
      `SELECT j.id AS id_jadwal
       FROM t_jadwal j
       JOIN t_pengajuan p ON p.id = j.pengajuan_id
       WHERE j.alat_id = ?
         AND p.nama = ?
         AND DATE(j.waktu_selesai) = ?
         AND TIME_FORMAT(j.waktu_selesai, '%H:%i:%s') = TIME_FORMAT(?, '%H:%i:%s')
       ORDER BY j.id DESC
       LIMIT 1
       FOR UPDATE`,
      [
        report.alat_id,
        report.peminjam,
        report.tanggal_kembali,
        `${report.tanggal_kembali} ${String(report.waktu_kembali).slice(0, 8)}`
      ]
    );
    const schedule = schedules[0] || null;
    if (schedule) {
      await connection.query("UPDATE t_jadwal SET status_jadwal = 'aktif' WHERE id = ?", [schedule.id_jadwal]);
    }
    await connection.query('DELETE FROM pengembalian WHERE id_pengembalian = ?', [req.params.id]);
    await connection.commit();

    res.json({
      message: 'Laporan dihapus dan jadwal dipulihkan ke aktif.',
      id_jadwal: schedule ? schedule.id_jadwal : null,
      status_jadwal: schedule ? 'aktif' : null
    });
  } catch (error) {
    if (connection) await connection.rollback();
    next(error);
  } finally {
    if (connection) connection.release();
  }
});

module.exports = router;