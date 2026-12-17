const express = require('express');
const db = require('../config/db');
const multer = require('multer');
const path = require('path');
const fs = require('fs');
const router = express.Router();
const { requireAuth } = require('../middleware/auth');
router.use(requireAuth);
const returnPhotos = path.join(__dirname, '..', '..', 'public', 'uploads', 'returns');
fs.mkdirSync(returnPhotos, { recursive: true });
const upload = multer({ storage: multer.diskStorage({ destination: (_req, _file, done) => done(null, returnPhotos), filename: (_req, file, done) => done(null, `${Date.now()}-${Math.random().toString(36).slice(2)}${path.extname(file.originalname).toLowerCase()}`) }), limits: { fileSize: 5 * 1024 * 1024 }, fileFilter: (_req, file, done) => done(null, file.mimetype.startsWith('image/')) });
const uploadReturnPhoto = upload.single('foto');
const toDateTime = (date, time) => `${date} ${String(time).slice(0, 8)}`;
const idUserDemo = Number(process.env.DEMO_USER_ID || 1);

// Keranjang: menggunakan struktur id_user, id_alat, jadwal_mulai/selesai yang ada.
router.post('/keranjang', async (req, res, next) => {
  try {
    const { id_alat, jumlah = 1, tanggal_ambil, waktu_ambil, tanggal_kembali, waktu_kembali } = req.body;
    if (!id_alat || !tanggal_ambil || !waktu_ambil || !tanggal_kembali || !waktu_kembali) return res.status(400).json({ error: 'Lengkapi alat dan jadwal peminjaman.' });
    const [result] = await db.execute('INSERT INTO keranjang_pinjam (id_user,id_alat,jadwal_mulai,jadwal_selesai,jumlah) VALUES (?,?,?,?,?)', [idUserDemo, id_alat, toDateTime(tanggal_ambil, waktu_ambil), toDateTime(tanggal_kembali, waktu_kembali), jumlah]);
    res.status(201).json({ id_keranjang: result.insertId, id_user: idUserDemo, id_alat: Number(id_alat), jumlah: Number(jumlah), tanggal_ambil, waktu_ambil, tanggal_kembali, waktu_kembali });
  } catch (error) { next(error); }
});
router.get('/keranjang', async (_req, res, next) => {
  try { const [rows] = await db.execute(`SELECT k.id_keranjang AS id,k.id_alat AS alat_id,k.jumlah,DATE_FORMAT(k.jadwal_mulai,'%Y-%m-%d') AS tanggal_ambil,TIME_FORMAT(k.jadwal_mulai,'%H:%i:%s') AS waktu_ambil,DATE_FORMAT(k.jadwal_selesai,'%Y-%m-%d') AS tanggal_kembali,TIME_FORMAT(k.jadwal_selesai,'%H:%i:%s') AS waktu_kembali,a.nama_alat AS nama FROM keranjang_pinjam k JOIN m_alat a USING(id_alat) WHERE k.id_user=? ORDER BY k.id_keranjang DESC`, [idUserDemo]); res.json(rows); }
  catch (error) { next(error); }
});
router.put('/keranjang/:id', async (req, res, next) => {
  try {
    const { id_alat, jumlah, tanggal_ambil, waktu_ambil, tanggal_kembali, waktu_kembali } = req.body;
    const [result] = await db.execute('UPDATE keranjang_pinjam SET id_alat=COALESCE(?,id_alat), jumlah=COALESCE(?,jumlah), jadwal_mulai=COALESCE(?,jadwal_mulai), jadwal_selesai=COALESCE(?,jadwal_selesai) WHERE id_keranjang=? AND id_user=?', [id_alat || null, jumlah ?? null, tanggal_ambil && waktu_ambil ? toDateTime(tanggal_ambil,waktu_ambil) : null, tanggal_kembali && waktu_kembali ? toDateTime(tanggal_kembali,waktu_kembali) : null, req.params.id, idUserDemo]);
    if (!result.affectedRows) return res.status(404).json({ error: 'Item keranjang tidak ditemukan.' });
    res.json({ message: 'Keranjang diperbarui.' });
  } catch (error) { next(error); }
});
router.delete('/keranjang/:id', async (req, res, next) => {
  try { const [result] = await db.execute('DELETE FROM keranjang_pinjam WHERE id_keranjang=? AND id_user=?', [req.params.id,idUserDemo]); if (!result.affectedRows) return res.status(404).json({error:'Item tidak ditemukan.'}); res.json({message:'Item dihapus.'}); }
  catch (error) { next(error); }
});

