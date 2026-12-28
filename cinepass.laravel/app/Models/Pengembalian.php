<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Pengembalian extends Model
{
    protected $table = 'pengembalian';
    protected $primaryKey = 'id_pengembalian';
    public $timestamps = false;

    protected $fillable = [
        'alat_id',
        'peminjam',
        'tanggal_kembali',
        'waktu_kembali',
        'kondisi',
        'laporan_kerusakan',
        'catatan_toolman',
        'foto_kerusakan',
    ];
}
