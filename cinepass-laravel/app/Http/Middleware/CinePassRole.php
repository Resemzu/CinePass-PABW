<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Murni pengecekan role. Untuk /api/* mengembalikan JSON 401/403;
 * untuk halaman HTML melakukan redirect.
 */
class CinePassRole
{
    /**
     * @param  array<int, string>  $roles
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $session = $request->attributes->get('cinepass_session');
        $allowed = $roles === [] ? ['student', 'alumni', 'toolman'] : $roles;

        if ($session === null || !in_array($session['role'], $allowed, true)) {
            if ($request->is('api/*')) {
                return response()->json([
                    'error' => $session === null
                        ? 'Token JWT tidak ada, tidak valid, atau sudah kedaluwarsa.'
                        : 'Akses ditolak untuk peran Anda.',
                ], $session === null ? 401 : 403);
            }

            $redirect = '/login.html';
            if ($session !== null && in_array('toolman', $allowed, true) && $session['role'] !== 'toolman') {
                $redirect = '/toolman-login.html';
            }
            if ($session === null && in_array('toolman', $allowed, true)) {
                $redirect = '/toolman-login.html';
            }

            return redirect()->to($redirect);
        }

        return $next($request);
    }
}