// Jadwal terikat pada pengajuan yang sudah ada; API ini tidak membuat pengajuan.
router.post('/jadwal', async (req, res, next) => {
  try {
    const { id_alat, id_pengajuan, jadwal_mulai, jadwal_selesai, tanggal_ambil, waktu_ambil, tanggal_kembali, waktu_kembali, status_jadwal='booking', kondisi_kembali=null } = req.body;
    const mulai = jadwal_mulai || (tanggal_ambil && waktu_ambil ? toDateTime(tanggal_ambil,waktu_ambil) : null);
    const selesai = jadwal_selesai || (tanggal_kembali && waktu_kembali ? toDateTime(tanggal_kembali,waktu_kembali) : null);
    if (!id_alat || !id_pengajuan || !mulai || !selesai) return res.status(400).json({error:'Isi id_alat, id_pengajuan, jadwal_mulai, dan jadwal_selesai.'});
    const [result] = await db.execute('INSERT INTO t_jadwal (id_alat,id_pengajuan,jadwal_mulai,jadwal_selesai,status_jadwal,kondisi_kembali) VALUES (?,?,?,?,?,?)',[id_alat,id_pengajuan,mulai,selesai,status_jadwal,kondisi_kembali]);
    res.status(201).json({id_jadwal:result.insertId,id_alat:Number(id_alat),id_pengajuan:Number(id_pengajuan),jadwal_mulai:mulai,jadwal_selesai:selesai,status_jadwal});
  } catch (error) { next(error); }
});
router.get('/jadwal', async (_req, res, next) => {
  try { const [rows] = await db.query(`SELECT j.id_jadwal,j.id_alat,j.id_pengajuan,p.nama_peminjam AS peminjam,p.kelas,j.jadwal_mulai,j.jadwal_selesai,j.status_jadwal,j.kondisi_kembali FROM t_jadwal j JOIN t_pengajuan p USING(id_pengajuan) ORDER BY j.jadwal_mulai`); res.json(rows); }
  catch (error) { next(error); }
});
router.put('/jadwal/:id', async (req, res, next) => {
  try { const allowed=['id_alat','id_pengajuan','jadwal_mulai','jadwal_selesai','status_jadwal','kondisi_kembali']; const fields=allowed.filter(k=>req.body[k]!==undefined); if(!fields.length)return res.status(400).json({error:'Tidak ada data untuk diubah.'}); const [result]=await db.execute(`UPDATE t_jadwal SET ${fields.map(k=>`${k}=?`).join(',')} WHERE id_jadwal=?`,[...fields.map(k=>req.body[k]),req.params.id]); if(!result.affectedRows)return res.status(404).json({error:'Jadwal tidak ditemukan.'});res.json({message:'Jadwal diperbarui.'}); }
  catch (error) { next(error); }
});
router.delete('/jadwal/:id', async (req,res,next)=>{ try {const [result]=await db.execute('DELETE FROM t_jadwal WHERE id_jadwal=?',[req.params.id]);if(!result.affectedRows)return res.status(404).json({error:'Jadwal tidak ditemukan.'});res.json({message:'Jadwal dihapus.'});}catch(error){next(error);} });

