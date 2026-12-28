<?php
declare(strict_types=1);

/**
 * Health check database. Wajib JWT; mengembalikan JSON.
 */

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../middleware/auth.php';

$session = attachSession();
$error = requireApiRole($session, ['student', 'alumni', 'toolman']);
if ($error !== null) {
    json_response($error, (int) $error['status']);
}

try {
    db()->query('SELECT 1');
    json_response(['status' => 'ok', 'database' => 'cinepass_db']);
} catch (Throwable $e) {
    http_response_code(503);
    json_response([
        'status' => 'error',
        'message' => 'Database belum dapat dihubungi',
    ]);
}
