<?php

namespace Tests\Feature;

use App\Models\Absensi;
use App\Models\ApiToken;
use App\Models\JadwalShift;
use App\Models\Keterlambatan;
use App\Models\Logbook;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PegawaiTeladanTest extends TestCase
{
    use RefreshDatabase;

    private function buatPegawai(string $nama, string $email, int $unitId): User
    {
        return User::create([
            'nama_lengkap' => $nama,
            'email' => $email,
            'password_hash' => bcrypt('rahasia123'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'unit_kerja_id' => $unitId,
        ]);
    }

    private function catatHari(
        User $user,
        string $tanggal,
        float $totalBintang,
        int $menitKerja,
        int $menitTelat = 0,
        bool $denganLogbook = true
    ): void {
        $absen = Absensi::create([
            'user_id' => $user->id,
            'tanggal' => $tanggal,
            'waktu_masuk' => $tanggal.' 07:30:00',
            'waktu_pulang' => $tanggal.' 15:30:00',
            'status_masuk' => $menitTelat > 0 ? 'terlambat' : 'tepat_waktu',
            'menit_terlambat' => $menitTelat,
            'total_menit_kerja' => $menitKerja,
        ]);

        Keterlambatan::create([
            'absensi_id' => $absen->id,
            'menit_telat' => $menitTelat,
            'bintang_masuk' => (int) round($totalBintang),
            'menit_awal_pulang' => 0,
            'bintang_pulang' => (int) round($totalBintang),
            'total_bintang' => $totalBintang,
        ]);

        if ($denganLogbook) {
            Logbook::create([
                'user_id' => $user->id,
                'tanggal' => $tanggal,
                'jam' => '10:00:00',
                'isi' => 'Kegiatan harian',
            ]);
        }
    }

    private function buatToken(User $user): string
    {
        $rawToken = bin2hex(random_bytes(32));
        ApiToken::create([
            'user_id' => $user->id,
            'token' => ApiToken::hashToken($rawToken),
            'expires_at' => now()->addDays(7),
            'last_aktivitas' => now(),
        ]);

        return $rawToken;
    }

    public function test_rumus_2_pilar_ketepatan_dan_kinerja_serta_tie_breaker_jam_berlogbook(): void
    {
        Cache::flush();

        $unitId = DB::table('unit_kerja')->insertGetId(['nama' => 'Gizi', 'punya_sub' => 0]);
        $admin = User::create([
            'nama_lengkap' => 'Admin Teladan',
            'email' => 'admin.teladan@example.com',
            'password_hash' => bcrypt('abc123'),
            'role' => 'admin',
            'status' => 'aktif',
        ]);

        // Tanpa jadwal di DB -> D = H, M_target = H * 480 mnt
        // Pegawai A: 3 hr hadir, ★5, logbook 3/3, jam efektif 1620 mnt (27j >= 24j target) => Skor 100.00
        $pegA = $this->buatPegawai('Pegawai A (Skor 100, 27j)', 'a@example.com', $unitId);
        $this->catatHari($pegA, '2026-11-01', 5.0, 540);
        $this->catatHari($pegA, '2026-11-02', 5.0, 540);
        $this->catatHari($pegA, '2026-11-03', 5.0, 540);

        // Pegawai B: 3 hr hadir, ★5, logbook 3/3, jam efektif 1440 mnt (24j == 24j target) => Skor 100.00 (kalah tie-breaker jam dari A)
        $pegB = $this->buatPegawai('Pegawai B (Skor 100, 24j)', 'b@example.com', $unitId);
        $this->catatHari($pegB, '2026-11-01', 5.0, 480);
        $this->catatHari($pegB, '2026-11-02', 5.0, 480);
        $this->catatHari($pegB, '2026-11-03', 5.0, 480);

        // Pegawai C: 3 hr hadir, ★5, jam total 1800 mnt (30j), TAPI logbook cuma 1/3 hr (M_efektif = 600 mnt dari 1440 mnt)
        // Ketepatan = 50.00, Kinerja = (1/3 * 25) + (600/1440 * 25) = 8.33 + 10.42 = 18.75 => Total 68.75
        $pegC = $this->buatPegawai('Pegawai C (Logbook 1/3)', 'c@example.com', $unitId);
        $this->catatHari($pegC, '2026-11-01', 5.0, 600, 0, true);
        $this->catatHari($pegC, '2026-11-02', 5.0, 600, 0, false);
        $this->catatHari($pegC, '2026-11-03', 5.0, 600, 0, false);

        // Pegawai D: tanpa logbook sama sekali -> otomatis gugur
        $pegD = $this->buatPegawai('Pegawai D (0 Logbook)', 'd@example.com', $unitId);
        $this->catatHari($pegD, '2026-11-01', 5.0, 600, 0, false);
        $this->catatHari($pegD, '2026-11-02', 5.0, 600, 0, false);

        $rawToken = $this->buatToken($pegA);

        $res = $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $rawToken)
            ->getJson('/api/mobile/pegawai-teladan?bulan=11&tahun=2026');

        $res->assertOk()->assertJsonPath('sukses', true);
        $daftar = $res->json('daftar');

        $this->assertCount(3, $daftar);
        $this->assertNotContains($pegD->id, array_column($daftar, 'pegawai_id'));

        // #1 Pegawai A (100.00, 27j)
        $this->assertSame($pegA->id, $daftar[0]['pegawai_id']);
        $this->assertEquals(100.0, $daftar[0]['skor_total']);
        $this->assertEquals(50.0, $daftar[0]['skor_ketepatan']);
        $this->assertEquals(50.0, $daftar[0]['skor_kinerja']);
        $this->assertSame(1620, $daftar[0]['menit_kerja_efektif']);

        // #2 Pegawai B (100.00, 24j)
        $this->assertSame($pegB->id, $daftar[1]['pegawai_id']);
        $this->assertEquals(100.0, $daftar[1]['skor_total']);
        $this->assertSame(1440, $daftar[1]['menit_kerja_efektif']);

        // #3 Pegawai C (68.75)
        $this->assertSame($pegC->id, $daftar[2]['pegawai_id']);
        $this->assertEquals(50.0, $daftar[2]['skor_ketepatan']);
        $this->assertEquals(18.75, $daftar[2]['skor_kinerja']);
        $this->assertEquals(68.75, $daftar[2]['skor_total']);

        // Cek halaman admin menampilkan panel rumus & urutan yang benar
        $adminRes = $this->withSession([
            'uid' => (int) $admin->id,
            'role' => 'admin',
            'nama' => $admin->nama_lengkap,
        ])->get('/admin/pegawai_teladan?bulan=11&tahun=2026');

        $adminRes->assertOk()
            ->assertSee('Rumus &amp; Cara Perhitungan Pegawai Teladan', false)
            ->assertSee('Pilar Ketepatan')
            ->assertSee('Pilar Kinerja')
            ->assertSeeInOrder([
                $pegA->nama_lengkap,
                $pegB->nama_lengkap,
                $pegC->nama_lengkap,
            ])
            ->assertDontSee($pegD->nama_lengkap);
    }

    public function test_hari_alpa_sesuai_jadwal_otomatis_mengurangi_ketepatan_dan_kinerja_tanpa_double_counting(): void
    {
        Cache::flush();

        $unitId = DB::table('unit_kerja')->insertGetId(['nama' => 'IGD', 'punya_sub' => 0]);
        $shift = Shift::create([
            'kategori' => 'Pagi',
            'jam_masuk' => '07:30:00',
            'jam_pulang' => '15:30:00',
            'lintas_hari' => false,
        ]);

        // Kedua pegawai dijadwalkan 4 hari di November 2026 (target 4 * 480 = 1920 mnt)
        $pegPenuh = $this->buatPegawai('Pegawai Penuh 4/4', 'penuh@example.com', $unitId);
        $pegAlpa = $this->buatPegawai('Pegawai Alpa 2/4', 'alpa@example.com', $unitId);

        foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05'] as $tgl) {
            JadwalShift::create(['user_id' => $pegPenuh->id, 'shift_id' => $shift->id, 'tanggal_berlaku' => $tgl]);
            JadwalShift::create(['user_id' => $pegAlpa->id, 'shift_id' => $shift->id, 'tanggal_berlaku' => $tgl]);
        }

        // Pegawai Penuh: hadir semua 4 hari, ★4 (rata 4.00 => Ketepatan 40.00), logbook 4/4 (25) + jam 1920/1920 (25) = Kinerja 50.00 => Total 90.00
        foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05'] as $tgl) {
            $this->catatHari($pegPenuh, $tgl, 4.0, 480);
        }

        // Pegawai Alpa: hadir hanya 2 dari 4 hari (2 hari alpa!), ★5 saat hadir =>
        // B_jadwal = 10 / 4 = 2.50 => Ketepatan = 25.00
        // Kinerja = (2/4 * 25) + (960/1920 * 25) = 12.50 + 12.50 = 25.00 => Total 50.00
        foreach (['2026-11-02', '2026-11-03'] as $tgl) {
            $this->catatHari($pegAlpa, $tgl, 5.0, 480);
        }

        $rawToken = $this->buatToken($pegPenuh);
        $res = $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $rawToken)
            ->getJson('/api/mobile/pegawai-teladan?bulan=11&tahun=2026');

        $res->assertOk();
        $daftar = $res->json('daftar');

        $this->assertCount(2, $daftar);

        $this->assertSame($pegPenuh->id, $daftar[0]['pegawai_id']);
        $this->assertSame(4, $daftar[0]['hari_pembagi']);
        $this->assertEquals(4.0, $daftar[0]['rata_bintang']);
        $this->assertEquals(40.0, $daftar[0]['skor_ketepatan']);
        $this->assertEquals(50.0, $daftar[0]['skor_kinerja']);
        $this->assertEquals(90.0, $daftar[0]['skor_total']);

        $this->assertSame($pegAlpa->id, $daftar[1]['pegawai_id']);
        $this->assertSame(4, $daftar[1]['hari_pembagi']);
        $this->assertEquals(2.5, $daftar[1]['rata_bintang']);
        $this->assertEquals(25.0, $daftar[1]['skor_ketepatan']);
        $this->assertEquals(25.0, $daftar[1]['skor_kinerja']);
        $this->assertEquals(50.0, $daftar[1]['skor_total']);
    }

    public function test_maksimal_5_bintang_dan_spam_logbook_1_hari_tidak_menggandakan_hari_logbook(): void
    {
        Cache::flush();

        $unitId = DB::table('unit_kerja')->insertGetId(['nama' => 'Lab', 'punya_sub' => 0]);
        $peg = $this->buatPegawai('Pegawai Spam Logbook', 'spam@example.com', $unitId);

        $this->catatHari($peg, '2026-11-02', 6.0, 480, 0, false);
        $this->catatHari($peg, '2026-11-03', 5.0, 480, 0, false);

        // Spam 4 logbook hanya pada tgl 02, tgl 03 kosong => L tetap 1/2
        for ($i = 0; $i < 4; $i++) {
            Logbook::create([
                'user_id' => $peg->id,
                'tanggal' => '2026-11-02',
                'jam' => '09:0'.$i.':00',
                'isi' => 'Spam logbook',
            ]);
        }

        $rawToken = $this->buatToken($peg);
        $res = $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $rawToken)
            ->getJson('/api/mobile/pegawai-teladan?bulan=11&tahun=2026');

        $res->assertOk();
        $item = $res->json('daftar.0');

        // B_jadwal dibatasi maks 5.00 => Ketepatan = 50.00
        $this->assertEquals(5.0, $item['rata_bintang']);
        $this->assertEquals(50.0, $item['skor_ketepatan']);
        // Logbook hanya 1/2 hr (12.50) + Jam efektif 480/960 (12.50) => Kinerja = 25.00
        $this->assertSame(1, $item['hari_logbook']);
        $this->assertFalse($item['logbook_lengkap']);
        $this->assertEquals(25.0, $item['skor_kinerja']);
        $this->assertEquals(75.0, $item['skor_total']);
    }
}