// Pengembalian menggunakan tabel yang dibuat pada cinepass_db.
router.post('/pengembalian', uploadReturnPhoto, async (req,res,next)=>{try{const{alat_id,peminjam,tanggal_kembali,waktu_kembali,kondisi,laporan_kerusakan=null}=req.body;if(!alat_id||!peminjam||!tanggal_kembali||!waktu_kembali||!kondisi)return res.status(400).json({error:'Lengkapi data pengembalian.'});const foto=req.file?`/uploads/returns/${req.file.filename}`:null;const[result]=await db.execute('INSERT INTO pengembalian (alat_id,peminjam,tanggal_kembali,waktu_kembali,kondisi,laporan_kerusakan,catatan_toolman,foto_kerusakan) VALUES (?,?,?,?,?,?,NULL,?)',[alat_id,peminjam,tanggal_kembali,waktu_kembali,kondisi,laporan_kerusakan,foto]);res.status(201).json({id_pengembalian:result.insertId,...req.body,catatan_toolman:null,foto_kerusakan:foto});}catch(error){next(error);}});
router.get('/pengembalian',async(_req,res,next)=>{try{const[rows]=await db.query('SELECT * FROM pengembalian ORDER BY id_pengembalian DESC');res.json(rows);}catch(error){next(error);}});
router.put('/pengembalian/:id',async(req,res,next)=>{try{const allowed=['kondisi','laporan_kerusakan'];const fields=allowed.filter(k=>req.body[k]!==undefined);if(!fields.length)return res.status(400).json({error:'Tidak ada data untuk dikoreksi.'});const[result]=await db.execute(`UPDATE pengembalian SET ${fields.map(k=>`${k}=?`).join(',')} WHERE id_pengembalian=? AND catatan_toolman IS NULL`,[...fields.map(k=>req.body[k]),req.params.id]);if(!result.affectedRows)return res.status(404).json({error:'Laporan pending tidak ditemukan atau sudah dikonfirmasi Toolman.'});res.json({message:'Koreksi laporan pending tersimpan; status tetap menunggu Toolman.'});}catch(error){next(error);}});
router.delete('/pengembalian/:id',async(req,res,next)=>{let connection;try{connection=await db.getConnection();await connection.beginTransaction();const[reports]=await connection.execute('SELECT * FROM pengembalian WHERE id_pengembalian=? FOR UPDATE',[req.params.id]);if(!reports.length){await connection.rollback();return res.status(404).json({error:'Data tidak ditemukan.'});}const report=reports[0];const[schedules]=await connection.execute(`SELECT j.id_jadwal,j.jadwal_selesai,j.status_jadwal FROM t_jadwal j JOIN t_pengajuan p USING(id_pengajuan) WHERE j.id_alat=? AND TRIM(p.nama_peminjam)=TRIM(?) ORDER BY (DATE(j.jadwal_selesai)=? AND TIME_FORMAT(j.jadwal_selesai,'%H:%i:%s')=TIME_FORMAT(?,'%H:%i:%s')) DESC,(j.status_jadwal='dikembalikan') DESC,ABS(TIMESTAMPDIFF(SECOND,j.jadwal_selesai,CONCAT(?, ' ', ?))) ASC,j.id_jadwal DESC LIMIT 1 FOR UPDATE`,[report.alat_id,report.peminjam,report.tanggal_kembali,report.waktu_kembali,report.tanggal_kembali,report.waktu_kembali]);const schedule=schedules[0]||null;if(schedule)await connection.execute("UPDATE t_jadwal SET status_jadwal='ongoing', kondisi_kembali=NULL WHERE id_jadwal=?",[schedule.id_jadwal]);await connection.execute('DELETE FROM pengembalian WHERE id_pengembalian=?',[req.params.id]);await connection.commit();res.json({message:'Laporan dihapus dan jadwal dipulihkan ke ongoing.',id_jadwal:schedule?.id_jadwal||null,status_jadwal:schedule?'ongoing':null,jadwal_selesai:schedule?.jadwal_selesai||null});}catch(error){if(connection)await connection.rollback();next(error);}finally{if(connection)connection.release();}});

module.exports = router;
