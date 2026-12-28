<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Pengajuan extends Model
{
    protected $table = 't_pengajuan';
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = [
        'kode_ajuan',
        'user_id',
        'nama',
        'kelas',
        'email',
        'role',
        'alasan_peminjaman',
        'status',
        'status_pengembalian',
        'alasan_decline',
        'total_harga',
        'bukti_pembayaran',
        'email_verified',
        'tgl_minta_kembali',
    ];
}
