<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Tagihan extends Model
{
    protected $table = 't_tagihan';
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = [
        'pengajuan_id',
        'nominal_tagihan',
        'waktu_terbit',
        'batas_waktu_24jam',
        'status_tagihan',
        'bukti_transfer',
        'verified_by',
    ];
}
