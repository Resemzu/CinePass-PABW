<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KeranjangDetail extends Model
{
    protected $table = 'keranjang_pinjam_detail';
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = [
        'keranjang_id',
        'alat_id',
        'jumlah',
        'tgl_ambil',
        'tgl_kembali',
    ];
}
