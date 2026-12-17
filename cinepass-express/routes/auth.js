const express = require('express');
const crypto = require('crypto');
const jwt = require('jsonwebtoken');
const router = express.Router();
const db = require('../db');
const {
  JWT_SECRET,
  JWT_EXPIRES_IN,
  TOKEN_COOKIE,
  requireApiRole
} = require('../middleware/auth');

const SESSION_HOURS = 12;

function hashPassword(password) {
  const salt = crypto.randomBytes(16).toString('hex');
  const hash = crypto.scryptSync(password, salt, 64).toString('hex');
  return `${salt}:${hash}`;
}

function verifyPassword(password, stored) {
  if (!stored || !stored.includes(':')) return false;
  const [salt, keyHex] = stored.split(':');
  const derived = crypto.scryptSync(password, salt, 64);
  const storedBuf = Buffer.from(keyHex, 'hex');
  if (derived.length !== storedBuf.length) return false;
  return crypto.timingSafeEqual(derived, storedBuf);
}

async function ensureDefaultToolman() {
  const email = 'toolman@cinepass.sch.id';
  const [rows] = await db.query(`SELECT id, password_hash FROM users WHERE email = ? LIMIT 1`, [email]);
  if (rows.length === 0) {
    await db.query(
      `INSERT INTO users (nama_lengkap, email, password_hash, role, no_identitas, kelas_angkatan)
       VALUES ('Staf Toolman TeFa', ?, ?, 'toolman', 'NIP-198801', 'TeFa Perfilman')`,
      [email, hashPassword('toolman123')]
    );
  } else if (!rows[0].password_hash || !rows[0].password_hash.includes(':')) {
    await db.query(
      `UPDATE users SET password_hash = ? WHERE id = ?`,
      [hashPassword('toolman123'), rows[0].id]
    );
  }
}

async function issueJwtSession(res, { user_id = null, role, nama = null, email = null, kartu_identitas = null }) {
  const jti = crypto.randomBytes(32).toString('hex');

  // Khusus Alumni: simpan foto kartu identitas di DB agar payload JWT tetap kecil & cepat
  if (kartu_identitas) {
    await db.query(
      `INSERT INTO t_sessions (token, user_id, role, nama, email, kartu_identitas, expired_at)
       VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? HOUR))`,
      [jti, user_id, role, nama, email, kartu_identitas, SESSION_HOURS]
    );
  }

  const token = jwt.sign(
    {
      jti,
      user_id,
      role,
      nama,
      email,
      has_kartu: Boolean(kartu_identitas)
    },
    JWT_SECRET,
    { expiresIn: JWT_EXPIRES_IN }
  );

  res.setHeader(
    'Set-Cookie',
    `${TOKEN_COOKIE}=${token}; HttpOnly; SameSite=Lax; Path=/; Max-Age=${SESSION_HOURS * 3600}`
  );
  return token;
}

function clearSessionCookie(res) {
  res.setHeader('Set-Cookie', `${TOKEN_COOKIE}=; HttpOnly; SameSite=Lax; Path=/; Max-Age=0`);
}

