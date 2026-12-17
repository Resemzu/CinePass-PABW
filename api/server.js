require('dotenv').config();
const express = require('express');
const cors = require('cors');
const path = require('path');
const db = require('./config/db');
const alat = require('./routes/alat');
const crud = require('./routes/crud');
const auth = require('./middleware/auth');
const pengajuan = require('./routes/pengajuan');

const app = express();
app.use(cors());
app.use(express.json());
app.use(express.static(path.join(__dirname, '..', 'public')));
app.use('/api/auth', auth.router);
app.use('/api/pengajuan', pengajuan);
app.get('/api/health', auth.requireAuth, async (_req, res) => {
  try { await db.query('SELECT 1'); res.json({ status: 'ok', database: process.env.DB_NAME }); }
  catch (_error) { res.status(503).json({ status: 'error', message: 'Database belum dapat dihubungi' }); }
});
app.use('/api/alat', alat);
app.use('/api', crud);
app.use((error, _req, res, _next) => {
  console.error(error.message);
  res.status(error.code === 'ER_NO_REFERENCED_ROW_2' ? 400 : 500).json({ error: error.code === 'ER_NO_REFERENCED_ROW_2' ? 'ID alat tidak ditemukan' : 'Terjadi kesalahan pada server' });
});
const port = Number(process.env.PORT || 3000);
app.listen(port, () => console.log(`CinePass berjalan di http://localhost:${port}`));
