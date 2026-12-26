require('dotenv').config();
const express = require('express');
const cors = require('cors');
const path = require('path');
const { attachSession, requirePageRole, requireApiRole } = require('./middleware/auth');
const authRoutes = require('./routes/auth');
const db = require('./db');

const app = express();
const publicDir = path.join(__dirname, 'public');

app.use(cors());
app.use(express.json({ limit: '20mb' }));
app.use(attachSession);

// Root mengarah ke halaman sesuai status login
app.get('/', (req, res) => {
  if (!req.session) return res.redirect('/login.html');
  if (req.session.role === 'toolman') return res.redirect('/dashboard.html');
  return res.redirect('/index.html');
});

// Portal Publik Student / Alumni (tanpa link Toolman)
app.get('/login.html', (req, res) => {
  if (req.session && (req.session.role === 'student' || req.session.role === 'alumni')) {
    return res.redirect('/index.html');
  }
  if (req.session && req.session.role === 'toolman') {
    return res.redirect('/toolman-login.html');
  }
  res.sendFile(path.join(publicDir, 'login.html'));
});

// Pintu Toolman KHUSUS lewat URL langsung (/toolman atau /toolman-login.html)
app.get(['/toolman', '/toolman-login.html'], (req, res) => {
  if (req.session && req.session.role === 'toolman') {
    return res.redirect('/dashboard.html');
  }
  res.sendFile(path.join(publicDir, 'toolman-login.html'));
});

// Halaman Terproteksi Student & Alumni
app.get('/form-ajuan.html', requirePageRole(['student', 'alumni'], '/login.html'), (req, res) => {
  res.sendFile(path.join(publicDir, 'form-ajuan.html'));
});

app.get('/pengajuan.html', requirePageRole(['student', 'alumni'], '/login.html'), (req, res) => {
  res.sendFile(path.join(publicDir, 'pengajuan.html'));
});

// Halaman Terproteksi Toolman
['dashboard.html', 'alat.html', 'detail.html', 'history-detail.html'].forEach(file => {
  app.get('/' + file, requirePageRole(['toolman'], '/toolman-login.html'), (req, res) => {
    res.sendFile(path.join(publicDir, file));
  });
});

// Halaman Katalog Student/Alumni — guard harus mendahului express.static
['index.html', 'cinepass.html', 'cinepass-template.html'].forEach(file => {
  app.get('/' + file, requirePageRole(['student', 'alumni'], '/login.html'), (req, res) => {
    res.sendFile(path.join(publicDir, file));
  });
});

// File statis (CSS/asset) hanya dijalankan SETELAH guard halaman HTML
app.use(express.static(publicDir, { index: false }));

// Foto pengembalian (uploads) servenya terpisah, bukan halaman HTML publik
app.use('/uploads', express.static(path.join(publicDir, 'uploads')));

// Endpoint API
app.use('/api/auth', authRoutes);
app.use('/api/pengajuan', requireApiRole(['student', 'alumni']), require('./routes/pengajuan'));
app.use('/api/alat', require('./routes/alat'));
app.use('/api/dashboard', requireApiRole(['toolman']), require('./routes/dashboard'));

// Health check database (wajib terautentikasi)
app.get('/api/health', requireApiRole(['student', 'alumni', 'toolman']), async (_req, res) => {
  try {
    await db.query('SELECT 1');
    res.json({ status: 'ok', database: 'cinepass_db' });
  } catch (_err) {
    res.status(503).json({ status: 'error', message: 'Database belum dapat dihubungi' });
  }
});

// API tambahan per resource (Orang 2) — semua endpoint butuh JWT
app.use('/api/keranjang', requireApiRole(['student', 'alumni', 'toolman']), require('./routes/keranjang'));
app.use('/api/jadwal', requireApiRole(['student', 'alumni', 'toolman']), require('./routes/jadwal'));
app.use('/api/pengembalian', requireApiRole(['student', 'alumni', 'toolman']), require('./routes/pengembalian'));

// Handler 404 khusus API agar selalu membalas JSON (bukan HTML)
app.use('/api', (req, res) => {
  res.status(404).json({
    error: `Endpoint API tidak ditemukan: ${req.method} ${req.originalUrl}`
  });
});

// Error handler global agar error API (413, error MySQL, JSON invalid, dll.) selalu JSON
app.use((err, req, res, next) => {
  console.error('[SERVER ERROR]', err);
  if (req.originalUrl.startsWith('/api')) {
    const status = err.status || err.statusCode || 500;
    const message = err.type === 'entity.too.large'
      ? 'Ukuran file terlalu besar (melebihi batas server).'
      : (err.message || 'Internal Server Error');
    return res.status(status).json({ error: message });
  }
  next(err);
});

const PORT = 3000;
authRoutes.ensureDefaultToolman()
  .then(() => {
    app.listen(PORT, () => {
      console.log(`CinePass aktif di http://localhost:${PORT}`);
      console.log(`Portal Student/Alumni  : http://localhost:${PORT}/login.html`);
      console.log(`Portal Toolman (direct): http://localhost:${PORT}/toolman`);
    });
  })
  .catch(err => {
    console.error('Gagal inisialisasi akun Toolman:', err.message);
    process.exit(1);
  });
