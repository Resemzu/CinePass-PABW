<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Alat;
use App\Models\Jadwal;
use App\Models\OtpVerification;
use App\Models\Pengajuan;
use App\Models\PengajuanDetail;
use App\Models\Tagihan;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PengajuanController extends Controller
{
    public function sendOtp(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => 'required|email']);

        $kode = (string) random_int(100000, 999999);
        OtpVerification::create([
            'email' => $data['email'],
            'kode_otp' => $kode,
            'expired_at' => now()->addMinutes(10),
            'is_used' => 0,
        ]);

        return response()->json([
            'message' => 'Kode OTP berhasil dibuat',
            'kode_otp_demo' => $kode,
        ]);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email',
            'kode_otp' => 'required|string',
        ]);

        $otp = OtpVerification::where('email', $data['email'])
            ->where('kode_otp', $data['kode_otp'])
            ->where('is_used', 0)
            ->where('expired_at', '>=', now())
            ->orderByDesc('id')
            ->first();

        if ($otp === null) {
            return response()->json(['verified' => false]);
        }

        $otp->update(['is_used' => 1]);

        return response()->json(['verified' => true]);
    }

    public function index(Request $request): JsonResponse
    {
        $role = $this->activeRole($request);
        $search = trim((string) $request->query('search', ''));

        $query = Pengajuan::query()->where('role', $role);

        if ($search !== '') {
            $query->where(function ($query) use ($search) {
                $like = '%' . $search . '%';
                $query->where('kode_ajuan', 'like', $like)
                    ->orWhere('nama', 'like', $like)
                    ->orWhere('kelas', 'like', $like)
                    ->orWhere('email', 'like', $like);
            });
        }

        $pengajuan = $query->orderByDesc('created_at')->get();
        $result = [];

        foreach ($pengajuan as $row) {
            $item = $row->toArray();

            if ($role === 'Student') {
                $item['bukti_pembayaran'] = null;
                $item['total_harga'] = null;
                $item['tagihan'] = null;
            } else {
                $tagihan = Tagihan::where('pengajuan_id', $row->id)
                    ->first(['id', 'status_tagihan', 'batas_waktu_24jam']);
                $item['tagihan'] = $tagihan?->toArray();
            }

            $items = DB::table('t_pengajuan_detail as pd')
                ->join('m_alat as a', 'a.id', '=', 'pd.alat_id')
                ->join('m_kategori as k', 'k.id', '=', 'a.kategori_id')
                ->where('pd.pengajuan_id', $row->id)
                ->select('pd.*', 'a.nama_alat', 'a.gambar', 'k.nama_kategori')
                ->get()
                ->map(fn ($row) => (array) $row);

            if ($role === 'Student') {
                $items = $items->map(function (array $detail) {
                    unset($detail['harga_satuan']);
                    return $detail;
                });
            }

            $item['items'] = $items->all();
            $result[] = $item;
        }

        return response()->json($result);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nama' => 'required|string',
            'kelas' => 'required|string',
            'email' => 'required|email',
            'alasan_peminjaman' => 'required|string',
            'items' => 'required|array|min:1',
            'items.*.alat_id' => 'required|integer|min:1',
            'items.*.jumlah' => 'required|integer|min:1',
            'email_verified' => 'boolean',
        ]);

        $role = $this->activeRole($request);
        $details = [];
        $totalHarga = 0;

        foreach ($data['items'] as $item) {
            $alat = Alat::find($item['alat_id']);
            if ($alat === null) {
                return response()->json(['error' => 'Alat tidak ditemukan.'], 400);
            }

            $hargaSatuan = $role === 'Alumni' ? (int) $alat->harga_sewa : 0;
            $qty = (int) $item['jumlah'];
            $totalHarga += $hargaSatuan * $qty;

            $details[] = [
                'alat_id' => (int) $alat->id,
                'jumlah' => $qty,
                'harga_satuan' => $hargaSatuan,
                'tgl_ambil' => (string) ($item['tgl_ambil'] ?? '2026-01-09 07:00:00'),
                'tgl_kembali' => (string) ($item['tgl_kembali'] ?? '2026-01-09 18:00:00'),
            ];
        }

        $pengajuan = DB::transaction(function () use ($data, $role, $details, $totalHarga) {
            $userId = User::where('email', $data['email'])->value('id');

            $kodeAjuan = (string) random_int(10000000000, 99999999999);

            $pengajuan = Pengajuan::create([
                'kode_ajuan' => $kodeAjuan,
                'user_id' => $userId ? (int) $userId : null,
                'nama' => $data['nama'],
                'kelas' => $data['kelas'],
                'email' => $data['email'],
                'role' => $role,
                'alasan_peminjaman' => $data['alasan_peminjaman'],
                'status' => 'Diajukan',
                'status_pengembalian' => 'Belum Diambil',
                'total_harga' => $totalHarga,
                'bukti_pembayaran' => null,
                'email_verified' => !empty($data['email_verified']) ? 1 : 0,
            ]);

            foreach ($details as $detail) {
                PengajuanDetail::create([
                    'pengajuan_id' => $pengajuan->id,
                    'alat_id' => $detail['alat_id'],
                    'jumlah' => $detail['jumlah'],
                    'harga_satuan' => $detail['harga_satuan'],
                    'tgl_ambil' => $detail['tgl_ambil'],
                    'tgl_kembali' => $detail['tgl_kembali'],
                    'status_item' => 'dipinjam',
                ]);

                Jadwal::create([
                    'pengajuan_id' => $pengajuan->id,
                    'alat_id' => $detail['alat_id'],
                    'jenis_jadwal' => 'sewa_alat',
                    'keterangan' => 'Pengajuan ' . $data['nama'],
                    'waktu_mulai' => $detail['tgl_ambil'],
                    'waktu_selesai' => $detail['tgl_kembali'],
                    'jumlah_unit' => $detail['jumlah'],
                    'status_jadwal' => 'aktif',
                ]);
            }

            if ($role === 'Alumni') {
                Tagihan::create([
                    'pengajuan_id' => $pengajuan->id,
                    'nominal_tagihan' => $totalHarga,
                    'waktu_terbit' => now(),
                    'batas_waktu_24jam' => now()->addHours(24),
                    'status_tagihan' => 'Menunggu Pembayaran',
                    'bukti_transfer' => null,
                ]);
            }

            return $pengajuan;
        });

        return response()->json([
            'message' => 'Pengajuan berhasil dibuat',
            'id' => $pengajuan->id,
            'kode_ajuan' => $pengajuan->kode_ajuan,
            'total_harga' => $role === 'Alumni' ? $totalHarga : null,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $pengajuan = Pengajuan::find($id);
        if ($pengajuan === null) {
            return response()->json(['error' => 'Pengajuan tidak ditemukan'], 404);
        }
        if ($pengajuan->role !== $this->activeRole($request)) {
            return response()->json(['error' => 'Akses ditolak untuk pengajuan ini.'], 403);
        }
        if ($pengajuan->status !== 'Diajukan') {
            return response()->json(['error' => 'Hanya pengajuan berstatus Diajukan yang dapat diubah.'], 400);
        }

        $data = $request->validate([
            'nama' => 'required|string',
            'kelas' => 'required|string',
            'email' => 'required|email',
            'alasan_peminjaman' => 'required|string',
        ]);

        $pengajuan->update([
            'nama' => $data['nama'],
            'kelas' => $data['kelas'],
            'email' => $data['email'],
            'alasan_peminjaman' => $data['alasan_peminjaman'],
        ]);

        return response()->json(['message' => 'Data form berhasil diubah!']);
    }

    public function uploadBukti(Request $request, int $id): JsonResponse
    {
        if ($this->activeRole($request) !== 'Alumni') {
            return response()->json(['error' => 'Upload bukti pembayaran hanya untuk Alumni.'], 403);
        }

        $bukti = $request->input('bukti_pembayaran');
        if (!is_string($bukti) || !str_starts_with($bukti, 'data:image/')) {
            return response()->json(['error' => 'Pilih file gambar bukti pembayaran terlebih dahulu.'], 400);
        }

        $pengajuan = Pengajuan::find($id);
        if ($pengajuan === null) {
            return response()->json(['error' => 'Pengajuan tidak ditemukan.'], 404);
        }
        if ($pengajuan->role !== 'Alumni') {
            return response()->json(['error' => 'Hanya pengajuan Alumni yang memiliki bukti pembayaran.'], 403);
        }

        DB::transaction(function () use ($pengajuan, $bukti) {
            $pengajuan->update(['bukti_pembayaran' => $bukti]);

            $tagihan = Tagihan::where('pengajuan_id', $pengajuan->id)->first();
            if ($tagihan !== null) {
                $tagihan->update([
                    'status_tagihan' => 'Menunggu Verifikasi',
                    'bukti_transfer' => $bukti,
                ]);
            } else {
                Tagihan::create([
                    'pengajuan_id' => $pengajuan->id,
                    'nominal_tagihan' => (int) $pengajuan->total_harga,
                    'waktu_terbit' => now(),
                    'batas_waktu_24jam' => now()->addHours(24),
                    'status_tagihan' => 'Menunggu Verifikasi',
                    'bukti_transfer' => $bukti,
                ]);
            }
        });

        return response()->json(['message' => 'Bukti pembayaran berhasil diupload dan menunggu verifikasi!']);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $pengajuan = Pengajuan::find($id);
        if ($pengajuan === null) {
            return response()->json(['error' => 'Pengajuan tidak ditemukan'], 404);
        }
        if ($pengajuan->role !== $this->activeRole($request)) {
            return response()->json(['error' => 'Akses ditolak untuk pengajuan ini.'], 403);
        }

        $pengajuan->delete();

        return response()->json(['message' => 'Ajuan berhasil dihapus!']);
    }

    private function activeRole(Request $request): string
    {
        $session = $request->attributes->get('cinepass_session');

        return ($session['role'] ?? '') === 'alumni' ? 'Alumni' : 'Student';
    }
}
