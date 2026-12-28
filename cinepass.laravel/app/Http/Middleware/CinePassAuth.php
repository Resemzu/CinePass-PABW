<?php

namespace App\Http\Middleware;

use App\Services\JwtService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Murni extractor/verifier JWT untuk CinePass.
 * Tidak memuat logika endpoint/routing; hanya menempelkan session ke request.
 */
class CinePassAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->extractToken($request);
        $session = $token ? app(JwtService::class)->decode($token) : null;

        if ($session !== null) {
            $request->attributes->set('cinepass_session', $session);
        }

        return $next($request);
    }

    private function extractToken(Request $request): ?string
    {
        $authorization = $request->header('Authorization');
        if (is_string($authorization) && preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)) {
            return trim($matches[1]);
        }

        return $request->cookie('cp_token') ?: null;
    }
}
