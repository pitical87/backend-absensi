<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\BatasiPercobaanLogin;
use App\Http\Controllers\Concerns\LaporResetDitolak;
use App\Http\Controllers\Concerns\TerbitkanTokenMobile;
use App\Http\Controllers\Controller;
use App\Mail\ResetPasswordMail;
use App\Models\ApiToken;
use App\Models\Notifikasi;
use App\Models\Profesi;
use App\Models\SubUnit;
use App\Models\UnitKerja;
use App\Models\User;
use App\Services\AtasanLangsungService;
use App\Services\StrukturService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    use BatasiPercobaanLogin;
    use LaporResetDitolak;
    use TerbitkanTokenMobile;

    private const RESET_EXP_MENIT = 60;

    public function login(Request $req): JsonResponse
    {

        $email = $req->input('email');
        $password = $req->input('password');
        $ip = $req->ip();

        // Kosong dari form JSON terubah null oleh middleware, jadi periksa tipe
        // juga; sebelumnya null lolos ke bawah dan berakhir jadi galat 500.
        if (! is_string($email) || ! is_string($password) || trim($email) === '' || $password === '') {
            return response()->json([
                'sukses' => false,
                'pesan' => 'Email dan password harus diisi.',

            ], 422);
        }

        // rate limiting
        $sisa = $this->sisaBlokir($email, $ip);
        if ($sisa > 0) {
            return response()->json([
                'sukses' => false,
                'pesan' => "Terlalu banyak gagal. Coba lagi dalam {$sisa} menit.",
            ], 429);
        }

        $user = User::where('email', $email)->where('role', '!=', 'admin')->first();
        if (! $user || ! password_verify($password, $user->password_hash)) {
            $this->catatPercobaan($email, $ip, false, 'api');
            $tersisa = $this->sisaPercobaan($email, $ip);
            $msg = 'Email atau password tidak valid';
            if ($tersisa <= 2) {
                $msg .= " Sisa {$tersisa} percobaan sebelum akses ditunda.";
            }

            return response()->json(['sukses' => false, 'pesan' => $msg], 401);
        }
        if ($user->status !== 'aktif') {
            return response()->json([
                'sukses' => false,
                'pesan' => 'Akun Anda dinonaktifkan. Hubungi administrator.',
            ], 403);
        }
        $this->catatPercobaan($email, $ip, true, 'api');
        $this->hapusPercobaanGagal($email);

        return $this->terbitkanTokenMobile($req, $user, $ip, $user->nama_lengkap.' masuk dari aplikasi mobile');

    }

    public function registerDataMaster(Request $req): JsonResponse
    {
        $payload = Cache::remember('mobile_register_master', 300, function (): array {
            $struktur = app(StrukturService::class);

            $atasanPilihan = User::where('role', '!=', 'admin')
                ->where('status', 'aktif')
                ->orderBy('nama_lengkap')
                ->get(['id', 'nama_lengkap']);
            $atasanMap = $atasanPilihan->pluck('nama_lengkap', 'id');

            $sub = [];
            foreach (SubUnit::orderBy('unit_kerja_id')->orderBy('id')->get() as $s) {
                $atasanId = $s->atasan_id && $atasanMap->has((int) $s->atasan_id)
                    ? (int) $s->atasan_id
                    : null;
                $sub[(int) $s->unit_kerja_id][] = [
                    'id' => (int) $s->id,
                    'nama' => $s->nama,
                    'atasan_id' => $atasanId,
                    'atasan_nama' => $atasanId ? (string) $atasanMap->get($atasanId) : null,
                ];
            }

            $unitList = UnitKerja::orderBy('id')->get()
                ->map(function ($u) use ($atasanMap) {
                    $atasanId = $u->atasan_id && $atasanMap->has((int) $u->atasan_id)
                        ? (int) $u->atasan_id
                        : null;

                    return [
                        'id' => (int) $u->id,
                        'nama' => $u->nama,
                        'punya_sub' => (bool) $u->punya_sub,
                        'atasan_id' => $atasanId,
                        'atasan_nama' => $atasanId ? (string) $atasanMap->get($atasanId) : null,
                    ];
                })
                ->values()
                ->all();

            $profList = Profesi::orderBy('id')->get()
                ->map(fn ($p) => ['id' => (int) $p->id, 'nama' => $p->nama])
                ->values()
                ->all();

            return [
                'sukses' => true,
                'unit' => $unitList,
                'sub' => $sub,
                'profesi' => $profList,
                'jabatan' => $struktur->pilihan(),
                'kategori_jabatan' => kategori_jabatan_list(),
                'posisi' => posisi_list(),
                'seksi_pembina' => array_merge(
                    $struktur->pilihan()['Kepala Seksi'] ?? [],
                    $struktur->pilihan()['Kepala Sub Bagian'] ?? []
                ),
            ];
        });

        return response()->json($payload);
    }

    public function register(
        Request $req,
        StrukturService $struktur,
        AtasanLangsungService $atasanServis
    ): JsonResponse {
        $d = [
            'nama_lengkap' => trim((string) $req->input('nama_lengkap')),
            'tempat_lahir' => trim((string) $req->input('tempat_lahir')),
            'tanggal_lahir' => $req->input('tanggal_lahir') ?: null,
            'jenis_kelamin' => (string) $req->input('jenis_kelamin'),
            'agama' => (string) $req->input('agama'),
            'email' => trim((string) $req->input('email')),
            'no_hp' => trim((string) $req->input('no_hp')),
            'nip' => trim((string) $req->input('nip')) ?: null,
            'unit_kerja_id' => (int) $req->input('unit_kerja_id') ?: null,
            'sub_unit_id' => (int) $req->input('sub_unit_id') ?: null,
            'profesi_id' => (int) $req->input('profesi_id') ?: null,
        ];
        $pass = (string) $req->input('password');
        $pass2 = (string) $req->input('password2');

        $galat = [];
        if ($d['nama_lengkap'] === '') {
            $galat[] = 'Nama lengkap wajib diisi.';
        }
        if (! filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
            $galat[] = 'Email tidak valid.';
        }
        if (! in_array($d['jenis_kelamin'], ['Laki-Laki', 'Perempuan'], true)) {
            $galat[] = 'Jenis kelamin wajib dipilih.';
        }
        if (! in_array($d['agama'], ['Katolik', 'Kristen', 'Islam', 'Hindu', 'Budha', 'Lainnya'], true)) {
            $galat[] = 'Agama wajib dipilih.';
        }
        $tl = $d['tanggal_lahir'];
        if ($tl !== null && (
            ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $tl)
            || ! checkdate((int) substr((string) $tl, 5, 2), (int) substr((string) $tl, 8, 2), (int) substr((string) $tl, 0, 4))
        )) {
            $galat[] = 'Format tanggal lahir tidak valid. Gunakan format YYYY-MM-DD.';
        }
        if (strlen($pass) < 6) {
            $galat[] = 'Password minimal 6 karakter.';
        }
        if ($pass !== $pass2) {
            $galat[] = 'Konfirmasi password tidak sama.';
        }

        if (User::where('email', $d['email'])->count() > 0) {
            $galat[] = 'Email sudah terdaftar. Gunakan email lain atau masuk.';
        }

        $unit = $d['unit_kerja_id']
            ? UnitKerja::where('id', $d['unit_kerja_id'])->first()
            : null;
        if (! $unit) {
            $galat[] = 'Tempat kerja wajib dipilih.';
        } elseif ($unit->punya_sub) {
            $sah = $d['sub_unit_id'] && SubUnit::where('id', $d['sub_unit_id'])
                ->where('unit_kerja_id', $d['unit_kerja_id'])
                ->count() > 0;
            if (! $sah) {
                $galat[] = 'Sub unit wajib dipilih untuk '.$unit->nama.'.';
            }
        } else {
            $d['sub_unit_id'] = null;
        }
        if (! $d['profesi_id'] || Profesi::where('id', $d['profesi_id'])->count() === 0) {
            $galat[] = 'Profesi wajib dipilih.';
        }

        // Pendaftaran mandiri selalu menggunakan default Staf/Pelaksana & Staf
        // (seksi pembina belum ditetapkan); penyesuaian struktur dilakukan oleh admin.
        $d['jabatan_kategori'] = 'Staf/Pelaksana';
        $d['jabatan_id'] = null;
        $d['posisi'] = 'Staf';
        $d['seksi_pembina_id'] = null;

        $statusPegawai = User::normalStatusPegawai($req->input('status_pegawai'));
        if ($statusPegawai === 'PNS' && $d['nip'] === null) {
            $galat[] = 'NIP wajib diisi untuk pegawai berstatus PNS.';
        }
        if ($statusPegawai !== 'PNS') {
            $d['nip'] = null;
        }
        $d['status_pegawai'] = $statusPegawai;

        if ($galat) {
            return response()->json([
                'sukses' => false,
                'pesan' => implode(' ', $galat),
            ], 422);
        }

        $user = DB::transaction(function () use ($d, $pass, $atasanServis) {
            $user = User::create($d + [
                'password_hash' => bcrypt($pass),
                'role' => 'pegawai',
                'status' => 'nonaktif',
            ]);

            $atasanAutoId = $user->sub_unit_id
                ? SubUnit::whereKey($user->sub_unit_id)->value('atasan_id')
                : null;
            if (! $atasanAutoId && $user->unit_kerja_id) {
                $atasanAutoId = UnitKerja::whereKey($user->unit_kerja_id)->value('atasan_id');
            }

            $atasanAutoSah = $atasanAutoId && (int) $atasanAutoId !== (int) $user->id
                ? User::whereKey($atasanAutoId)
                    ->where('role', '!=', 'admin')
                    ->where('status', 'aktif')
                    ->value('id')
                : null;

            if ($atasanAutoSah) {
                $atasanServis->sinkron((int) $user->id, [(int) $atasanAutoSah]);
            }

            return $user;
        });

        catat_aktivitas('Pendaftaran', $d['nama_lengkap'].' mendaftarkan akun pegawai baru');

        // Notifikasi ke admin
        $adminIds = User::where('role', 'admin')->pluck('id')->all();
        if ($adminIds) {
            buat_notifikasi_banyak(
                $adminIds,
                "Pendaftaran baru: {$d['nama_lengkap']} ({$d['email']}) butuh verifikasi/aktivasi.",
                'warning',
                route('admin.pegawai'),
                'keamanan'
            );
        }

        return response()->json([
            'sukses' => true,
            'pesan' => 'Pendaftaran berhasil. silahkan konfirmasi email anda ke administrator untuk mengaktifkan akun Anda.',
            'atasan_langsung' => $atasanServis->daftarAtasan($user),
        ], 201);
    }

    public function me(Request $req): JsonResponse
    {
        $user = $req->get('user');
        $user->load(['unitKerja', 'subUnit', 'profesi', 'jabatan']);
        $user->append('shift');

        return response()->json([
            'sukses' => true,
            'user' => $user,
            'password' => $user->statusPassword(),
            'notifikasi_belum_dibaca' => jumlah_notifikasi_belum_dibaca((int) $user->id),
            'lokasi' => [
                'lat' => (float) pengaturan('lokasi_lat', -8.4991120),
                'lng' => (float) pengaturan('lokasi_lng', 140.4049840),
                'radius' => (float) pengaturan('radius_meter', 100),
            ],
            ...$this->hakAksesAtasan($user),
        ]);
    }

    public function logout(Request $req): JsonResponse
    {
        $token = $req->cookie('auth_token');
        if (is_string($token) && $token !== '') {
            ApiToken::hapusDenganToken($token);
        }

        catat_aktivitas('Logout Mobile', $req->get('user')->nama_lengkap.' logout dari aplikasi mobile');

        $secure = $req->isSecure() || app()->isProduction();

        return response()->json([
            'sukses' => true,
            'pesan' => 'Berhasil logout',
        ])->withCookie(
            Cookie::make('auth_token', '', -2628000, '/', null, $secure, true, false, 'Lax')
        );
    }

    public function lupaPassword(Request $req): JsonResponse
    {
        $email = strtolower(trim((string) $req->input('email')));

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json([
                'sukses' => false,
                'pesan' => 'Masukkan alamat email yang valid.',
            ], 422);
        }

        $user = User::where('email', $email)->where('status', 'aktif')->first();

        if (! $user) {
            catat_aktivitas('Lupa Password', 'Percobaan reset untuk email yang tidak terdaftar/aktif: '.$email);

            return response()->json([
                'sukses' => false,
                'pesan' => 'Email tersebut tidak terdaftar pada sistem.',
            ], 404);
        }

        catat_aktivitas('Lupa Password', 'Permintaan reset password untuk '.$email);

        // Email belum diverifikasi: tautan reset password tidak dibuat/dikirim sama sekali.
        if (is_null($user->email_verified_at)) {
            $adaTokenLama = $this->cabutTokenReset($email);

            $this->laporkanResetDitolak($user, $adaTokenLama);

            return response()->json([
                'sukses' => false,
                'pesan' => 'Email ini belum diverifikasi, sehingga tautan reset password tidak dapat dikirim. '
                    .'Keadaan ini telah dilaporkan kepada administrator. '
                    .'Silakan hubungi administrator untuk memverifikasi email Anda terlebih dahulu.',
                'email_terverifikasi' => false,
            ], 403);
        }

        $token = Str::random(64);
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            ['token' => bcrypt($token), 'created_at' => now()]
        );

        $url = route('reset-password', ['token' => $token, 'email' => $email]);
        $nomor = 'ABS/'.now()->format('Ymd').'/'.strtoupper(substr($token, 0, 6));

        try {
            Mail::to($email)->send(new ResetPasswordMail(
                (string) $user->nama_lengkap,
                $url,
                self::RESET_EXP_MENIT,
                $nomor,
            ));
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'sukses' => false,
                'pesan' => 'Terjadi kendala saat mengirim email. Coba lagi nanti.',
            ], 500);
        }

        catat_aktivitas('Lupa Password', 'Tautan reset password dikirim untuk '.$email.' (API)');

        return response()->json([
            'sukses' => true,
            'pesan' => 'Tautan reset password telah dikirim ke email Anda.',
        ]);
    }

    private function sisaPercobaan(string $email, string $ip): int
    {
        return max(0, self::MAX_FAIL - $this->jumlahGagal($email, $ip));
    }
}
