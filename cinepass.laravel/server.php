<?php

/**
 * Router khusus untuk `php artisan serve`.
 * File statis (CSS/JS/gambar/uploads) tetap dilayani langsung, tetapi
 * halaman HTML (.html) selalu melewati Laravel agar routes/web.php
 * tetap dapat menegakkan sesi/role sebelum mengirim file.
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($path !== '/') {
    $file = __DIR__ . '/public' . $path;

    if (is_file($file) && !preg_match('/\.html?$/i', $path)) {
        return false;
    }
}

require __DIR__ . '/public/index.php';
