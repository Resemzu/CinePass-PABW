<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    public function index(): JsonResponse
    {
        try {
            DB::selectOne('SELECT 1');

            return response()->json([
                'status' => 'ok',
                'database' => config('database.connections.mysql.database'),
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Database belum dapat dihubungi',
            ], 503);
        }
    }
}
