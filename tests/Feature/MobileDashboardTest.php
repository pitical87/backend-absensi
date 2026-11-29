<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MobileDashboardTest extends TestCase
{
    use RefreshDatabase;

    private function buatToken(User $user): string
    {
        $raw = bin2hex(random_bytes(32));
        ApiToken::create([
            'user_id' => $user->id,
            'token' => ApiToken::hashToken($raw),
            'expires_at' => now()->addDays(7),
            'last_aktivitas' => now(),
        ]);

        return $raw;
    }

    public function test_dashboard_menolak_tanpa_token(): void
    {
        $this->getJson('/api/mobile/dashboard')
            ->assertStatus(401)
            ->assertJsonPath('sukses', false);
    }

    public function test_dashboard_mengembalikan_semua_ringkasan_dalam_satu_request(): void
    {
        $user = User::create([
            'nama_lengkap' => 'Pegawai Dashboard',
            'email' => 'pegawai-dash@contoh.test',
            'password_hash' => bcrypt('rahasia123'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'email_verified_at' => now(),
        ]);

        $token = $this->buatToken($user);

        $res = $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $token)
            ->getJson('/api/mobile/dashboard');

        $res->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('status.sukses', true)
            ->assertJsonPath('jadwal.sukses', true)
            ->assertJsonPath('riwayat.sukses', true)
            ->assertJsonPath('izin_today.sukses', true)
            ->assertJsonPath('lupa_absen.sukses', true)
            ->assertJsonPath('statistik.sukses', true)
            ->assertJsonStructure([
                'sukses',
                'status',
                'jadwal',
                'riwayat' => ['sukses', 'riwayat'],
                'izin_today' => ['sukses', 'hasLeave', 'izin'],
                'lupa_absen' => ['sukses', 'ada_jadwal', 'total_alpa', 'tampil_tombol'],
                'statistik' => ['sukses', 'kehadiran', 'jam_kerja', 'ketepatan', 'bintang_bulanan'],
                'approval_totals' => ['izin', 'lembur', 'perubahan_jadwal', 'lupa_absen'],
            ]);
    }
}
