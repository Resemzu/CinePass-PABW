<?php
declare(strict_types=1);

/**
 * Router untuk PHP built-in server: php -S localhost:8000 router.php
 * - /api/<resource>/... -> api/<resource>.php
 * - halaman HTML -> guard peran lalu melayani public/
 * - /uploads/... dan aset statis -> public/
 */

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/middleware/auth.php';

/** Melayani file statis di bawah public/ dengan aman. */
function serve_public(string $relativePath): void
{
    $root = realpath(__DIR__ . '/public');
    $target = realpath(__DIR__ . '/public/' . ltrim($relativePath, '/'));
    if ($root === false || $target === false || !str_starts_with($target, $root . '/')) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo '404 Not Found';
        exit;
    }

    $mime = match (true) {
        str_ends_with($target, '.html') => 'text/html; charset=utf-8',
        str_ends_with($target, '.css') => 'text/css; charset=utf-8',
        str_ends_with($target, '.js') => 'application/javascript; charset=utf-8',
        str_ends_with($target, '.json') => 'application/json; charset=utf-8',
        str_ends_with($target, '.svg') => 'image/svg+xml',
        str_ends_with($target, '.png') => 'image/png',
        str_ends_with($target, '.jpg') || str_ends_with($target, '.jpeg') => 'image/jpeg',
        str_ends_with($target, '.gif') => 'image/gif',
        str_ends_with($target, '.webp') => 'image/webp',
        str_ends_with($target, '.ico') => 'image/x-icon',
        str_ends_with($target, '.woff') => 'font/woff',
        str_ends_with($target, '.woff2') => 'font/woff2',
        default => 'application/octet-stream',
    };

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($target));
    readfile($target);
    exit;
}

$path = request_path();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$session = attachSession();

// API: satu file per resource, sendiri-sendiri mendispatch sub-endpoint.
if (str_starts_with($path, '/api/')) {
    $resource = explode('/', ltrim(substr($path, 5), '/'))[0];
    $apiFile = __DIR__ . '/api/' . $resource . '.php';
    if (is_file($apiFile)) {
        require_once $apiFile;
        exit;
    }
    json_error('Endpoint API tidak ditemukan: ' . $method . ' ' . $path, 404);
}

// Upload file pengembalian dan aset statis.
if (str_starts_with($path, '/uploads/')) {
    serve_public($path);
}

// Halaman login/toolman dan root.
if ($path === '/') {
    if ($session !== null && $session['role'] === 'toolman') {
        header('Location: /dashboard.html', true, 302);
        exit;
    }
    if ($session !== null && in_array($session['role'], ['student', 'alumni'], true)) {
        header('Location: /index.html', true, 302);
        exit;
    }
    header('Location: /login.html', true, 302);
    exit;
}

if ($path === '/toolman') {
    if ($session !== null && $session['role'] === 'toolman') {
        header('Location: /dashboard.html', true, 302);
        exit;
    }
    serve_public('/toolman-login.html');
}

if ($path === '/login.html') {
    if ($session !== null && $session['role'] === 'toolman') {
        header('Location: /toolman-login.html', true, 302);
        exit;
    }
    if ($session !== null && in_array($session['role'], ['student', 'alumni'], true)) {
        header('Location: /index.html', true, 302);
        exit;
    }
    serve_public('/login.html');
}

if ($path === '/toolman-login.html') {
    if ($session !== null && $session['role'] === 'toolman') {
        header('Location: /dashboard.html', true, 302);
        exit;
    }
    serve_public('/toolman-login.html');
}

// Guard halaman HTML Student/Alumni dan Toolman.
$pageGuards = [
    'index.html' => [['student', 'alumni'], '/login.html'],
    'cinepass.html' => [['student', 'alumni'], '/login.html'],
    'cinepass-template.html' => [['student', 'alumni'], '/login.html'],
    'form-ajuan.html' => [['student', 'alumni'], '/login.html'],
    'pengajuan.html' => [['student', 'alumni'], '/login.html'],
    'dashboard.html' => [['toolman'], '/toolman-login.html'],
    'alat.html' => [['toolman'], '/toolman-login.html'],
    'detail.html' => [['toolman'], '/toolman-login.html'],
    'history-detail.html' => [['toolman'], '/toolman-login.html'],
];

$basename = basename($path);
if (isset($pageGuards[$basename])) {
    [$allowedRoles, $redirect] = $pageGuards[$basename];
    $guard = requirePageRole($session, $allowedRoles, $redirect);
    if (!$guard['ok']) {
        header('Location: ' . $redirect, true, 302);
        exit;
    }
    serve_public($path);
}

// Aset CSS/JS/gambar/undefined statis.
if (is_file(__DIR__ . '/public' . $path)) {
    serve_public($path);
}

http_response_code(404);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['error' => 'Halaman atau file tidak ditemukan.']);
exit;
