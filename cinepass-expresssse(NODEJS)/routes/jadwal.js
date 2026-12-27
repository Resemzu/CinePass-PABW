const express = require('express');
const db = require('../db');

const router = express.Router();

// Skema base utama memakai waktu DATETIME; frontend mengirim datetime-local
// ("YYYY-MM-DDTHH:mm") atau "YYYY-MM-DD HH:mm:ss".
const toDateTime = (date, time) => `${date} ${String(time || '00:00:00').slice(0, 8)}`;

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

// ---------------- JADWAL ----------------

router.post('/', async (req, res, next) => {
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

router.get('/', async (req, res, next) => {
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

router.put('/:id', async (req, res, next) => {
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

router.delete('/:id', async (req, res, next) => {
  try {
    const [result] = await db.query('DELETE FROM t_jadwal WHERE id = ?', [req.params.id]);
    if (!result.affectedRows) return res.status(404).json({ error: 'Jadwal tidak ditemukan.' });
    res.json({ message: 'Jadwal dihapus.' });
  } catch (error) {
    next(error);
  }
});

module.exports = router;
