<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Jadwal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class JadwalController extends Controller
{
    private const JADWAL_IN = [
        'booking' => 'aktif',
        'dipinjam' => 'aktif',
        'aktif' => 'aktif',
        'berjalan' => 'aktif',
        'dikembalikan' => 'selesai',
        'selesai' => 'selesai',
        'returned' => 'selesai',
        'batal' => 'batal',
        'cancelled' => 'batal',
    ];

    private const JADWAL_OUT = [
        'aktif' => 'booking',
        'selesai' => 'dikembalikan',
        'batal' => 'batal',
    ];

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id_alat' => 'required',
            'id_pengajuan' => 'nullable',
            'jadwal_mulai' => 'nullable',
            'jadwal_selesai' => 'nullable',
            'tanggal_ambil' => 'nullable',
            'waktu_ambil' => 'nullable',
            'tanggal_kembali' => 'nullable',
            'waktu_kembali' => 'nullable',
            'status_jadwal' => 'nullable|string',
            'kondisi_kembali' => 'nullable|string',
        ]);

        $alatId = (int) $data['id_alat'];
        $mulai = $data['jadwal_mulai'] ?? null;
        $selesai = $data['jadwal_selesai'] ?? null;

        if ($mulai !== null && $mulai !== '') {
            $mulai = $this->parseDateTime((string) $mulai);
        } elseif ($data['tanggal_ambil'] !== null && $data['waktu_ambil'] !== null) {
            $mulai = $this->toDateTime(
                (string) $data['tanggal_ambil'],
                (string) $data['waktu_ambil']
            );
        }

        if ($selesai !== null && $selesai !== '') {
            $selesai = $this->parseDateTime((string) $selesai);
        } elseif ($data['tanggal_kembali'] !== null && $data['waktu_kembali'] !== null) {
            $selesai = $this->toDateTime(
                (string) $data['tanggal_kembali'],
                (string) $data['waktu_kembali']
            );
        }

        if ($alatId < 1 || $mulai === null || $selesai === null) {
            return response()->json(['error' => 'Isi id_alat, jadwal_mulai, dan jadwal_selesai.'], 400);
        }
        if (new \DateTimeImmutable($selesai) <= new \DateTimeImmutable($mulai)) {
            return response()->json(['error' => 'Waktu kembali harus setelah waktu ambil.'], 400);
        }

        $alat = DB::table('m_alat')->where('id', $alatId)->where('is_active', 1)->first();
        if ($alat === null) {
            return response()->json(['error' => 'Alat tidak ditemukan atau tidak tersedia.'], 404);
        }

        $pengajuanId = null;
        if (array_key_exists('id_pengajuan', $data) && $data['id_pengajuan'] !== null && $data['id_pengajuan'] !== '') {
            if (!is_numeric((string) $data['id_pengajuan'])) {
                return response()->json(['error' => 'ID Pengajuan harus berupa angka yang valid.'], 400);
            }
            $pengajuanId = (int) $data['id_pengajuan'];
            if (!DB::table('t_pengajuan')->where('id', $pengajuanId)->exists()) {
                return response()->json(['error' => 'Pengajuan tidak ditemukan.'], 404);
            }
        }

        $status = self::JADWAL_IN[strtolower((string) ($data['status_jadwal'] ?? 'booking'))] ?? 'aktif';

        $jadwalId = DB::table('t_jadwal')->insertGetId([
            'pengajuan_id' => $pengajuanId,
            'alat_id' => $alatId,
            'jenis_jadwal' => 'sewa_alat',
            'keterangan' => $data['kondisi_kembali'] ?? null,
            'waktu_mulai' => $mulai,
            'waktu_selesai' => $selesai,
            'jumlah_unit' => 1,
            'status_jadwal' => $status,
        ]);

        return response()->json([
            'id_jadwal' => $jadwalId,
            'id' => $jadwalId,
            'id_alat' => $alatId,
            'id_pengajuan' => $pengajuanId,
            'jadwal_mulai' => $mulai,
            'jadwal_selesai' => $selesai,
            'status_jadwal' => self::JADWAL_OUT[$status] ?? $status,
        ], 201);
    }

    public function index(): JsonResponse
    {
        $rows = DB::table('t_jadwal as j')
            ->leftJoin('t_pengajuan as p', 'p.id', '=', 'j.pengajuan_id')
            ->select(
                'j.id as id_jadwal',
                'j.id as id',
                'j.alat_id as id_alat',
                'j.pengajuan_id as id_pengajuan',
                'p.nama as peminjam',
                'p.kelas',
                DB::raw("DATE_FORMAT(j.waktu_mulai, '%Y-%m-%d %H:%i:%s') as jadwal_mulai"),
                DB::raw("DATE_FORMAT(j.waktu_selesai, '%Y-%m-%d %H:%i:%s') as jadwal_selesai"),
                'j.status_jadwal',
                'j.jenis_jadwal',
                'j.keterangan',
                'j.jumlah_unit'
            )
            ->orderBy('j.waktu_mulai')
            ->get();

        return response()->json($rows->map(fn ($row) => [
            ...(array) $row,
            'status_jadwal' => self::JADWAL_OUT[$row->status_jadwal] ?? $row->status_jadwal,
        ])->all());
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'id_alat' => 'nullable',
            'id_pengajuan' => 'nullable',
            'jadwal_mulai' => 'nullable',
            'jadwal_selesai' => 'nullable',
            'status_jadwal' => 'nullable|string',
        ]);

        $sets = [];
        $params = [];

        if (array_key_exists('id_alat', $data)) {
            $alatId = (int) $data['id_alat'];
            if ($alatId < 1) {
                return response()->json(['error' => 'ID alat tidak valid.'], 400);
            }
            $sets[] = 'alat_id = ?';
            $params[] = $alatId;
        }

        if (array_key_exists('id_pengajuan', $data)) {
            $value = $data['id_pengajuan'];
            if ($value === '' || $value === null) {
                $sets[] = 'pengajuan_id = NULL';
            } elseif (!is_numeric((string) $value)) {
                return response()->json(['error' => 'ID Pengajuan harus berupa angka yang valid.'], 400);
            } else {
                $sets[] = 'pengajuan_id = ?';
                $params[] = (int) $value;
            }
        }

        if (array_key_exists('jadwal_mulai', $data) && $data['jadwal_mulai'] !== null) {
            $mulai = $this->parseDateTime((string) $data['jadwal_mulai']);
            if ($mulai === null) {
                return response()->json(['error' => 'Format waktu ambil tidak valid.'], 400);
            }
            $sets[] = 'waktu_mulai = ?';
            $params[] = $mulai;
        }

        if (array_key_exists('jadwal_selesai', $data) && $data['jadwal_selesai'] !== null) {
            $selesai = $this->parseDateTime((string) $data['jadwal_selesai']);
            if ($selesai === null) {
                return response()->json(['error' => 'Format waktu kembali tidak valid.'], 400);
            }
            $sets[] = 'waktu_selesai = ?';
            $params[] = $selesai;
        }

        if (array_key_exists('status_jadwal', $data) && $data['status_jadwal'] !== null) {
            $status = self::JADWAL_IN[strtolower((string) $data['status_jadwal'])] ?? 'aktif';
            $sets[] = 'status_jadwal = ?';
            $params[] = $status;
        }

        if ($sets === []) {
            return response()->json(['error' => 'Tidak ada data untuk diubah.'], 400);
        }

        $params[] = $id;
        $updated = DB::update(
            'UPDATE t_jadwal SET ' . implode(', ', $sets) . ' WHERE id = ?',
            $params
        );

        if ($updated === 0) {
            return response()->json(['error' => 'Jadwal tidak ditemukan.'], 404);
        }

        return response()->json(['message' => 'Jadwal diperbarui.']);
    }

    public function destroy(int $id): JsonResponse
    {
        $updated = DB::table('t_jadwal')->where('id', $id)->delete();

        if ($updated === 0) {
            return response()->json(['error' => 'Jadwal tidak ditemukan.'], 404);
        }

        return response()->json(['message' => 'Jadwal dihapus.']);
    }

    private function toDateTime(string $date, string $time): string
    {
        return $date . ' ' . substr($time !== '' ? $time : '00:00:00', 0, 8);
    }

    private function parseDateTime(?string $value): ?string
    {
        $regex = '/^(\d{4}-\d{2}-\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?/';
        if (preg_match($regex, (string) $value, $matches) !== 1) {
            return null;
        }

        return "{$matches[1]} {$matches[2]}:{$matches[3]}:" . ($matches[4] ?? '00');
    }
}
