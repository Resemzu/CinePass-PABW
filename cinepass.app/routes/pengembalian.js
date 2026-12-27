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
  limits: { fileSize: 5 * 1024 * 1024, files: 1 },
  fileFilter: (_req, file, done) => {
    if (file.mimetype.startsWith('image/')) return done(null, true);
    const err = new Error('Tipe file harus gambar');
    err.code = 'LIMIT_MIME_TYPE';
    return done(err);
  }
});

// Wrapper multer: error validasi (ukuran/tipe/field) harus berupa JSON 400/413,
// bukan halaman HTML 500 dari error handler Express.
const uploadReturnPhoto = (req, res, next) => {
  upload.single('foto')(req, res, (err) => {
    if (!err) return next();
    if (err.code === 'LIMIT_FILE_SIZE') {
      return res.status(413).json({ error: 'Ukuran foto maksimal 5 MB.' });
    }
    if (err.code === 'LIMIT_UNEXPECTED_FILE' || err.code === 'LIMIT_FILE_COUNT') {
      return res.status(400).json({ error: 'Kirim satu foto pada field "foto".' });
    }
    if (err.code === 'LIMIT_MIME_TYPE') {
      return res.status(400).json({ error: 'Tipe foto harus gambar (JPG/PNG/GIF/WebP).' });
    }
    return res.status(400).json({ error: 'Gagal mengupload foto: ' + err.message });
  });
};

// Skema base utama memakai tanggal DATE dan waktu TIME; frontend mengirim nilai terpisah.
function parseDateOnly(value) {
  return /^\d{4}-\d{2}-\d{2}$/.test(String(value || '')) ? String(value) : null;
}

function parseTimeOnly(value) {
  const m = String(value || '').trim().match(/^(\d{2}:\d{2})(?::\d{2})?$/);
  return m ? m[1] : null;
}

// ---------------- PENGEMBALIAN ----------------

router.post('/', uploadReturnPhoto, async (req, res, next) => {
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

router.get('/', async (req, res, next) => {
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

router.put('/:id', async (req, res, next) => {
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

router.delete('/:id', async (req, res, next) => {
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
