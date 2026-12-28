<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Keranjang extends Model
{
    protected $table = 'keranjang_pinjam';
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = ['user_id', 'session_token'];
}
