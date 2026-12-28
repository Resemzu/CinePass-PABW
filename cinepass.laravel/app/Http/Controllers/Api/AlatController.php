<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class AlatController extends Controller
{
    public function kategori(): JsonResponse
    {
        return response()->json(
            DB::table('m_kategori')
                ->orderBy('nama_kategori')
                ->get(['id', 'nama_kategori'])
        );
    }

    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        $rows = $this->baseQuery()
            ->when($search !== '', fn ($query) => $query->where(
                fn ($inner) => $inner->where('a.nama_alat', 'like', "%{$search}%")
                    ->orWhere('k.nama_kategori', 'like', "%{$search}%")
            ))
            ->orderBy('k.nama_kategori')
            ->orderBy('a.nama_alat')
            ->get()
            ->map(fn ($row) => (array) $row)
            ->all();

        if ($this->isStudent($request)) {
            $rows = $this->stripPrice($rows);
        }

        return response()->json($rows);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $rows = $this->baseQuery()->where('a.id', $id)->get();

        if ($rows->isEmpty()) {
            return response()->json(['error' => 'Alat tidak ditemukan'], 404);
        }

        $row = (array) $rows->first();
        if ($this->isStudent($request)) {
            $row = $this->stripPrice([$row])[0];
        }

        return response()->json($row);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nama_alat' => 'required|string',
            'kategori' => 'required|string',
            'kondisi' => 'nullable|string',
            'alat_pendukung' => 'nullable',
            'paket_alat' => 'nullable',
            'stok' => 'nullable|integer',
            'harga_sewa' => 'nullable|integer',
            'deskripsi' => 'nullable|string',
            'gambar' => 'nullable|string',
        ]);

        $nama = trim((string) $data['nama_alat']);
        $namaKategori = trim((string) $data['kategori']);
        if ($nama === '' || $namaKategori === '') {
            return response()->json(['error' => 'Nama Alat dan Kategori wajib diisi.'], 400);
        }

        $kodeAlat = 'ALT-' . random_int(100, 999) . '-' . substr((string) time(), -3);

        return DB::transaction(function () use ($data, $nama, $namaKategori, $kodeAlat) {
            $kategoriId = $this->getOrCreateKategori($namaKategori);

            $alatId = DB::table('m_alat')->insertGetId([
                'kode_alat' => $kodeAlat,
                'kategori_id' => $kategoriId,
                'nama_alat' => $nama,
                'kondisi' => $data['kondisi'] ?? 'Baru',
                'harga_sewa' => (int) ($data['harga_sewa'] ?? 0),
                'stok' => (int) ($data['stok'] ?? 1),
                'deskripsi' => $data['deskripsi'] ?? null,
                'gambar' => $data['gambar'] ?? null,
                'is_active' => 1,
            ]);

            $this->syncRelations($alatId, $data['alat_pendukung'] ?? [], $data['paket_alat'] ?? []);

            return response()->json([
                'message' => 'Alat berhasil ditambahkan.',
                'id' => $alatId,
                'kategori_id' => $kategoriId,
            ], 201);
        });
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'nama_alat' => 'nullable|string',
            'kategori' => 'nullable|string',
            'kondisi' => 'nullable|string',
            'alat_pendukung' => 'nullable',
            'paket_alat' => 'nullable',
            'stok' => 'nullable|integer',
            'harga_sewa' => 'nullable|integer',
            'deskripsi' => 'nullable|string',
            'gambar' => 'nullable|string',
        ]);

        $hasAny = collect($data)->contains(fn ($value) => $value !== null && $value !== '');

        if (!$hasAny) {
            return response()->json(['error' => 'Tidak ada data untuk diubah.'], 400);
        }

        $alat = DB::table('m_alat')->where('id', $id)->first();
        if ($alat === null) {
            return response()->json(['error' => 'Alat tidak ditemukan.'], 404);
        }

        return DB::transaction(function () use ($data, $alat) {
            $kategoriId = $alat->kategori_id;

            if (isset($data['kategori']) && $data['kategori'] !== null && trim((string) $data['kategori']) !== '') {
                $kategoriId = $this->getOrCreateKategori(trim((string) $data['kategori']));
            }

            DB::table('m_alat')->where('id', $alat->id)->update([
                'nama_alat' => array_key_exists('nama_alat', $data) ? trim((string) $data['nama_alat']) : $alat->nama_alat,
                'kategori_id' => $kategoriId,
                'kondisi' => array_key_exists('kondisi', $data) ? $data['kondisi'] : $alat->kondisi,
                'harga_sewa' => array_key_exists('harga_sewa', $data) ? (int) $data['harga_sewa'] : (int) $alat->harga_sewa,
                'stok' => array_key_exists('stok', $data) ? (int) $data['stok'] : (int) $alat->stok,
                'deskripsi' => array_key_exists('deskripsi', $data) ? $data['deskripsi'] : $alat->deskripsi,
                'gambar' => array_key_exists('gambar', $data) ? $data['gambar'] : $alat->gambar,
            ]);

            if (array_key_exists('alat_pendukung', $data) || array_key_exists('paket_alat', $data)) {
                $this->syncRelations(
                    $alat->id,
                    $data['alat_pendukung'] ?? [],
                    $data['paket_alat'] ?? []
                );
            }

            return response()->json(['message' => 'Data alat berhasil diperbarui.']);
        });
    }

    public function destroy(int $id): JsonResponse
    {
        try {
            DB::table('m_alat')->where('id', $id)->delete();

            return response()->json(['message' => 'Alat berhasil dihapus permanen']);
        } catch (Throwable $e) {
            $errorInfo = $e instanceof \Illuminate\Database\QueryException ? ($e->errorInfo[1] ?? null) : null;

            if ($errorInfo === 1451 || $e->getCode() === '23000') {
                DB::table('m_alat')->where('id', $id)->update(['is_active' => 0]);

                return response()->json([
                    'message' => 'Alat dinonaktifkan karena masih tercatat di riwayat peminjaman',
                ]);
            }

            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    private function baseQuery()
    {
        return DB::table('m_alat as a')
            ->join('m_kategori as k', 'k.id', '=', 'a.kategori_id')
            ->select(
                'a.id',
                'a.kode_alat',
                'a.kategori_id',
                'k.nama_kategori as kategori',
                'a.nama_alat',
                'a.nama_alat as nama',
                'a.kondisi',
                'a.harga_sewa',
                'a.stok',
                'a.deskripsi',
                'a.gambar',
                'a.is_active',
                'a.created_at',
                DB::raw("NULL AS spesifikasi"),
                DB::raw("(SELECT GROUP_CONCAT(DISTINCT a2.nama_alat SEPARATOR '\\n') FROM m_alat_pendukung ap JOIN m_alat a2 ON a2.id=ap.alat_id WHERE ap.alat_id=a.id) AS alat_pendukung"),
                DB::raw("(SELECT GROUP_CONCAT(DISTINCT pk.nama_paket SEPARATOR '\\n') FROM m_paket_alat pk WHERE pk.alat_id=a.id) AS paket_alat")
            );
    }

    private function getOrCreateKategori(string $nama): int
    {
        $existing = DB::table('m_kategori')->where('nama_kategori', $nama)->first();
        if ($existing !== null) {
            return (int) $existing->id;
        }

        $slug = Str::slug($nama, '-');
        if ($slug === '') {
            $slug = 'kategori-' . time();
        }

        $attempt = 0;
        while (true) {
            $uniqueSlug = $attempt === 0 ? $slug : $slug . '-' . $attempt;
            try {
                return (int) DB::table('m_kategori')->insertGetId([
                    'nama_kategori' => $nama,
                    'slug' => $uniqueSlug,
                ]);
            } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                $attempt++;
                if ($attempt > 20) {
                    throw $e;
                }
            }
        }
    }

    private function syncRelations(int $alatId, mixed $pendukung, mixed $paket): void
    {
        DB::table('m_alat_pendukung')->where('alat_id', $alatId)->delete();
        foreach ($this->normalizeNames($pendukung) as $nama) {
            DB::table('m_alat_pendukung')->insert([
                'alat_id' => $alatId,
                'nama_pendukung' => $nama,
            ]);
        }

        DB::table('m_paket_alat')->where('alat_id', $alatId)->delete();
        foreach ($this->normalizeNames($paket) as $nama) {
            DB::table('m_paket_alat')->insert([
                'alat_id' => $alatId,
                'nama_paket' => $nama,
            ]);
        }
    }

    private function normalizeNames(mixed $items): array
    {
        if (is_string($items)) {
            $items = preg_split('/[\n,]+/', trim($items)) ?: [];
        }
        if (!is_array($items)) {
            $items = [$items];
        }

        $items = array_map(
            fn ($item) => is_array($item)
                ? (string) ($item['nama'] ?? $item['nama_pendukung'] ?? $item['nama_paket'] ?? '')
                : (string) $item,
            $items
        );

        return array_values(array_unique(array_filter(
            array_map(fn ($item) => trim($item), $items),
            fn ($item) => $item !== ''
        )));
    }

    private function stripPrice(array $rows): array
    {
        foreach ($rows as $key => $row) {
            unset($row['harga_sewa']);
            $rows[$key] = $row;
        }

        return $rows;
    }

    private function isStudent(Request $request): bool
    {
        $session = $request->attributes->get('cinepass_session');

        return ($session['role'] ?? '') === 'student';
    }
}
