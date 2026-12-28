<?php

use App\Http\Controllers\Api\AlatController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\KeranjangController;
use App\Http\Controllers\Api\PengajuanController;
use App\Http\Controllers\Api\PengembalianController;
use App\Http\Controllers\Api\JadwalController;
use Illuminate\Support\Facades\Route;

/*
| API CinePass. Semua endpoint JSON, prefix /api.
| Middleware cp.auth menangkap Bearer/cookie cp_token;
| cp.role memeriksa student/alumni/toolman dan menjaga pemisahan
| logika endpoint di Controller.
*/

Route::post('auth/student', [AuthController::class, 'student']);
Route::post('auth/alumni', [AuthController::class, 'alumni']);
Route::post('auth/toolman', [AuthController::class, 'toolman']);

Route::middleware('cp.auth')->group(function () {
    Route::get('auth/me', [AuthController::class, 'me'])
        ->middleware('cp.role:student,alumni,toolman');
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::put('auth/kode-student', [AuthController::class, 'updateKodeStudent'])
        ->middleware('cp.role:toolman');

    Route::get('health', [HealthController::class, 'index'])
        ->middleware('cp.role:student,alumni,toolman');

    Route::middleware('cp.role:student,alumni')->group(function () {
        Route::post('pengajuan/send-otp', [PengajuanController::class, 'sendOtp']);
        Route::post('pengajuan/verify-otp', [PengajuanController::class, 'verifyOtp']);
        Route::get('pengajuan', [PengajuanController::class, 'index']);
        Route::post('pengajuan', [PengajuanController::class, 'store']);
        Route::put('pengajuan/{id}', [PengajuanController::class, 'update']);
        Route::put('pengajuan/{id}/bukti', [PengajuanController::class, 'uploadBukti']);
        Route::delete('pengajuan/{id}', [PengajuanController::class, 'destroy']);
    });

    Route::middleware('cp.role:toolman')->group(function () {
        Route::get('dashboard', [DashboardController::class, 'index']);
        Route::get('dashboard/{id}', [DashboardController::class, 'show']);
        Route::put('dashboard/{id}', [DashboardController::class, 'update']);
        Route::put('dashboard/{id}/item/{detailId}', [DashboardController::class, 'updateItem']);
        Route::delete('dashboard/{id}', [DashboardController::class, 'destroy']);
    });

    Route::middleware('cp.role:student,alumni,toolman')->group(function () {
        Route::get('alat/kategori', [AlatController::class, 'kategori']);
        Route::get('alat', [AlatController::class, 'index']);
        Route::get('alat/{id}', [AlatController::class, 'show']);

        Route::post('keranjang', [KeranjangController::class, 'store']);
        Route::get('keranjang', [KeranjangController::class, 'index']);
        Route::put('keranjang/{id}', [KeranjangController::class, 'update']);
        Route::delete('keranjang/{id}', [KeranjangController::class, 'destroy']);

        Route::post('jadwal', [JadwalController::class, 'store']);
        Route::get('jadwal', [JadwalController::class, 'index']);
        Route::put('jadwal/{id}', [JadwalController::class, 'update']);
        Route::delete('jadwal/{id}', [JadwalController::class, 'destroy']);

        Route::post('pengembalian', [PengembalianController::class, 'store']);
        Route::get('pengembalian', [PengembalianController::class, 'index']);
        Route::put('pengembalian/{id}', [PengembalianController::class, 'update']);
        Route::delete('pengembalian/{id}', [PengembalianController::class, 'destroy']);
    });

    Route::middleware('cp.role:toolman')->group(function () {
        Route::post('alat', [AlatController::class, 'store']);
        Route::put('alat/{id}', [AlatController::class, 'update']);
        Route::delete('alat/{id}', [AlatController::class, 'destroy']);
    });
});
