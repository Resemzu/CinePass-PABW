<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OtpVerification extends Model
{
    protected $table = 't_otp_verifikasi';
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = ['email', 'kode_otp', 'expired_at', 'is_used'];
}
