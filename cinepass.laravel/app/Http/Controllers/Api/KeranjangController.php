<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class KeranjangController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        [$userId, $jti] = $this->owner($request);

        $idAlat = $request->input('id_alat');
        $qty = $request->input('jumlah', 1);
        $tglAmbil = $this->parseDateOnly($request->input('tanggal_ambil'));
        $tglKembali = $this->parseDateOnly($request->input('tanggal_kembali'));
        $jamAmbil = $this->parseTimeOnly($request->input('waktu_ambil'));
        $jamKembali = $this->parseTimeOnly($request->input('waktu_kembali'));

        $alatId = (int) $idAlat;
        $jumlah = (int) $qty;

        if ($alatId < 1) {
            return response()->json(['error' => 'ID alat tidak valid.'], 400);
        }
        if ($tglAmbil === null || $tglKembali === null || $jamAmbil === null || $jamKembali === null) {
            return response()->json(['error' => 'Lengkapi tanggal dan waktu peminjaman.'], 400);
        }
        if ($jumlah < 1) {
            return response()->json(['error' => 'Jumlah harus angka minimal 1.'], 400);
        }
        if (new \DateTimeImmutable("{$tglKembali} {$jamKembali}:00") <= new \DateTimeImmutable("{$tglAmbil} {$jamAmbil}:00")) {
            return response()->json(['error' => 'Waktu kembali harus setelah waktu ambil.'], 400);
        }

        $alat = DB::table('m_alat')->where('id', $alatId)->where('is_active', 1)->first();
        if ($alat === null) {
            return response()->json(['error' => 'Alat tidak ditemukan atau sedang tidak tersedia.'], 404);
        }

        $cartId = DB::table('keranjang_pinjam')->insertGetId([
            'user_id' => $userId,
            'session_token' => $jti,
        ]);

        DB::table('keranjang_pinjam_detail')->insert([
            'keranjang_id' => $cartId,
            'alat_id' => $alatId,
            'jumlah' => $jumlah,
            'tgl_ambil' => "{$tglAmbil} {$jamAmbil}:00",
            'tgl_kembali' => "{$tglKembali} {$jamKembali}:00",
        ]);

        return response()->json([
            'id_keranjang' => $cartId,
            'id' => $cartId,
            'keranjang_id' => $cartId,
            'id_alat' => $alatId,
            'jumlah' => $jumlah,
            'tanggal_ambil' => $tglAmbil,
            'waktu_ambil' => $jamAmbil,
            'tanggal_kembali' => $tglKembali,
            'waktu_kembali' => $jamKembali,
        ], 201);
    }

    public function index(Request $request): JsonResponse
    {
        [$userId, $jti] = $this->owner($request);
        [$sql, $params] = $this->ownerSql($userId, $jti);

        $rows = DB::table('keranjang_pinjam as k')
            ->join('keranjang_pinjam_detail as d', 'd.keranjang_id', '=', 'k.id')
            ->join('m_alat as a', 'a.id', '=', 'd.alat_id')
            ->select(
                'd.id as id',
                'k.id as keranjang_id',
                'd.alat_id',
                'd.alat_id as id_alat',
                'd.jumlah',
                DB::raw("DATE_FORMAT(d.tgl_ambil, '%Y-%m-%d') as tanggal_ambil"),
                DB::raw("TIME_FORMAT(d.tgl_ambil, '%H:%i') as waktu_ambil"),
                DB::raw("DATE_FORMAT(d.tgl_kembali, '%Y-%m-%d') as tanggal_kembali"),
                DB::raw("TIME_FORMAT(d.tgl_kembali, '%H:%i') as waktu_kembali"),
                'a.nama_alat as nama',
                'a.gambar',
                'a.kondisi',
                'a.harga_sewa',
                'a.is_active'
            )
            ->whereRaw($sql, $params)
            ->orderByDesc('d.id')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        if ($this->isStudent($request)) {
            foreach ($rows as $key => $row) {
                unset($row['harga_sewa']);
                $rows[$key] = $row;
            }
        }

        return response()->json($rows);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        [$userId, $jti] = $this->owner($request);
        [$sql, $params] = $this->ownerSql($userId, $jti);

        $sets = [];
        $values = [];

        $jumlah = $request->input('jumlah');
        if ($jumlah !== null) {
            $qty = (int) $jumlah;
            if (!is_numeric((string) $jumlah) || $qty < 1) {
                return response()->json(['error' => 'Jumlah harus angka minimal 1.'], 400);
            }
            $sets[] = 'd.jumlah = ?';
            $values[] = $qty;
        }

        $mulai = null;
        $selesai = null;

        if ($request->input('jadwal_mulai') !== null) {
            $mulai = $this->parseDateTime($request->input('jadwal_mulai'));
            if ($mulai === null) {
                return response()->json(['error' => 'Format waktu ambil tidak valid.'], 400);
            }
        }
        if ($request->input('jadwal_selesai') !== null) {
            $selesai = $this->parseDateTime($request->input('jadwal_selesai'));
            if ($selesai === null) {
                return response()->json(['error' => 'Format waktu kembali tidak valid.'], 400);
            }
        }

        if ($request->input('tanggal_ambil') !== null && $request->input('waktu_ambil') !== null) {
            $tgl = $this->parseDateOnly($request->input('tanggal_ambil')) ?? '';
            $jam = $this->parseTimeOnly($request->input('waktu_ambil')) ?? '00:00:00';
            $mulai = "{$tgl} {$jam}";
        }
        if ($request->input('tanggal_kembali') !== null && $request->input('waktu_kembali') !== null) {
            $tgl = $this->parseDateOnly($request->input('tanggal_kembali')) ?? '';
            $jam = $this->parseTimeOnly($request->input('waktu_kembali')) ?? '00:00:00';
            $selesai = "{$tgl} {$jam}";
        }

        if ($mulai !== null) {
            $sets[] = 'd.tgl_ambil = ?';
            $values[] = $mulai;
        }
        if ($selesai !== null) {
            $sets[] = 'd.tgl_kembali = ?';
            $values[] = $selesai;
        }
        if ($sets === []) {
            return response()->json(['error' => 'Tidak ada data yang diubah.'], 400);
        }

        $setValues = $values;
        $setValues[] = $id;
        $setValues = array_merge($setValues, $params);

        $updated = DB::update(
            'UPDATE keranjang_pinjam_detail d
             INNER JOIN keranjang_pinjam k ON k.id = d.keranjang_id
             SET ' . implode(', ', $sets) . '
             WHERE d.id = ? AND ' . $sql,
            $setValues
        );

        if ($updated === 0) {
            return response()->json(['error' => 'Item keranjang tidak ditemukan.'], 404);
        }

        return response()->json(['message' => 'Keranjang diperbarui.']);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        [$userId, $jti] = $this->owner($request);
        [$sql, $params] = $this->ownerSql($userId, $jti);

        $row = DB::table('keranjang_pinjam_detail as d')
            ->join('keranjang_pinjam as k', 'k.id', '=', 'd.keranjang_id')
            ->where('d.id', $id)
            ->whereRaw($sql, $params)
            ->select('d.keranjang_id')
            ->first();

        if ($row === null) {
            return response()->json(['error' => 'Item tidak ditemukan.'], 404);
        }

        DB::table('keranjang_pinjam_detail')->where('id', $id)->delete();

        DB::table('keranjang_pinjam as k')
            ->whereNotExists(function ($query) use ($row) {
                $query->select(DB::raw(1))
                    ->from('keranjang_pinjam_detail as d')
                    ->whereColumn('d.keranjang_id', 'k.id');
            })
            ->where('k.id', $row->keranjang_id)
            ->delete();

        return response()->json(['message' => 'Item dihapus.']);
    }

    private function owner(Request $request): array
    {
        $session = $request->attributes->get('cinepass_session');

        if ($session === null) {
            return [null, null];
        }

        return [
            isset($session['user_id']) && $session['user_id'] !== null ? (int) $session['user_id'] : null,
            $session['jti'] ?? null,
        ];
    }

    private function ownerSql(?int $userId, ?string $jti): array
    {
        if ($userId !== null && $jti !== null) {
            return ['(k.user_id = ? OR k.session_token = ?)', [$userId, $jti]];
        }
        if ($userId !== null) {
            return ['k.user_id = ?', [$userId]];
        }
        if ($jti !== null) {
            return ['k.session_token = ?', [$jti]];
        }

        return ['1 = 0', []];
    }

    private function isStudent(Request $request): bool
    {
        $session = $request->attributes->get('cinepass_session');

        return ($session['role'] ?? '') === 'student';
    }

    private function parseDateOnly(?string $value): ?string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) === 1
            ? (string) $value
            : null;
    }

    private function parseTimeOnly(?string $value): ?string
    {
        return preg_match('/^(\d{2}:\d{2})(?::\d{2})?$/', trim((string) $value)) === 1
            ? substr(trim((string) $value), 0, 5)
            : null;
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
