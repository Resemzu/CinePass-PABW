const crypto = require('crypto');
const jwt = require('jsonwebtoken');

const LOGIN_CODE = String(process.env.STUDENT_LOGIN_CODE || '11111');
const JWT_ISSUER = 'cinepass-api';
const JWT_AUDIENCE = 'cinepass-client';
// In development, keep a strong random secret for this process; configure JWT_SECRET in .env for stable sessions.
const JWT_SECRET = process.env.JWT_SECRET || crypto.randomBytes(48).toString('hex');

function issueToken(user) {
  return jwt.sign({ role: 'student', user_id: Number(user.id_user), name: user.nama, email: user.email }, JWT_SECRET, {
    algorithm: 'HS256',
    expiresIn: '8h',
    issuer: JWT_ISSUER,
    audience: JWT_AUDIENCE
  });
}

function requireAuth(req, res, next) {
  const header = String(req.headers.authorization || '');
  const match = /^Bearer\s+(.+)$/i.exec(header);
  if (!match) return res.status(401).json({ error: 'Silakan login terlebih dahulu.' });
  try {
    req.auth = jwt.verify(match[1], JWT_SECRET, {
      algorithms: ['HS256'],
      issuer: JWT_ISSUER,
      audience: JWT_AUDIENCE
    });
    next();
  } catch (_error) {
    return res.status(401).json({ error: 'Token tidak valid atau sudah kedaluwarsa. Silakan login kembali.' });
  }
}

const router = require('express').Router();
router.post('/login', async (req, res, next) => {
  if (String(req.body?.code || '') !== LOGIN_CODE) return res.status(401).json({ error: 'Kode login tidak valid.' });
  try {
    const db = require('../config/db');
    const demoUserId = Number(process.env.DEMO_USER_ID || 1);
    const [users] = await db.execute("SELECT id_user,nama,email,role FROM users WHERE id_user=? AND role IN ('siswa','alumni') LIMIT 1", [demoUserId]);
    if (!users.length) return res.status(503).json({ error: 'Akun demo student tidak ditemukan.' });
    const user = users[0];
    const token = issueToken(user);
    res.json({ token, token_type: 'Bearer', expires_in: 28800, user: { id: user.id_user, name: user.nama, role: 'student' } });
  } catch (error) { next(error); }
});
router.post('/logout', requireAuth, (_req, res) => {
  res.json({ message: 'Logout berhasil. Hapus token dari penyimpanan client.' });
});
router.get('/me', requireAuth, (req, res) => res.json({ user: { id: req.auth.user_id, name: req.auth.name, email: req.auth.email, role: req.auth.role } }));

module.exports = { router, requireAuth };
