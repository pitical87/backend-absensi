<?php

namespace Tests\Feature;

use App\Models\Absensi;
use App\Models\ApiToken;
use App\Models\Keterlambatan;
use App\Models\Logbook;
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

    public function test_peringkat_dihitung_dari_rata_rata_bintang_lalu_jam_terlama_di_kantor(): void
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

        // Pegawai A: [5, 5, 3] => rata 4.33, total jam = 24 jam (1440 mnt)
        $pegA = $this->buatPegawai('Pegawai A (Rata 4.33, 24j)', 'a@example.com', $unitId);
        $this->catatHari($pegA, '2026-12-01', 5.0, 480);
        $this->catatHari($pegA, '2026-12-02', 5.0, 480);
        $this->catatHari($pegA, '2026-12-03', 3.0, 480, 10);

        // Pegawai B: [2, 3, 5] => rata 3.33, total jam = 30 jam (1800 mnt)
        $pegB = $this->buatPegawai('Pegawai B (Rata 3.33, 30j)', 'b@example.com', $unitId);
        $this->catatHari($pegB, '2026-12-01', 2.0, 600, 30);
        $this->catatHari($pegB, '2026-12-02', 3.0, 600, 15);
        $this->catatHari($pegB, '2026-12-03', 5.0, 600);

        // Pegawai C: [5, 5, 3] => rata 4.33 SAMA dengan A, tapi jam lebih lama: 27 jam (1620 mnt)
        $pegC = $this->buatPegawai('Pegawai C (Rata 4.33, 27j)', 'c@example.com', $unitId);
        $this->catatHari($pegC, '2026-12-01', 5.0, 540);
        $this->catatHari($pegC, '2026-12-02', 5.0, 540);
        $this->catatHari($pegC, '2026-12-03', 3.0, 540, 10);

        // Pegawai D: hadir lebih banyak hari (4 hari) [4, 4, 4, 4] => total bintang 16 lebih besar dari A/C (13),
        // tetapi rata-rata hanya 4.00 => HARUS kalah dari C & A!
        $pegD = $this->buatPegawai('Pegawai D (Rata 4.00, Total 16)', 'd@example.com', $unitId);
        $this->catatHari($pegD, '2026-12-01', 4.0, 500);
        $this->catatHari($pegD, '2026-12-02', 4.0, 500);
        $this->catatHari($pegD, '2026-12-03', 4.0, 500);
        $this->catatHari($pegD, '2026-12-04', 4.0, 500);

        // 1. Cek API mobile /api/mobile/pegawai-teladan
        $rawToken = bin2hex(random_bytes(32));
        ApiToken::create([
            'user_id' => $pegA->id,
            'token' => ApiToken::hashToken($rawToken),
            'expires_at' => now()->addDays(7),
            'last_aktivitas' => now(),
        ]);

        $res = $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $rawToken)
            ->getJson('/api/mobile/pegawai-teladan?bulan=12&tahun=2026');

        $res->assertOk()->assertJsonPath('sukses', true);
        $daftar = $res->json('daftar');

        $this->assertCount(4, $daftar);
        // Urutan wajib: C (4.33, 27j) -> A (4.33, 24j) -> D (4.00, 33.3j) -> B (3.33, 30j)
        $this->assertSame($pegC->id, $daftar[0]['pegawai_id']);
        $this->assertSame(4.33, $daftar[0]['rata_bintang']);
        $this->assertSame(1620, $daftar[0]['total_menit_kerja']);
        $this->assertSame(27, $daftar[0]['total_jam_kerja']);

        $this->assertSame($pegA->id, $daftar[1]['pegawai_id']);
        $this->assertSame(4.33, $daftar[1]['rata_bintang']);
        $this->assertSame(1440, $daftar[1]['total_menit_kerja']);

        $this->assertSame($pegD->id, $daftar[2]['pegawai_id']);
        $this->assertSame(4, $daftar[2]['rata_bintang']);

        $this->assertSame($pegB->id, $daftar[3]['pegawai_id']);
        $this->assertSame(3.33, $daftar[3]['rata_bintang']);

        // 2. Cek halaman admin /admin/pegawai_teladan
        $adminRes = $this->withSession([
            'uid' => (int) $admin->id,
            'role' => 'admin',
            'nama' => $admin->nama_lengkap,
        ])->get('/admin/pegawai_teladan?bulan=12&tahun=2026');

        $adminRes->assertOk()
            ->assertSeeInOrder([
                $pegC->nama_lengkap,
                $pegA->nama_lengkap,
                $pegD->nama_lengkap,
            ])
            ->assertSee('27 jam')
            ->assertSee('4.33');
    }

    public function test_bintang_sama_4_5_diurutkan_jam_kerja_terbanyak_dan_maksimal_5_bintang(): void
    {
        Cache::flush();

        $unitId = DB::table('unit_kerja')->insertGetId(['nama' => 'IGD', 'punya_sub' => 0]);

        // Pegawai dengan nilai raw > 5 tetap dibatasi maksimal 5 bintang
        $pegMax = $this->buatPegawai('Pegawai Max 5', 'max5@example.com', $unitId);
        $this->catatHari($pegMax, '2026-12-01', 6.0, 480);
        $this->catatHari($pegMax, '2026-12-02', 5.0, 480);

        // Dua pegawai dengan rata-rata bintang sama persis 4.5, beda jumlah jam kerja
        $peg45LebihSedikit = $this->buatPegawai('Pegawai 4.5 (16j)', 'p45a@example.com', $unitId);
        $this->catatHari($peg45LebihSedikit, '2026-12-01', 5.0, 480);
        $this->catatHari($peg45LebihSedikit, '2026-12-02', 4.0, 480);

        $peg45LebihBanyak = $this->buatPegawai('Pegawai 4.5 (32j)', 'p45b@example.com', $unitId);
        $this->catatHari($peg45LebihBanyak, '2026-12-01', 5.0, 480);
        $this->catatHari($peg45LebihBanyak, '2026-12-02', 4.0, 480);
        $this->catatHari($peg45LebihBanyak, '2026-12-03', 5.0, 480);
        $this->catatHari($peg45LebihBanyak, '2026-12-04', 4.0, 480);

        $rawToken = bin2hex(random_bytes(32));
        ApiToken::create([
            'user_id' => $pegMax->id,
            'token' => ApiToken::hashToken($rawToken),
            'expires_at' => now()->addDays(7),
            'last_aktivitas' => now(),
        ]);

        $res = $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $rawToken)
            ->getJson('/api/mobile/pegawai-teladan?bulan=12&tahun=2026');

        $res->assertOk();
        $daftar = $res->json('daftar');

        $this->assertCount(3, $daftar);
        // #1: Pegawai Max 5 => rata_bintang dibatasi maksimal 5
        $this->assertSame($pegMax->id, $daftar[0]['pegawai_id']);
        $this->assertEquals(5.0, $daftar[0]['rata_bintang']);

        // #2 vs #3: sama-sama 4.5 => yang jam kerja terbanyak (32j) di atas yang 16j
        $this->assertSame($peg45LebihBanyak->id, $daftar[1]['pegawai_id']);
        $this->assertEquals(4.5, $daftar[1]['rata_bintang']);
        $this->assertEquals(32.0, $daftar[1]['total_jam_kerja']);

        $this->assertSame($peg45LebihSedikit->id, $daftar[2]['pegawai_id']);
        $this->assertEquals(4.5, $daftar[2]['rata_bintang']);
        $this->assertEquals(16.0, $daftar[2]['total_jam_kerja']);
    }

    public function test_urutan_rata_bintang_lalu_tepat_waktu_masuk_lalu_jam_kerja(): void
    {
        Cache::flush();

        $unitId = DB::table('unit_kerja')->insertGetId(['nama' => 'Farmasi', 'punya_sub' => 0]);

        // Semua 3 pegawai punya rata-rata bintang SAMA PERSIS = 4.50
        // Pegawai X: tepat masuk 2x, jam kerja 30 jam (paling lama, tapi tepat masuk paling sedikit)
        $pegX = $this->buatPegawai('Pegawai X (4.5, 2x tepat, 30j)', 'x@example.com', $unitId);
        $this->catatHari($pegX, '2026-12-01', 5.0, 600, 0);
        $this->catatHari($pegX, '2026-12-02', 5.0, 600, 0);
        $this->catatHari($pegX, '2026-12-03', 3.5, 600, 12);

        // Pegawai Y: tepat masuk 3x, jam kerja 20 jam (kalah jam dari Z)
        $pegY = $this->buatPegawai('Pegawai Y (4.5, 3x tepat, 20j)', 'y@example.com', $unitId);
        $this->catatHari($pegY, '2026-12-01', 5.0, 400, 0);
        $this->catatHari($pegY, '2026-12-02', 4.5, 400, 0);
        $this->catatHari($pegY, '2026-12-03', 4.0, 400, 0);

        // Pegawai Z: tepat masuk 3x (sama dengan Y), jam kerja 24 jam (lebih lama dari Y)
        $pegZ = $this->buatPegawai('Pegawai Z (4.5, 3x tepat, 24j)', 'z@example.com', $unitId);
        $this->catatHari($pegZ, '2026-12-01', 5.0, 480, 0);
        $this->catatHari($pegZ, '2026-12-02', 4.5, 480, 0);
        $this->catatHari($pegZ, '2026-12-03', 4.0, 480, 0);

        $rawToken = bin2hex(random_bytes(32));
        ApiToken::create([
            'user_id' => $pegX->id,
            'token' => ApiToken::hashToken($rawToken),
            'expires_at' => now()->addDays(7),
            'last_aktivitas' => now(),
        ]);

        $res = $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $rawToken)
            ->getJson('/api/mobile/pegawai-teladan?bulan=12&tahun=2026');

        $res->assertOk();
        $daftar = $res->json('daftar');

        $this->assertCount(3, $daftar);
        // Urutan wajib: Z (4.5, 3x tepat, 24j) -> Y (4.5, 3x tepat, 20j) -> X (4.5, 2x tepat, 30j)
        $this->assertSame($pegZ->id, $daftar[0]['pegawai_id']);
        $this->assertSame(3, $daftar[0]['tepat_waktu_masuk']);
        $this->assertEquals(24.0, $daftar[0]['total_jam_kerja']);

        $this->assertSame($pegY->id, $daftar[1]['pegawai_id']);
        $this->assertSame(3, $daftar[1]['tepat_waktu_masuk']);
        $this->assertEquals(20.0, $daftar[1]['total_jam_kerja']);

        $this->assertSame($pegX->id, $daftar[2]['pegawai_id']);
        $this->assertSame(2, $daftar[2]['tepat_waktu_masuk']);
        $this->assertEquals(30.0, $daftar[2]['total_jam_kerja']);
    }

    public function test_urutan_keempat_dihitung_dari_kelengkapan_logbook_harian(): void
    {
        Cache::flush();

        $unitId = DB::table('unit_kerja')->insertGetId(['nama' => 'Laboratorium', 'punya_sub' => 0]);

        // Semua 3 pegawai sama persis pada aturan 1-3:
        // rata_bintang = 5.00, tepat_waktu_masuk = 3x, total_menit_kerja = 1440 (24 jam)
        $pegLengkap = $this->buatPegawai('Pegawai Logbook Lengkap', 'lb1@example.com', $unitId);
        $pegSebagian = $this->buatPegawai('Pegawai Logbook Sebagian', 'lb2@example.com', $unitId);
        $pegKosong = $this->buatPegawai('Pegawai Tanpa Logbook', 'lb3@example.com', $unitId);

        foreach ([$pegLengkap, $pegSebagian, $pegKosong] as $peg) {
            $this->catatHari($peg, '2026-12-01', 5.0, 480, 0, false);
            $this->catatHari($peg, '2026-12-02', 5.0, 480, 0, false);
            $this->catatHari($peg, '2026-12-03', 5.0, 480, 0, false);
        }

        // Pegawai Lengkap: minimal 1 logbook di SEMUA 3 hari (3/3)
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $tgl) {
            Logbook::create([
                'user_id' => $pegLengkap->id,
                'tanggal' => $tgl,
                'jam' => '10:00:00',
                'isi' => 'Kegiatan harian',
            ]);
        }

        // Pegawai Sebagian: spam 4 logbook di tgl 01, 1 di tgl 02, 0 di tgl 03 => tetap dihitung 2/3 hari!
        for ($i = 0; $i < 4; $i++) {
            Logbook::create([
                'user_id' => $pegSebagian->id,
                'tanggal' => '2026-12-01',
                'jam' => '09:0'.$i.':00',
                'isi' => 'Kegiatan banyak hari 1',
            ]);
        }
        Logbook::create([
            'user_id' => $pegSebagian->id,
            'tanggal' => '2026-12-02',
            'jam' => '10:00:00',
            'isi' => 'Kegiatan hari 2',
        ]);

        $rawToken = bin2hex(random_bytes(32));
        ApiToken::create([
            'user_id' => $pegLengkap->id,
            'token' => ApiToken::hashToken($rawToken),
            'expires_at' => now()->addDays(7),
            'last_aktivitas' => now(),
        ]);

        $res = $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $rawToken)
            ->getJson('/api/mobile/pegawai-teladan?bulan=12&tahun=2026');

        $res->assertOk();
        $daftar = $res->json('daftar');

        $this->assertCount(2, $daftar);
        // Pegawai tanpa logbook (0/3) otomatis tersingkir.
        // Urutan wajib yang lolos: Lengkap (3/3) -> Sebagian (2/3)
        $this->assertSame($pegLengkap->id, $daftar[0]['pegawai_id']);
        $this->assertSame(3, $daftar[0]['hari_logbook']);
        $this->assertTrue($daftar[0]['logbook_lengkap']);

        $this->assertSame($pegSebagian->id, $daftar[1]['pegawai_id']);
        $this->assertSame(2, $daftar[1]['hari_logbook']);
        $this->assertFalse($daftar[1]['logbook_lengkap']);

        $ids = array_column($daftar, 'pegawai_id');
        $this->assertNotContains($pegKosong->id, $ids);
    }
}
