<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Pengaturan;
use App\Models\Profesi;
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

    public function test_dokter_spesialis_bisa_absen_berulang_tanpa_jadwal_shift(): void
    {
        Pengaturan::simpan('wajib_selfie', '0');
        Pengaturan::simpan('lokasi_lat', '-8.4991120');
        Pengaturan::simpan('lokasi_lng', '140.4049840');
        Pengaturan::simpan('radius_meter', '200');

        $profesi = Profesi::create(['nama' => 'Dokter Spesialis']);
        $dokter = User::create([
            'nama_lengkap' => 'dr. Spesialis Uji, Sp.PD',
            'email' => 'dr-spesialis@contoh.test',
            'password_hash' => bcrypt('rahasia123'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'profesi_id' => $profesi->id,
            'email_verified_at' => now(),
        ]);

        $token = $this->buatToken($dokter);

        // Dashboard mengenali Dokter Spesialis sebagai dokter (status = null)
        $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $token)
            ->getJson('/api/mobile/dashboard')
            ->assertOk()
            ->assertJsonPath('status', null);

        // Sesi 1: Masuk tanpa jadwal shift
        $this->withCredentials()
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withUnencryptedCookie('auth_token', $token)
            ->postJson('/api/mobile/absen', [
                'tipe' => 'datang',
                'lat' => -8.4991120,
                'lng' => 140.4049840,
            ])
            ->assertOk()
            ->assertJsonPath('sukses', true);

        // Sesi 1: Pulang
        $this->withCredentials()
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withUnencryptedCookie('auth_token', $token)
            ->postJson('/api/mobile/absen', [
                'tipe' => 'pulang',
                'lat' => -8.4991120,
                'lng' => 140.4049840,
            ])
            ->assertOk()
            ->assertJsonPath('sukses', true);

        // Sesi 2: Masuk lagi di hari yang sama (multi-sesi)
        $this->withCredentials()
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withUnencryptedCookie('auth_token', $token)
            ->postJson('/api/mobile/absen', [
                'tipe' => 'datang',
                'lat' => -8.4991120,
                'lng' => 140.4049840,
            ])
            ->assertOk()
            ->assertJsonPath('sukses', true);

        $this->assertDatabaseCount('absensi', 2);
    }
}
