<?php
declare(strict_types=1);

/**
 * Middleware/helper JWT CinePass PHP.
 * File ini murni utility: tanpa routing HTTP dan tanpa endpoint login.
 * JWT HS256 dibuat manual dengan hash_hmac('sha256', ...).
 */

define('CP_JWT_SECRET', getenv('JWT_SECRET') ?: 'cinepass-tefa-jwt-secret-2026-ganti-di-prod');
const CP_TOKEN_COOKIE = 'cp_token';
const CP_JWT_TTL = 43200; // 12 jam

function base64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64UrlDecode(string $data): string
{
    $pad = strlen($data) % 4;
    if ($pad !== 0) {
        $data .= str_repeat('=', 4 - $pad);
    }

    $decoded = base64_decode(strtr($data, '-_', '+/'), true);
    return $decoded === false ? '' : $decoded;
}

/** Buat JWT HS256. Payload ditambahkan iat/exp bila belum ada. */
function jwtEncode(array $payload, ?string $secret = null, ?int $ttl = null): string
{
    $secret = $secret ?? CP_JWT_SECRET;
    $ttl = $ttl ?? CP_JWT_TTL;
    $now = time();

    $header = ['alg' => 'HS256', 'typ' => 'JWT'];
    $payload = $payload + ['iat' => $now, 'exp' => $now + $ttl];

    $headerB64 = base64UrlEncode(json_encode($header, JSON_UNESCAPED_SLASHES));
    $payloadB64 = base64UrlEncode(json_encode($payload, JSON_UNESCAPED_SLASHES));
    $signingInput = $headerB64 . '.' . $payloadB64;
    $signature = base64UrlEncode(hash_hmac('sha256', $signingInput, $secret, true));

    return $signingInput . '.' . $signature;
}

/** Verifikasi JWT HS256; kembalikan payload atau null. */
function jwtVerify(string $token, ?string $secret = null): ?array
{
    $secret = $secret ?? CP_JWT_SECRET;
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }

    [$headerB64, $payloadB64, $signatureB64] = $parts;
    $header = json_decode(base64UrlDecode($headerB64), true);
    $payload = json_decode(base64UrlDecode($payloadB64), true);

    if (!is_array($header) || !is_array($payload)) {
        return null;
    }
    if (($header['alg'] ?? '') !== 'HS256') {
        return null;
    }

    $expected = base64UrlEncode(hash_hmac('sha256', $headerB64 . '.' . $payloadB64, $secret, true));
    if (!hash_equals($expected, $signatureB64)) {
        return null;
    }
    if (isset($payload['exp']) && (int) $payload['exp'] < time()) {
        return null;
    }

    return $payload;
}

/** Parse header Cookie menjadi array. */
function parseCookies(?string $cookieHeader): array
{
    $cookies = [];
    if ($cookieHeader === null || $cookieHeader === '') {
        return $cookies;
    }

    foreach (explode(';', $cookieHeader) as $pair) {
        $idx = strpos($pair, '=');
        if ($idx === false) {
            continue;
        }
        $key = trim(substr($pair, 0, $idx));
        $value = trim(substr($pair, $idx + 1));
        $cookies[$key] = rawurldecode($value);
    }

    return $cookies;
}

/** Ambil token dari Authorization Bearer, lalu fallback cookie cp_token. */
function extractToken(?array $request = null): ?string
{
    $request = $request ?? $_SERVER;

    $authorization = $request['HTTP_AUTHORIZATION'] ?? $request['authorization'] ?? '';
    if (preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)) {
        return trim($matches[1]);
    }

    $cookies = parseCookies($request['HTTP_COOKIE'] ?? $request['cookie'] ?? null);
    return $cookies[CP_TOKEN_COOKIE] ?? null;
}

/** Bangun session dari JWT; null bila token tidak ada/tidak valid. */
function attachSession(?array $request = null): ?array
{
    $request = $request ?? $_SERVER;
    $token = extractToken($request);
    if ($token === null) {
        return null;
    }

    $payload = jwtVerify($token);
    if ($payload === null) {
        return null;
    }

    $session = [
        'jti' => isset($payload['jti']) ? (string) $payload['jti'] : null,
        'user_id' => isset($payload['user_id']) ? (int) $payload['user_id'] : null,
        'role' => isset($payload['role']) ? (string) $payload['role'] : null,
        'nama' => isset($payload['nama']) ? (string) $payload['nama'] : null,
        'email' => isset($payload['email']) ? (string) $payload['email'] : null,
        'has_kartu' => !empty($payload['has_kartu']),
    ];

    // Memudahkan API/halaman membaca session, tanpa menyentuh routing.
    $GLOBALS['cinepass_session'] = $session;

    return $session;
}

/** Validasi peran API. Kembalikan error JSON (dengan status) bila ditolak. */
function requireApiRole(?array $session, array $allowedRoles): ?array
{
    if ($session === null) {
        return [
            'error' => 'Token JWT tidak ada, tidak valid, atau sudah kedaluwarsa.',
            'status' => 401,
        ];
    }

    if (!in_array($session['role'], $allowedRoles, true)) {
        return [
            'error' => 'Akses ditolak untuk peran Anda.',
            'status' => 403,
        ];
    }

    return null;
}

/** Validasi peran halaman HTML. Kembalikan ok/redirect. */
function requirePageRole(?array $session, array $allowedRoles, string $redirectUrl): array
{
    if ($session === null || !in_array($session['role'], $allowedRoles, true)) {
        return ['ok' => false, 'redirect' => $redirectUrl];
    }

    return ['ok' => true];
}
