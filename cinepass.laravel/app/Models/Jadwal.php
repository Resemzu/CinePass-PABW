<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Jadwal extends Model
{
    protected $table = 't_jadwal';
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = [
        'pengajuan_id',
        'alat_id',
        'jenis_jadwal',
        'keterangan',
        'waktu_mulai',
        'waktu_selesai',
        'jumlah_unit',
        'status_jadwal',
    ];
}
