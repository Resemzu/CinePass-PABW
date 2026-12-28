<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AuthController extends Controller
{
    private const SESSION_HOURS = 12;
    private const COOKIE = 'cp_token';

    public function student(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => 'required|string|digits:5']);

        $setting = DB::table('m_pengaturan_akses')
            ->where('kunci', 'kode_student')
            ->first();
        $validCode = (string) ($setting?->nilai ?? '11111');

        if (!hash_equals($validCode, (string) $data['code'])) {
            return response()->json(['error' => 'Kode verifikasi tidak valid. Hubungi Toolman.'], 401);
        }

        [$token, $cookie] = $this->issueToken([
            'user_id' => null,
            'role' => 'student',
            'nama' => 'Peserta Didik',
            'email' => null,
        ]);

        return response()->json([
            'message' => 'Login Student berhasil',
            'role' => 'student',
            'token' => $token,
            'redirect' => '/index.html',
        ])->withCookie($cookie);
    }

    public function alumni(Request $request): JsonResponse
    {
        $data = $request->validate([
            'foto_kartu' => 'required|string',
            'file_name' => 'nullable|string',
        ]);

        $fotoKartu = (string) $data['foto_kartu'];
        $fileName = (string) ($data['file_name'] ?? '');
        $isImageDataUrl = preg_match('#^data:image/(jpeg|png|gif|webp|heic|heif);base64,#', $fotoKartu) === 1;
        $isAllowedExtension = preg_match('/\.(jpe?g|png|heic|heif|webp)$/i', $fileName) === 1;

        if (!$isImageDataUrl && !$isAllowedExtension) {
            return response()->json(['error' => 'Upload 1 file foto berformat jpg, png, atau heic.'], 400);
        }
        if (strlen($fotoKartu) > 10 * 1024 * 1024) {
            return response()->json(['error' => 'Ukuran foto maksimal sekitar 7 MB.'], 400);
        }

        [$token, $cookie] = $this->issueToken([
            'user_id' => null,
            'role' => 'alumni',
            'nama' => 'Alumni',
            'email' => null,
        ], $fotoKartu);

        return response()->json([
            'message' => 'Login Alumni berhasil',
            'role' => 'alumni',
            'token' => $token,
            'redirect' => '/index.html',
        ])->withCookie($cookie);
    }

    public function toolman(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $this->ensureDefaultToolman();

        $user = User::where('email', $data['email'])
            ->where('role', 'toolman')
            ->first();

        if ($user === null || !password_verify((string) $data['password'], (string) $user->password_hash)) {
            return response()->json(['error' => 'Email atau password Toolman salah.'], 401);
        }

        [$token, $cookie] = $this->issueToken([
            'user_id' => (int) $user->id,
            'role' => 'toolman',
            'nama' => (string) $user->nama_lengkap,
            'email' => (string) $user->email,
        ]);

        return response()->json([
            'message' => 'Login Toolman berhasil',
            'role' => 'toolman',
            'token' => $token,
            'redirect' => '/dashboard.html',
        ])->withCookie($cookie);
    }

    public function me(Request $request): JsonResponse
    {
        $session = $request->attributes->get('cinepass_session');

        if ($session === null) {
            return response()->json(['authenticated' => false], 401);
        }

        return response()->json([
            'authenticated' => true,
            'role' => $session['role'],
            'nama' => $session['nama'] ?? null,
            'email' => $session['email'] ?? null,
            'has_kartu' => !empty($session['has_kartu']),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $session = $request->attributes->get('cinepass_session');
        $oldRole = $session['role'] ?? null;

        if ($session !== null && !empty($session['jti'])) {
            DB::table('t_sessions')->where('token', $session['jti'])->delete();
        }

        $cookie = cookie(self::COOKIE, '', -1, '/', null, false, true, false, 'lax');

        return response()->json([
            'message' => 'Berhasil logout',
            'redirect' => $oldRole === 'toolman' ? '/toolman-login.html' : '/login.html',
        ])->withCookie($cookie);
    }

    public function updateKodeStudent(Request $request): JsonResponse
    {
        $data = $request->validate(['kode' => 'required|string|digits:5']);

        DB::table('m_pengaturan_akses')->updateOrInsert(
            ['kunci' => 'kode_student'],
            [
                'nilai' => (string) $data['kode'],
                'keterangan' => 'Kode verifikasi 5 digit Peserta Didik',
            ]
        );

        return response()->json([
            'message' => 'Kode akses Student diperbarui.',
            'kode' => $data['kode'],
        ]);
    }

    /** @return array{0: string, 1: \Illuminate\Cookie\Cookie} */
    private function issueToken(array $payload, ?string $kartuIdentitas = null): array
    {
        $jti = bin2hex(random_bytes(32));

        if ($kartuIdentitas !== null) {
            DB::table('t_sessions')->insert([
                'token' => $jti,
                'user_id' => $payload['user_id'] ?? null,
                'role' => $payload['role'],
                'nama' => $payload['nama'] ?? null,
                'email' => $payload['email'] ?? null,
                'kartu_identitas' => $kartuIdentitas,
                'expired_at' => now()->addHours(self::SESSION_HOURS),
            ]);
        }

        $token = app(JwtService::class)->encode($payload + ['jti' => $jti]);
        $cookie = cookie(self::COOKIE, $token, self::SESSION_HOURS * 60, '/', null, false, true, false, 'lax');

        return [$token, $cookie];
    }

    private function ensureDefaultToolman(): void
    {
        $email = 'toolman@cinepass.sch.id';
        $user = User::where('email', $email)->where('role', 'toolman')->first();

        if ($user === null) {
            User::create([
                'nama_lengkap' => 'Staf Toolman TeFa',
                'email' => $email,
                'password_hash' => password_hash('toolman123', PASSWORD_DEFAULT),
                'role' => 'toolman',
                'no_identitas' => 'NIP-198801',
                'kelas_angkatan' => 'TeFa Perfilman',
            ]);
            return;
        }

        $hash = (string) $user->password_hash;
        $info = password_get_info($hash);
        $isPhpHash = !empty($info['algo']) && $info['algo'] !== 0;

        if (!$isPhpHash || !password_verify('toolman123', $hash)) {
            $user->update(['password_hash' => password_hash('toolman123', PASSWORD_DEFAULT)]);
        }
    }
}