// LOGIN 1: STUDENT (Kode 5 digit, default di DB: 11111)
router.post('/student', async (req, res) => {
  try {
    const code = String(req.body.code || '').trim();
    if (!/^\d{5}$/.test(code)) {
      return res.status(400).json({ error: 'Kode verifikasi harus 5 digit angka.' });
    }
    const [rows] = await db.query(
      `SELECT nilai FROM m_pengaturan_akses WHERE kunci = 'kode_student' LIMIT 1`
    );
    const validCode = rows.length > 0 ? rows[0].nilai : '11111';
    if (code !== validCode) {
      return res.status(401).json({ error: 'Kode verifikasi tidak valid. Hubungi Toolman.' });
    }

    const token = await issueJwtSession(res, { role: 'student', nama: 'Peserta Didik' });
    res.json({
      message: 'Login Student berhasil',
      role: 'student',
      token,
      redirect: '/form-ajuan.html'
    });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// LOGIN 2: ALUMNI (Upload 1 foto Kartu Pelajar / Halaman Identitas Buku Saku)
router.post('/alumni', async (req, res) => {
  try {
    const { foto_kartu, file_name } = req.body;
    const isAllowedExt = /\.(jpe?g|png|heic|heif|webp)$/i.test(String(file_name || ''));
    const isValidDataUrl = typeof foto_kartu === 'string' && /^data:(image\/|application\/octet-stream;base64,)/.test(foto_kartu);

    if (!foto_kartu || !isValidDataUrl || (!foto_kartu.startsWith('data:image/') && !isAllowedExt)) {
      return res.status(400).json({ error: 'Upload 1 file foto berformat jpg, png, atau heic.' });
    }
    if (foto_kartu.length > 10 * 1024 * 1024) {
      return res.status(400).json({ error: 'Ukuran foto maksimal sekitar 7 MB.' });
    }

    const token = await issueJwtSession(res, {
      role: 'alumni',
      nama: 'Alumni',
      kartu_identitas: foto_kartu
    });
    res.json({
      message: 'Login Alumni berhasil',
      role: 'alumni',
      token,
      redirect: '/form-ajuan.html'
    });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// LOGIN 3: TOOLMAN
router.post('/toolman', async (req, res) => {
  try {
    const email = String(req.body.email || '').trim().toLowerCase();
    const password = String(req.body.password || '');
    if (!email || !password) {
      return res.status(400).json({ error: 'Email dan password wajib diisi.' });
    }

    const [rows] = await db.query(
      `SELECT id, nama_lengkap, email, password_hash, role
       FROM users WHERE LOWER(email) = ? AND role = 'toolman' LIMIT 1`,
      [email]
    );
    if (rows.length === 0 || !verifyPassword(password, rows[0].password_hash)) {
      return res.status(401).json({ error: 'Email atau password Toolman salah.' });
    }

    const token = await issueJwtSession(res, {
      user_id: rows[0].id,
      role: 'toolman',
      nama: rows[0].nama_lengkap,
      email: rows[0].email
    });
    res.json({
      message: 'Login Toolman berhasil',
      role: 'toolman',
      token,
      redirect: '/dashboard.html'
    });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// CEK SESSION AKTIF
router.get('/me', (req, res) => {
  if (!req.session) {
    return res.status(401).json({ authenticated: false });
  }
  res.json({
    authenticated: true,
    role: req.session.role,
    nama: req.session.nama,
    email: req.session.email,
    has_kartu: Boolean(req.session.has_kartu)
  });
});

// LOGOUT
router.post('/logout', async (req, res) => {
  try {
    const oldRole = req.session ? req.session.role : null;
    if (req.session && req.session.jti) {
      await db.query(`DELETE FROM t_sessions WHERE token = ?`, [req.session.jti]);
    }
    clearSessionCookie(res);
    res.json({
      message: 'Berhasil logout',
      redirect: oldRole === 'toolman' ? '/toolman-login.html' : '/login.html'
    });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

// Ubah kode Student (hanya Toolman)
router.put('/kode-student', requireApiRole(['toolman']), async (req, res) => {
  try {
    const kodeBaru = String(req.body.kode || '').trim();
    if (!/^\d{5}$/.test(kodeBaru)) {
      return res.status(400).json({ error: 'Kode Student harus 5 digit angka.' });
    }
    await db.query(
      `INSERT INTO m_pengaturan_akses (kunci, nilai, keterangan)
       VALUES ('kode_student', ?, 'Kode verifikasi 5 digit Peserta Didik')
       ON DUPLICATE KEY UPDATE nilai = VALUES(nilai)`,
      [kodeBaru]
    );
    res.json({ message: 'Kode akses Student diperbarui.', kode: kodeBaru });
  } catch (err) {
    res.status(500).json({ error: err.message });
  }
});

module.exports = router;
module.exports.ensureDefaultToolman = ensureDefaultToolman;
