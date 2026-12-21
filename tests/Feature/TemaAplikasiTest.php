<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Pengaturan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TemaAplikasiTest extends TestCase
{
    use RefreshDatabase;

    private function loginAdmin(): User
    {
        $admin = User::create([
            'nama_lengkap' => 'Admin Tema',
            'email' => 'admin.tema@example.com',
            'password_hash' => bcrypt('abc123'),
            'role' => 'admin',
            'status' => 'aktif',
        ]);

        $this->withSession([
            'uid' => (int) $admin->id,
            'role' => 'admin',
            'nama' => $admin->nama_lengkap,
        ]);

        return $admin;
    }

    private function buatPegawaiDenganToken(): array
    {
        $unitId = DB::table('unit_kerja')->insertGetId(['nama' => 'IGD', 'punya_sub' => 0]);
        $profId = DB::table('profesi')->insertGetId(['nama' => 'Perawat']);

        $user = User::create([
            'nama_lengkap' => 'Pegawai Tema',
            'email' => 'pegawai.tema@example.com',
            'password_hash' => bcrypt('secret123'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'unit_kerja_id' => $unitId,
            'profesi_id' => $profId,
        ]);

        $rawToken = bin2hex(random_bytes(32));
        ApiToken::create([
            'user_id' => $user->id,
            'token' => ApiToken::hashToken($rawToken),
            'expires_at' => now()->addDays(7),
            'perangkat' => 'Test',
            'ip' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'last_aktivitas' => now(),
        ]);

        return [$user, $rawToken];
    }

    public function test_tema_default_adalah_default(): void
    {
        $this->assertSame('default', Pengaturan::temaAplikasiAktif());
        $daftar = Pengaturan::daftarTemaAplikasi();
        $this->assertArrayHasKey('default', $daftar);
        $this->assertArrayHasKey('natal', $daftar);
        $this->assertArrayHasKey('idulfitri', $daftar);
        $this->assertArrayHasKey('konghucu', $daftar);
        $this->assertArrayHasKey('kemerdekaan', $daftar);
    }

    public function test_admin_dapat_memilih_dan_menyimpan_tema_aplikasi(): void
    {
        $this->loginAdmin();

        $this->get('admin/pengaturan')
            ->assertOk()
            ->assertSee('name="tema_aplikasi"', false)
            ->assertSee('Hari Raya Natal')
            ->assertSee('Hari Raya Idul Fitri')
            ->assertSee('Tahun Baru Imlek / Konghucu')
            ->assertSee('Kemerdekaan Indonesia');

        $this->post('admin/pengaturan', [
            'nama_instansi' => 'RSUD Merauke',
            'password_default_pegawai' => 'pegawai123',
            'lokasi_lat' => '-8.4991120',
            'lokasi_lng' => '140.4049840',
            'radius_meter' => 100,
            'toleransi_menit' => 5,
            'batas_awal_absen_menit' => 60,
            'batas_ubah_jadwal_jam' => 1,
            'batas_pengajuan_lembur_jam' => 2,
            'maks_lembur_per_hari_jam' => 4,
            'toleransi_lembur_menit' => 5,
            'tema_aplikasi' => 'idulfitri',
        ])->assertRedirect('admin/pengaturan');

        $this->assertSame('idulfitri', Pengaturan::temaAplikasiAktif());
    }

    public function test_tema_tidak_valid_ditolak_oleh_pengaturan_admin(): void
    {
        $this->loginAdmin();
        simpan_pengaturan('tema_aplikasi', 'natal');

        $this->post('admin/pengaturan', [
            'nama_instansi' => 'RSUD Merauke',
            'password_default_pegawai' => 'pegawai123',
            'lokasi_lat' => '-8.4991120',
            'lokasi_lng' => '140.4049840',
            'radius_meter' => 100,
            'toleransi_menit' => 5,
            'batas_awal_absen_menit' => 60,
            'batas_ubah_jadwal_jam' => 1,
            'batas_pengajuan_lembur_jam' => 2,
            'maks_lembur_per_hari_jam' => 4,
            'toleransi_lembur_menit' => 5,
            'tema_aplikasi' => 'tema_ngawur',
        ])->assertRedirect('admin/pengaturan')
            ->assertSessionHas('error');

        $this->assertSame('natal', Pengaturan::temaAplikasiAktif());
    }

    public function test_api_mobile_mengembalikan_tema_aktif(): void
    {
        [$user, $rawToken] = $this->buatPegawaiDenganToken();
        simpan_pengaturan('tema_aplikasi', 'kemerdekaan');

        $this->postJson('/api/mobile/login', [
            'email' => $user->email,
            'password' => 'secret123',
        ])->assertOk()
            ->assertJsonPath('tema_aplikasi', 'kemerdekaan');

        $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $rawToken)
            ->getJson('/api/mobile/me')
            ->assertOk()
            ->assertJsonPath('tema_aplikasi', 'kemerdekaan');

        $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $rawToken)
            ->getJson('/api/mobile/dashboard')
            ->assertOk()
            ->assertJsonPath('tema_aplikasi', 'kemerdekaan');
    }
}
