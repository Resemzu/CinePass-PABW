<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PengajuanDetail extends Model
{
    protected $table = 't_pengajuan_detail';
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = [
        'pengajuan_id',
        'alat_id',
        'jumlah',
        'harga_satuan',
        'tgl_ambil',
        'tgl_kembali',
        'status_item',
        'tgl_dikembalikan',
        'is_rusak',
        'keterangan_kerusakan',
        'foto_kerusakan',
    ];
}
