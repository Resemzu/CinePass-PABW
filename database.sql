CREATE DATABASE IF NOT EXISTS cinepass_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE cinepass_db;

CREATE TABLE IF NOT EXISTS alat (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nama VARCHAR(150) NOT NULL,
  kategori VARCHAR(80) NOT NULL,
  deskripsi TEXT,
  spesifikasi JSON,
  kondisi VARCHAR(80) DEFAULT 'Sangat Baik',
  stok INT NOT NULL DEFAULT 1,
  gambar VARCHAR(500)
);
CREATE TABLE IF NOT EXISTS keranjang_pinjam (
  id INT AUTO_INCREMENT PRIMARY KEY,
  alat_id INT NOT NULL,
  jumlah INT NOT NULL DEFAULT 1,
  tanggal_ambil DATE NOT NULL,
  waktu_ambil TIME NOT NULL,
  tanggal_kembali DATE NOT NULL,
  waktu_kembali TIME NOT NULL,
  catatan VARCHAR(500),
  dibuat_pada TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (alat_id) REFERENCES alat(id)
);
CREATE TABLE IF NOT EXISTS t_jadwal (
  id INT AUTO_INCREMENT PRIMARY KEY,
  alat_id INT NOT NULL,
  peminjam VARCHAR(150) NOT NULL,
  kelas VARCHAR(80),
  tanggal_ambil DATE NOT NULL,
  waktu_ambil TIME NOT NULL,
  tanggal_kembali DATE NOT NULL,
  waktu_kembali TIME NOT NULL,
  status VARCHAR(50) DEFAULT 'Dijadwalkan',
  FOREIGN KEY (alat_id) REFERENCES alat(id)
);
CREATE TABLE IF NOT EXISTS pengembalian (
  id INT AUTO_INCREMENT PRIMARY KEY,
  alat_id INT NOT NULL,
  peminjam VARCHAR(150) NOT NULL,
  tanggal_kembali DATE NOT NULL,
  waktu_kembali TIME NOT NULL,
  kondisi VARCHAR(80) NOT NULL,
  laporan_kerusakan TEXT,
  catatan_toolman TEXT,
  FOREIGN KEY (alat_id) REFERENCES alat(id)
);

INSERT INTO alat (nama,kategori,deskripsi,spesifikasi,kondisi,stok,gambar) VALUES
('Lumix DC-S9','Kamera','Kamera mirrorless full-frame ringkas untuk kreator, dengan sensor 24,2 MP dan perekaman video 6K.','{"sensor":"24.2 MP full-frame CMOS","video":"6K 30p / 4K 60p","mount":"L-Mount","stabilization":"5-axis IBIS"}','Sangat Baik',2,'https://images.unsplash.com/photo-1516035069371-29a1b244cc32?auto=format&fit=crop&w=1000&q=85'),
('Lumix S 50mm f/1.8','Lensa','Lensa prime L-Mount 50mm dengan bukaan besar untuk potret dan kondisi cahaya rendah.','{"focal_length":"50mm","aperture":"f/1.8","mount":"L-Mount","filter":"67mm"}','Sangat Baik',3,'https://images.unsplash.com/photo-1617005082133-548c4dd27f35?auto=format&fit=crop&w=1000&q=85'),
('Sony Alpha A6400','Kamera','Kamera APS-C mirrorless dengan autofocus cepat dan video 4K.','{"sensor":"24.2 MP APS-C CMOS","video":"4K 30p","mount":"Sony E","autofocus":"425 phase-detection points"}','Baik',2,'https://images.unsplash.com/photo-1516035069371-29a1b244cc32?auto=format&fit=crop&w=1000&q=85'),
('Sony FE 35mm f/1.8','Lensa','Lensa prime full-frame Sony E-Mount yang ringkas untuk foto dan video.','{"focal_length":"35mm","aperture":"f/1.8","mount":"Sony E","filter":"55mm"}','Sangat Baik',2,'https://images.unsplash.com/photo-1617005082133-548c4dd27f35?auto=format&fit=crop&w=1000&q=85'),
('DJI RS 5','Tripod/Gimbal','Gimbal stabilizer kamera dengan stabilisasi tiga sumbu untuk produksi bergerak.','{"axes":"3-axis stabilization","payload":"hingga 3 kg (cek konfigurasi unit)","battery":"baterai terintegrasi","compatibility":"kamera mirrorless/DSLR"}','Sangat Baik',1,'https://images.unsplash.com/photo-1589872307379-0ffdf9826a85?auto=format&fit=crop&w=1000&q=85'),
('DJI Osmo Mobile 6','Tripod/Gimbal','Gimbal smartphone lipat dengan ActiveTrack dan tongkat ekstensi terintegrasi.','{"stabilization":"3-axis","features":"ActiveTrack 5.0, Quick Launch","compatibility":"smartphone"}','Baik',2,'https://images.unsplash.com/photo-1589872307379-0ffdf9826a85?auto=format&fit=crop&w=1000&q=85'),
('DJI Mini 4K','Drone','Drone kamera ringan dengan video 4K dan gimbal tiga sumbu.','{"video":"4K UHD","stabilization":"3-axis gimbal","weight":"< 249 g","flight_time":"hingga 31 menit (kondisi ideal)"}','Sangat Baik',1,'https://images.unsplash.com/photo-1473968512647-3e447244af8f?auto=format&fit=crop&w=1000&q=85'),
('Tripod GITZO GT1545T Traveler','Tripod/Gimbal','Tripod karbon seri Traveler dengan desain ringkas untuk perjalanan.','{"series":"Traveler Series 1","material":"carbon fiber","sections":4,"max_height":"sekitar 154 cm (tergantung konfigurasi)"}','Sangat Baik',1,'https://images.unsplash.com/photo-1502657877623-f66bf489d236?auto=format&fit=crop&w=1000&q=85'),
('Zhiyun MOLUS B-Series','Lighting','Lampu LED COB kompak untuk kebutuhan pencahayaan produksi video.','{"type":"COB LED","power":"tergantung model B-Series","color":"bi-color pada model tertentu","mount":"Bowens adaptor (tergantung paket)"}','Baik',2,'https://images.unsplash.com/photo-1580136579312-94651dfd596d?auto=format&fit=crop&w=1000&q=85'),
('Baterai Lumix DMW-BLK22','Aksesoris Kamera','Baterai lithium-ion asli Panasonic untuk kamera kompatibel seperti Lumix S9.','{"type":"Lithium-ion","capacity":"7.2 V, 2200 mAh","compatibility":"Lumix S5 / S5II / S9 (cek model)"}','Sangat Baik',4,'https://images.unsplash.com/photo-1606041008023-472dfb5e530f?auto=format&fit=crop&w=1000&q=85'),
('Charger Panasonic DMW-BTC15','Aksesoris Kamera','Charger baterai resmi Panasonic untuk baterai kamera kompatibel.','{"type":"charger","input":"USB-C (tergantung paket adaptor)","compatibility":"baterai seri DMW yang sesuai"}','Sangat Baik',2,'https://images.unsplash.com/photo-1606041008023-472dfb5e530f?auto=format&fit=crop&w=1000&q=85');
