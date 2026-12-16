<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\AtasanLangsung;
use App\Models\JadwalShift;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JadwalSayaPdfTest extends TestCase
{
    use RefreshDatabase;

    private function sebagai(User $user): self
    {
        $token = bin2hex(random_bytes(32));
        ApiToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'expires_at' => now()->addDays(7),
            'last_aktivitas' => now(),
        ]);

        return $this->withUnencryptedCookie('auth_token', $token)->withCredentials();
    }

    public function test_pegawai_dapat_unduh_pdf_jadwal_pribadi(): void
    {
        $shiftPagi = Shift::create([
            'kategori' => 'Pagi',
            'jam_masuk' => '08:00:00',
            'jam_pulang' => '14:00:00',
            'lintas_hari' => false,
            'aktif' => true,
        ]);

        $atasan = User::create([
            'nama_lengkap' => 'Kepala Unit Uji',
            'nip' => '198001012005011001',
            'email' => 'atasan-jadwal@example.com',
            'password_hash' => bcrypt('rahasia'),
            'role' => 'pegawai',
            'status' => 'aktif',
        ]);

        $pegawai = User::create([
            'nama_lengkap' => 'Firmansyah Diana',
            'email' => 'firman-jadwal@example.com',
            'password_hash' => bcrypt('rahasia'),
            'role' => 'pegawai',
            'status' => 'aktif',
        ]);

        AtasanLangsung::create([
            'user_id' => $pegawai->id,
            'atasan_id' => $atasan->id,
        ]);

        JadwalShift::create([
            'user_id' => $pegawai->id,
            'shift_id' => $shiftPagi->id,
            'tanggal_berlaku' => '2026-12-17',
        ]);

        $res = $this->sebagai($pegawai)
            ->get('/api/mobile/jadwal/pdf?bulan=12&tahun=2026')
            ->assertOk();

        $this->assertStringContainsString('application/pdf', (string) $res->headers->get('Content-Type'));
        $pdf = $res->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $jumlahHalaman = preg_match_all('/\/Type\s*\/Page\b/', $pdf);
        $this->assertSame(1, $jumlahHalaman, 'Jadwal pribadi 1 bulan harus muat dalam 1 halaman A4.');
    }

    public function test_menolak_bulan_tidak_valid_pada_jadwal_pdf(): void
    {
        $pegawai = User::create([
            'nama_lengkap' => 'Pegawai Uji',
            'email' => 'uji-jadwal@example.com',
            'password_hash' => bcrypt('rahasia'),
            'role' => 'pegawai',
            'status' => 'aktif',
        ]);

        $this->sebagai($pegawai)
            ->getJson('/api/mobile/jadwal/pdf?bulan=15&tahun=2026')
            ->assertStatus(422)
            ->assertJsonPath('sukses', false);
    }
}
