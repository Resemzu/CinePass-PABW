<?php

namespace App\Services;

use Throwable;

/**
 * JWT HS256 mandiri (tanpa Composer/package tambahan).
 * Pemisahan header/payload/signature memakai base64url; signature dengan hash_hmac('sha256', ...).
 */
class JwtService
{
    public function encode(array $payload): string
    {
        $secret = (string) config('jwt.secret');
        $ttl = (int) config('jwt.ttl', 43200);
        $now = time();

        $header = ['alg' => 'HS256', 'typ' => 'JWT'];
        $payload = $payload + ['iat' => $now, 'exp' => $now + $ttl];

        $headerB64 = $this->base64UrlEncode(json_encode($header, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $payloadB64 = $this->base64UrlEncode(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $signingInput = $headerB64 . '.' . $payloadB64;
        $signature = $this->base64UrlEncode(hash_hmac('sha256', $signingInput, $secret, true));

        return $signingInput . '.' . $signature;
    }

    public function decode(string $token): ?array
    {
        $secret = (string) config('jwt.secret');
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;
        $header = json_decode($this->base64UrlDecode($headerB64), true);
        $payload = json_decode($this->base64UrlDecode($payloadB64), true);

        if (!is_array($header) || !is_array($payload)) {
            return null;
        }
        if (($header['alg'] ?? '') !== 'HS256') {
            return null;
        }

        $expected = $this->base64UrlEncode(hash_hmac('sha256', $headerB64 . '.' . $payloadB64, $secret, true));
        if (!hash_equals($expected, $signatureB64)) {
            return null;
        }
        if (isset($payload['exp']) && (int) $payload['exp'] < time()) {
            return null;
        }

        return $payload;
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string
    {
        $pad = strlen($data) % 4;
        if ($pad !== 0) {
            $data .= str_repeat('=', 4 - $pad);
        }

        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }
}
