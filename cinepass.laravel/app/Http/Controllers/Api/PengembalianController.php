<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Pengembalian;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PengembalianController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'alat_id' => 'required|integer|min:1',
            'peminjam' => 'required|string',
            'tanggal_kembali' => 'required|date',
            'waktu_kembali' => [
                'required',
                'string',
                function ($attribute, $value, $fail) {
                    if (preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', trim((string) $value)) !== 1) {
                        $fail('Format waktu harus HH:MM atau HH:MM:SS.');
                    }
                },
            ],
            'kondisi' => 'required|string',
            'laporan_kerusakan' => 'nullable|string',
            'foto' => 'nullable|image|mimes:jpeg,png,gif,webp|max:5120',
        ]);

        $alat = DB::table('m_alat')->where('id', $data['alat_id'])->first();
        if ($alat === null) {
            return response()->json(['error' => 'Alat tidak ditemukan.'], 404);
        }

        $fotoPath = null;
        if ($request->hasFile('foto')) {
            Storage::disk('public')->makeDirectory('uploads/returns', 0775, true);

            $file = $request->file('foto');
            $filename = date('YmdHis') . '-' . Str::random(20) . '.' . $file->extension();
            $stored = $file->storePubliclyAs('uploads/returns', $filename, 'public');

            if ($stored === false) {
                return response()->json(['error' => 'Gagal menyimpan foto pengembalian.'], 500);
            }

            $fotoPath = '/uploads/returns/' . $filename;
        }

        $pengembalian = Pengembalian::create([
            'alat_id' => (int) $data['alat_id'],
            'peminjam' => (string) $data['peminjam'],
            'tanggal_kembali' => $data['tanggal_kembali'],
            'waktu_kembali' => $data['waktu_kembali'],
            'kondisi' => $data['kondisi'],
            'laporan_kerusakan' => $data['laporan_kerusakan'] ?? null,
            'catatan_toolman' => null,
            'foto_kerusakan' => $fotoPath,
        ]);

        return response()->json([
            'id_pengembalian' => $pengembalian->id_pengembalian,
            'id' => $pengembalian->id_pengembalian,
            'alat_id' => (int) $data['alat_id'],
            'peminjam' => (string) $data['peminjam'],
            'tanggal_kembali' => $data['tanggal_kembali'],
            'waktu_kembali' => $data['waktu_kembali'],
            'kondisi' => $data['kondisi'],
            'laporan_kerusakan' => $data['laporan_kerusakan'] ?? null,
            'catatan_toolman' => null,
            'foto_kerusakan' => $fotoPath,
        ], 201);
    }

    public function index(): JsonResponse
    {
        $rows = DB::table('pengembalian')
            ->select(
                'id_pengembalian',
                'alat_id',
                'peminjam',
                DB::raw("DATE_FORMAT(tanggal_kembali, '%Y-%m-%d') as tanggal_kembali"),
                DB::raw("TIME_FORMAT(waktu_kembali, '%H:%i:%s') as waktu_kembali"),
                'kondisi',
                'laporan_kerusakan',
                'catatan_toolman',
                'foto_kerusakan',
                'created_at'
            )
            ->orderByDesc('id_pengembalian')
            ->get();

        return response()->json($rows);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $allowed = ['kondisi', 'laporan_kerusakan'];
        $fields = array_values(array_filter(
            $allowed,
            fn (string $field) => $request->has($field)
        ));

        if ($fields === []) {
            return response()->json(['error' => 'Tidak ada data untuk dikoreksi.'], 400);
        }

        $values = array_map(fn (string $field) => $request->input($field), $fields);

        $updated = DB::update(
            'UPDATE pengembalian SET ' . implode(', ', array_map(fn ($field) => "{$field} = ?", $fields)) . ' WHERE id_pengembalian = ? AND (catatan_toolman IS NULL OR TRIM(catatan_toolman) = \'\')',
            array_merge($values, [$id])
        );

        if ($updated === 0) {
            return response()->json([
                'error' => 'Laporan pending tidak ditemukan atau sudah dikonfirmasi Toolman.',
            ], 404);
        }

        return response()->json([
            'message' => 'Koreksi laporan pending tersimpan; status tetap menunggu Toolman.',
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        return DB::transaction(function () use ($id) {
            $report = DB::table('pengembalian')
                ->where('id_pengembalian', $id)
                ->lockForUpdate()
                ->first();

            if ($report === null) {
                return response()->json(['error' => 'Data tidak ditemukan.'], 404);
            }

            $schedule = DB::table('t_jadwal as j')
                ->join('t_pengajuan as p', 'p.id', '=', 'j.pengajuan_id')
                ->select('j.id as id_jadwal')
                ->where('j.alat_id', $report->alat_id)
                ->where('p.nama', $report->peminjam)
                ->whereDate('j.waktu_selesai', $report->tanggal_kembali)
                ->whereRaw(
                    "TIME_FORMAT(j.waktu_selesai, '%H:%i:%s') = TIME_FORMAT(?, '%H:%i:%s')",
                    [$report->tanggal_kembali . ' ' . substr((string) $report->waktu_kembali, 0, 8)]
                )
                ->orderByDesc('j.id')
                ->lockForUpdate()
                ->first();

            if ($schedule !== null) {
                DB::table('t_jadwal')->where('id', $schedule->id_jadwal)->update([
                    'status_jadwal' => 'aktif',
                ]);
            }

            DB::table('pengembalian')->where('id_pengembalian', $id)->delete();

            return response()->json([
                'message' => 'Laporan dihapus dan jadwal dipulihkan ke aktif.',
                'id_jadwal' => $schedule?->id_jadwal,
                'status_jadwal' => $schedule !== null ? 'aktif' : null,
            ]);
        });
    }
}
