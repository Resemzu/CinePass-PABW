<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Alat extends Model
{
    protected $table = 'm_alat';
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = [
        'kode_alat',
        'kategori_id',
        'nama_alat',
        'kondisi',
        'harga_sewa',
        'stok',
        'deskripsi',
        'gambar',
        'is_active',
    ];
}
