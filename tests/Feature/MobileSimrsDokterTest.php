<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\MappingSIMRSAccount;
use App\Models\Profesi;
use App\Models\User;
use App\Services\SimrsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class MobileSimrsDokterTest extends TestCase
{
    use RefreshDatabase;

    private function buatUser(string $namaProfesi, array $atribut = []): User
    {
        $profesi = Profesi::firstOrCreate(['nama' => $namaProfesi]);

        return User::create(array_merge([
            'nama_lengkap' => 'Pegawai Uji',
            'email' => uniqid('dokter_', true).'@contoh.test',
            'password_hash' => bcrypt('rahasia-kuat'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'profesi_id' => $profesi->id,
            'email_verified_at' => now(),
        ], $atribut));
    }

    private function sebagai(User $user): self
    {
        $token = bin2hex(random_bytes(32));
        ApiToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'expires_at' => now()->addDays(7),
            'last_aktivitas' => now(),
        ]);

        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withUnencryptedCookie('auth_token', $token)
            ->withCredentials();
    }

    public function test_non_dokter_ditolak_mengakses_data_simrs(): void
    {
        $perawat = $this->buatUser('Perawat', ['nama_lengkap' => 'Ns. Budi']);

        $this->sebagai($perawat)->getJson('/api/mobile/simrs/ringkasan')->assertStatus(403);
        $this->sebagai($perawat)->getJson('/api/mobile/simrs/poli-hari-ini')->assertStatus(403);
        $this->sebagai($perawat)->getJson('/api/mobile/simrs/pasien-ranap')->assertStatus(403);
        $this->sebagai($perawat)->getJson('/api/mobile/simrs/konsultasi-medik')->assertStatus(403);
        $this->sebagai($perawat)->postJson('/api/mobile/simrs/konsultasi-medik/jawab', [
            'no_permintaan' => 'KM202606190001',
            'diagnosa_kerja' => 'Demam',
            'uraian_jawaban' => 'Lanjutkan terapi',
        ])->assertStatus(403);
    }

    public function test_dokter_belum_mapping_simrs_mendapat_peringatan(): void
    {
        $dokter = $this->buatUser('Dokter Spesialis', ['nama_lengkap' => 'dr. Ani, Sp.PD']);

        $this->sebagai($dokter)
            ->getJson('/api/mobile/simrs/ringkasan')
            ->assertOk()
            ->assertJson([
                'sukses' => false,
                'belum_mapping' => true,
            ]);

        $this->sebagai($dokter)
            ->getJson('/api/mobile/simrs/poli-hari-ini')
            ->assertOk()
            ->assertJson([
                'sukses' => false,
                'belum_mapping' => true,
            ]);

        $this->sebagai($dokter)
            ->getJson('/api/mobile/simrs/pasien-ranap')
            ->assertOk()
            ->assertJson([
                'sukses' => false,
                'belum_mapping' => true,
            ]);

        $this->sebagai($dokter)
            ->getJson('/api/mobile/simrs/konsultasi-medik')
            ->assertOk()
            ->assertJson([
                'sukses' => false,
                'belum_mapping' => true,
            ]);
    }

    public function test_dokter_termapping_dapat_mengambil_poli_ranap_konsultasi_dan_menjawab(): void
    {
        $dokter = $this->buatUser('Dokter', ['nama_lengkap' => 'dr. Rina']);
        MappingSIMRSAccount::create([
            'user_id' => $dokter->id,
            'simrs_user_id' => 'D079',
        ]);

        $mockSimrs = Mockery::mock(SimrsService::class);
        $mockSimrs->shouldReceive('ringkasanDokter')
            ->once()
            ->with('D079')
            ->andReturn([
                'sukses' => true,
                'poli_belum' => 1,
                'pasien_ranap' => 1,
                'konsultasi_belum' => 1,
            ]);
        $mockSimrs->shouldReceive('poliHariIni')
            ->once()
            ->with('D079', null)
            ->andReturn([
                'sukses' => true,
                'tanggal' => now()->toDateString(),
                'total' => 2,
                'total_belum' => 1,
                'total_sudah' => 1,
                'data' => [
                    [
                        'no_reg' => '001',
                        'no_rawat' => '2026/12/04/000001',
                        'no_rm' => '001234',
                        'nm_pasien' => 'BUDI SANTOSO',
                        'jk' => 'L',
                        'tgl_registrasi' => now()->toDateString(),
                        'jam_reg' => '08:15',
                        'nm_poli' => 'POLI PENYAKIT DALAM',
                        'stts' => 'Belum',
                        'status_lanjut' => 'Ralan',
                        'umur' => '45 Th',
                    ],
                    [
                        'no_reg' => '002',
                        'no_rawat' => '2026/12/04/000002',
                        'no_rm' => '005678',
                        'nm_pasien' => 'SITI RAHMA',
                        'jk' => 'P',
                        'tgl_registrasi' => now()->toDateString(),
                        'jam_reg' => '08:30',
                        'nm_poli' => 'POLI PENYAKIT DALAM',
                        'stts' => 'Sudah',
                        'status_lanjut' => 'Ralan',
                        'umur' => '38 Th',
                    ],
                ],
            ]);

        $mockSimrs->shouldReceive('pasienRanap')
            ->once()
            ->with('D079')
            ->andReturn([
                'sukses' => true,
                'total' => 1,
                'data' => [
                    [
                        'no_rawat' => '2026/12/01/000010',
                        'no_rm' => '009999',
                        'nm_pasien' => 'AHMAD FAUZI',
                        'jk' => 'L',
                        'kd_kamar' => 'MAWAR-01',
                        'nm_bangsal' => 'BANGSAL MAWAR',
                        'kelas' => 'Kelas 1',
                        'tgl_masuk' => '2026-12-01',
                        'jam_masuk' => '14:20',
                        'diagnosa_awal' => 'DHF',
                        'stts_pulang' => '-',
                    ],
                ],
            ]);

        $mockSimrs->shouldReceive('konsultasiMedik')
            ->once()
            ->with('D079')
            ->andReturn([
                'sukses' => true,
                'total' => 1,
                'total_belum' => 1,
                'total_sudah' => 0,
                'data' => [
                    [
                        'no_permintaan' => 'KM202612040001',
                        'no_rawat' => '2026/12/01/000010',
                        'no_rm' => '009999',
                        'nm_pasien' => 'AHMAD FAUZI',
                        'jk' => 'L',
                        'status_lanjut' => 'Ranap',
                        'nm_poli' => 'IGD',
                        'tanggal' => '2026-12-04 09:00:00',
                        'jenis_permintaan' => 'Konsultasi',
                        'kd_dokter_pengonsul' => 'd114',
                        'nm_dokter_pengonsul' => 'dr. Jaga IGD',
                        'diagnosa_kerja' => 'Obs Febris',
                        'uraian_konsultasi' => 'Mohon advis tatalaksana lanjutan.',
                        'sudah_dijawab' => false,
                        'tgl_jawaban' => null,
                        'diagnosa_jawaban' => null,
                        'uraian_jawaban' => null,
                    ],
                ],
            ]);

        $mockSimrs->shouldReceive('jawabKonsultasiMedik')
            ->once()
            ->with('D079', 'KM202612040001', 'DHF Grade II', 'Lanjutkan cairan IV dan cek trombosit serial.')
            ->andReturn([
                'sukses' => true,
                'pesan' => 'Jawaban konsultasi medik berhasil disimpan.',
                'data' => [
                    'no_permintaan' => 'KM202612040001',
                    'tgl_jawaban' => '2026-12-04 10:15:00',
                    'diagnosa_jawaban' => 'DHF Grade II',
                    'uraian_jawaban' => 'Lanjutkan cairan IV dan cek trombosit serial.',
                    'sudah_dijawab' => true,
                ],
            ]);

        $this->app->instance(SimrsService::class, $mockSimrs);

        $this->sebagai($dokter)
            ->getJson('/api/mobile/simrs/ringkasan')
            ->assertOk()
            ->assertJson([
                'sukses' => true,
                'poli_belum' => 1,
                'pasien_ranap' => 1,
                'konsultasi_belum' => 1,
            ]);

        $this->sebagai($dokter)
            ->getJson('/api/mobile/simrs/poli-hari-ini')
            ->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.no_rm', '001234')
            ->assertJsonPath('data.0.stts', 'Belum');

        $this->sebagai($dokter)
            ->getJson('/api/mobile/simrs/pasien-ranap')
            ->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.kd_kamar', 'MAWAR-01');

        $this->sebagai($dokter)
            ->getJson('/api/mobile/simrs/konsultasi-medik')
            ->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('total_belum', 1)
            ->assertJsonPath('data.0.no_permintaan', 'KM202612040001');

        // Validasi payload kosong
        $this->sebagai($dokter)
            ->postJson('/api/mobile/simrs/konsultasi-medik/jawab', [
                'no_permintaan' => 'KM202612040001',
                'diagnosa_kerja' => '',
                'uraian_jawaban' => '',
            ])
            ->assertStatus(422)
            ->assertJsonPath('sukses', false);

        // Kirim jawaban valid
        $this->sebagai($dokter)
            ->postJson('/api/mobile/simrs/konsultasi-medik/jawab', [
                'no_permintaan' => 'KM202612040001',
                'diagnosa_kerja' => 'DHF Grade II',
                'uraian_jawaban' => 'Lanjutkan cairan IV dan cek trombosit serial.',
            ])
            ->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('data.sudah_dijawab', true);
    }
}
