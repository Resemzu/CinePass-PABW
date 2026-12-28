<?php

use App\Services\JwtService;
use Illuminate\Http\Request;

/*
 * Halaman HTML vanilla disajikan dan dilindungi di sini.
 * API tetap di routes/api.php dan hanya mengembalikan JSON.
 *
 * File HTML entri berada di public/pages/ (salinan public/) supaya
 * `php artisan serve` tidak melayani file statis secara langsung dan
 * melewati guard di bawah.
 */
function cinePassSession(Request $request): ?array
{
    $token = null;
    $authorization = $request->header('Authorization');

    if (is_string($authorization) && preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches) === 1) {
        $token = trim($matches[1]);
    }
    if ($token === null) {
        $token = $request->cookie('cp_token');
    }

    return $token ? app(JwtService::class)->decode($token) : null;
}

function cinePassHtml(string $file)
{
    $path = public_path('pages/' . $file);

    if (!is_file($path)) {
        abort(404);
    }

    return response()->file($path);
}

function cinePassRedirect(string $path)
{
    return redirect()->away(url($path));
}

Route::get('/', function (Request $request) {
    $session = cinePassSession($request);

    if ($session !== null && in_array($session['role'], ['student', 'alumni'], true)) {
        return cinePassRedirect('/index.html');
    }

    if ($session !== null && $session['role'] === 'toolman') {
        return cinePassRedirect('/dashboard.html');
    }

    return cinePassRedirect('/login.html');
});

Route::get('/login.html', function (Request $request) {
    $session = cinePassSession($request);

    if ($session !== null && in_array($session['role'], ['student', 'alumni'], true)) {
        return cinePassRedirect('/index.html');
    }

    if ($session !== null && $session['role'] === 'toolman') {
        return cinePassRedirect('/toolman-login.html');
    }

    return cinePassHtml('login.html');
});

Route::get('/toolman-login.html', function (Request $request) {
    $session = cinePassSession($request);

    if ($session !== null && $session['role'] === 'toolman') {
        return cinePassRedirect('/dashboard.html');
    }

    return cinePassHtml('toolman-login.html');
});

Route::get('/index.html', function (Request $request) {
    $session = cinePassSession($request);

    if ($session === null || !in_array($session['role'], ['student', 'alumni'], true)) {
        return cinePassRedirect('/login.html');
    }

    return cinePassHtml('index.html');
});

Route::get('/form-ajuan.html', function (Request $request) {
    $session = cinePassSession($request);

    if ($session === null || !in_array($session['role'], ['student', 'alumni'], true)) {
        return cinePassRedirect('/login.html');
    }

    return cinePassHtml('form-ajuan.html');
});

Route::get('/pengajuan.html', function (Request $request) {
    $session = cinePassSession($request);

    if ($session === null || !in_array($session['role'], ['student', 'alumni'], true)) {
        return cinePassRedirect('/login.html');
    }

    return cinePassHtml('pengajuan.html');
});

Route::get('/detail.html', function (Request $request) {
    $session = cinePassSession($request);

    if ($session === null || !in_array($session['role'], ['student', 'alumni'], true)) {
        return cinePassRedirect('/login.html');
    }

    return cinePassHtml('detail.html');
});

Route::get('/history-detail.html', function (Request $request) {
    $session = cinePassSession($request);

    if ($session === null || !in_array($session['role'], ['student', 'alumni'], true)) {
        return cinePassRedirect('/login.html');
    }

    return cinePassHtml('history-detail.html');
});

Route::get('/dashboard.html', function (Request $request) {
    $session = cinePassSession($request);

    if ($session === null || $session['role'] !== 'toolman') {
        return cinePassRedirect('/toolman-login.html');
    }

    return cinePassHtml('dashboard.html');
});

Route::get('/alat.html', function (Request $request) {
    $session = cinePassSession($request);

    if ($session === null || $session['role'] !== 'toolman') {
        return cinePassRedirect('/toolman-login.html');
    }

    return cinePassHtml('alat.html');
});

Route::get('/toolman', function (Request $request) {
    $session = cinePassSession($request);

    if ($session !== null && $session['role'] === 'toolman') {
        return cinePassRedirect('/dashboard.html');
    }

    return cinePassRedirect('/toolman-login.html');
});
