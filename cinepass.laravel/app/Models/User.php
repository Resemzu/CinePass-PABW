<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    protected $table = 'users';
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = [
        'nama_lengkap',
        'email',
        'password_hash',
        'role',
        'no_identitas',
        'kelas_angkatan',
        'no_telepon',
    ];

    protected $hidden = ['password_hash'];
}
