<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Jadwal;
use App\Models\Pengajuan;
use App\Models\PengajuanDetail;
use App\Models\Tagihan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(): JsonResponse
    {
        $countMenunggu = DB::table('t_pengajuan')->where('status', 'Diajukan')->count();
        $countSelesai = DB::table('t_pengajuan')->where('status', 'Selesai')->count();
        $countAlat = DB::table('m_alat')->where('is_active', 1)->count();

        $all = Pengajuan::query()
            ->orderByDesc('created_at')
            ->get();

        foreach ($all as $row) {
            $meta = DB::table('t_pengajuan_detail as pd')
                ->join('m_alat as a', 'a.id', '=', 'pd.alat_id')
                ->join('m_kategori as k', 'k.id', '=', 'a.kategori_id')
                ->where('pd.pengajuan_id', $row->id)
                ->selectRaw('MIN(pd.tgl_ambil) AS tgl_ambil')
                ->selectRaw('MAX(pd.tgl_kembali) AS tgl_kembali')
                ->selectRaw('MAX(pd.is_rusak) AS has_masalah')
                ->selectRaw("GROUP_CONCAT(DISTINCT k.nama_kategori SEPARATOR ', ') AS kategori_list")
                ->first();

            $row->tgl_ambil = $meta?->tgl_ambil;
            $row->tgl_kembali = $meta?->tgl_kembali;
            $row->has_masalah = (bool) ($meta?->has_masalah ?? false);
            $row->kategori_list = $meta?->kategori_list ?? '-';
        }

        return response()->json([
            'stats' => [
                'menunggu' => $countMenunggu,
                'selesai' => $countSelesai,
                'alat' => $countAlat,
            ],
            'diajukan' => $all->where('status', 'Diajukan')->values()->all(),
            'terambil' => $all->where(fn ($row) => in_array($row->status, ['Approved', 'Terambil'], true))->values()->all(),
            'jadwal' => $all->reject(fn ($row) => in_array($row->status, ['Decline', 'Selesai'], true))->values()->all(),
            'history' => $all->where(fn ($row) => in_array($row->status, ['Selesai', 'Decline'], true))->values()->all(),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $detail = Pengajuan::find($id);
        if ($detail === null) {
            return response()->json(['error' => 'Data pengajuan tidak ditemukan'], 404);
        }

        if ($detail->role !== 'Alumni') {
            $detail->bukti_pembayaran = null;
        }

        $items = DB::table('t_pengajuan_detail as pd')
            ->join('m_alat as a', 'a.id', '=', 'pd.alat_id')
            ->join('m_kategori as k', 'k.id', '=', 'a.kategori_id')
            ->where('pd.pengajuan_id', $detail->id)
            ->select(
                'pd.*',
                'a.nama_alat',
                'a.gambar',
                'a.harga_sewa',
                'a.kondisi',
                'k.nama_kategori'
            )
            ->orderBy('pd.id')
            ->get();

        $detail->items = $items;
        $detail->has_masalah = $items->contains(
            fn ($item) => $item->is_rusak === 1 || $item->status_item === 'bermasalah'
        );

        $detail->tagihan = $detail->role === 'Alumni'
            ? Tagihan::where('pengajuan_id', $detail->id)->first()
            : null;

        return response()->json($detail);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $pengajuan = Pengajuan::find($id);
        if ($pengajuan === null) {
            return response()->json(['error' => 'Data pengajuan tidak ditemukan'], 404);
        }

        $data = $request->validate([
            'status' => 'nullable|string',
            'alasan_decline' => 'nullable|string',
            'action' => 'nullable|string',
        ]);

        if ($data['action'] === 'minta_kembali') {
            $pengajuan->update([
                'status_pengembalian' => 'Diminta Kembali',
                'tgl_minta_kembali' => now(),
            ]);

            return response()->json(['message' => 'Permintaan pengembalian alat telah dikirim!']);
        }

        $status = $data['status'] ?? $pengajuan->status;
        $statusPengembalian = 'Belum Diambil';
        $statusJadwal = 'aktif';

        if (in_array($status, ['Terambil', 'Approved'], true)) {
            $statusPengembalian = 'Masih Pakai';
        }
        if ($status === 'Selesai') {
            $statusPengembalian = 'Selesai';
            $statusJadwal = 'selesai';
        }
        if ($status === 'Decline') {
            $statusPengembalian = 'Belum Diambil';
            $statusJadwal = 'batal';
        }

        $pengajuan->update([
            'status' => $status,
            'status_pengembalian' => $statusPengembalian,
            'alasan_decline' => $data['alasan_decline'] ?? null,
        ]);

        Jadwal::where('pengajuan_id', $pengajuan->id)->update(['status_jadwal' => $statusJadwal]);

        return response()->json(['message' => 'Status transaksi diperbarui']);
    }

    public function updateItem(Request $request, int $id, int $detailId): JsonResponse
    {
        $statusItem = $request->input('status_item', 'dipinjam');
        $isRusak = $request->boolean('is_rusak') ? 1 : 0;
        $keterangan = $request->input('keterangan_kerusakan');
        $foto = $request->input('foto_kerusakan');

        $updated = PengajuanDetail::where('id', $detailId)
            ->where('pengajuan_id', $id)
            ->update([
                'status_item' => $statusItem,
                'is_rusak' => $isRusak,
                'keterangan_kerusakan' => $keterangan ?: null,
                'foto_kerusakan' => $foto ?: null,
                'tgl_dikembalikan' => $statusItem === 'dikembalikan' ? now() : null,
            ]);

        if ($updated === 0) {
            return response()->json(['error' => 'Detail pengajuan tidak ditemukan'], 404);
        }

        return response()->json(['message' => 'Data kondisi/kerusakan alat disimpan']);
    }

    public function destroy(int $id): JsonResponse
    {
        $pengajuan = Pengajuan::find($id);
        if ($pengajuan === null) {
            return response()->json(['error' => 'Data pengajuan tidak ditemukan'], 404);
        }

        $pengajuan->delete();

        return response()->json(['message' => 'Transaksi dihapus']);
    }
}
