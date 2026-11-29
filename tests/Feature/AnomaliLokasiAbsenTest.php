<?php

namespace Tests\Feature;

use App\Models\Absensi;
use App\Models\ApiToken;
use App\Models\JadwalShift;
use App\Models\Notifikasi;
use App\Models\Pengaturan;
use App\Models\Shift;
use App\Models\User;
use App\Services\AnomaliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AnomaliLokasiAbsenTest extends TestCase
{
    use RefreshDatabase;

    private static int $urut = 0;

    private const RS_LAT = -8.4991120;

    private const RS_LNG = 140.4049840;

    protected function setUp(): void
    {
        parent::setUp();

        Pengaturan::simpan('lokasi_lat', (string) self::RS_LAT);
        Pengaturan::simpan('lokasi_lng', (string) self::RS_LNG);
        Pengaturan::simpan('radius_meter', '200');
        Pengaturan::simpan('wajib_selfie', '0');
        Pengaturan::simpan('batas_awal_absen_menit', '240');
    }

    private function buatPegawaiDenganShift(string $nama): User
    {
        $urut = ++self::$urut;
        $user = User::create([
            'nama_lengkap' => $nama,
            'nip' => '19910'.(100 + $urut),
            'email' => str($nama)->slug().$urut.'@contoh.test',
            'password_hash' => bcrypt('rahasia-kuat'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'email_verified_at' => now(),
        ]);

        $shift = Shift::create([
            'kategori' => 'Pagi',
            'jam_masuk' => now()->format('H:i:s'),
            'jam_pulang' => now()->copy()->addHours(7)->format('H:i:s'),
            'lintas_hari' => false,
            'aktif' => true,
        ]);

        JadwalShift::create([
            'user_id' => $user->id,
            'shift_id' => $shift->id,
            'tanggal_berlaku' => now()->toDateString(),
        ]);

        return $user;
    }

    private function sebagai(User $user): self
    {
        $token = ApiToken::create([
            'user_id' => $user->id,
            'token' => 'tok-anomali-'.$user->id.'-'.++self::$urut,
            'expires_at' => now()->addDays(7),
            'last_aktivitas' => now(),
        ]);

        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withUnencryptedCookie('auth_token', $token->token)
            ->withCredentials();
    }

    public function test_absen_normal_dengan_nonce_dan_sampel_realistis_tidak_memicu_anomali(): void
    {
        $user = $this->buatPegawaiDenganShift('Pegawai Normal');

        $sesi = $this->sebagai($user)
            ->getJson('/api/mobile/absen/sesi')
            ->assertOk()
            ->assertJsonPath('sukses', true);

        $nonce = $sesi->json('nonce');
        $this->assertNotEmpty($nonce);

        $nowMs = now()->getTimestampMs();
        $this->sebagai($user)
            ->postJson('/api/mobile/absen', [
                'tipe' => 'datang',
                'nonce' => $nonce,
                'lat' => self::RS_LAT + 0.000012,
                'lng' => self::RS_LNG + 0.000018,
                'akurasi' => 14.7,
                'gps_samples' => [
                    [
                        'lat' => self::RS_LAT + 0.000015,
                        'lng' => self::RS_LNG + 0.000014,
                        'accuracy' => 18.4,
                        'altitude' => 12.3,
                        'speed' => 0.2,
                        'timestamp' => $nowMs - 2000,
                    ],
                    [
                        'lat' => self::RS_LAT + 0.000012,
                        'lng' => self::RS_LNG + 0.000018,
                        'accuracy' => 14.7,
                        'altitude' => 12.8,
                        'speed' => 0.1,
                        'timestamp' => $nowMs,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('anomali', false)
            ->assertJsonPath('anomali_berat', false);

        $absen = Absensi::where('user_id', $user->id)->first();
        $this->assertNotNull($absen);
        $this->assertFalse((bool) $absen->flag_anomali);
        $this->assertNull($absen->catatan_anomali);
        $this->assertSame(0, Notifikasi::where('user_id', $user->id)->where('kategori', 'keamanan')->count());
    }

    public function test_nonce_tidak_valid_menandai_anomali_berat_tanpa_memblokir_dan_mengirim_notifikasi(): void
    {
        $user = $this->buatPegawaiDenganShift('Pegawai Replay');

        $this->sebagai($user)
            ->postJson('/api/mobile/absen', [
                'tipe' => 'datang',
                'nonce' => 'deadbeefdeadbeefdeadbeefdeadbeef',
                'lat' => self::RS_LAT + 0.000021,
                'lng' => self::RS_LNG + 0.000022,
                'akurasi' => 15.3,
            ])
            ->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('anomali', true)
            ->assertJsonPath('anomali_berat', true);

        $absen = Absensi::where('user_id', $user->id)->first();
        $this->assertTrue((bool) $absen->flag_anomali);
        $this->assertStringStartsWith(AnomaliService::LABEL_BERAT, (string) $absen->catatan_anomali);

        $notif = Notifikasi::where('user_id', $user->id)
            ->where('kategori', 'keamanan')
            ->first();
        $this->assertNotNull($notif);
        $this->assertStringContainsString('anomali berat', strtolower($notif->isi));
    }

    public function test_pola_mock_location_dan_lompatan_gps_menandai_anomali_berat_serta_notifikasi_user(): void
    {
        $user = $this->buatPegawaiDenganShift('Pegawai Mock GPS');
        $nonce = $this->sebagai($user)->getJson('/api/mobile/absen/sesi')->json('nonce');
        $nowMs = now()->getTimestampMs();

        $this->sebagai($user)
            ->postJson('/api/mobile/absen', [
                'tipe' => 'datang',
                'nonce' => $nonce,
                'lat' => self::RS_LAT + 0.000010,
                'lng' => self::RS_LNG + 0.000010,
                'akurasi' => 5.0,
                'gps_samples' => [
                    [
                        'lat' => self::RS_LAT + 0.003000, // lompat > 300m dari sampel kedua
                        'lng' => self::RS_LNG + 0.000010,
                        'accuracy' => 5.0,
                        'altitude' => 0,
                        'speed' => 0,
                        'timestamp' => $nowMs - 2000,
                    ],
                    [
                        'lat' => self::RS_LAT + 0.000010,
                        'lng' => self::RS_LNG + 0.000010,
                        'accuracy' => 5.0,
                        'altitude' => 0,
                        'speed' => 0,
                        'timestamp' => $nowMs,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('anomali', true)
            ->assertJsonPath('anomali_berat', true);

        $absen = Absensi::where('user_id', $user->id)->first();
        $this->assertTrue((bool) $absen->flag_anomali);
        $this->assertStringContainsString(AnomaliService::LABEL_BERAT, (string) $absen->catatan_anomali);
        $this->assertStringContainsString('Lompatan koordinat', (string) $absen->catatan_anomali);
        $this->assertStringContainsString('Mock Location', (string) $absen->catatan_anomali);

        $this->assertDatabaseHas('notifikasis', [
            'user_id' => $user->id,
            'kategori' => 'keamanan',
            'tipe' => 'warning',
        ]);
    }

    public function test_koordinat_identik_antar_pegawai_menandai_anomali_berat_dan_notifikasi(): void
    {
        $user1 = $this->buatPegawaiDenganShift('Pegawai Pertama');
        $user2 = $this->buatPegawaiDenganShift('Pegawai Kedua');
        $latSama = self::RS_LAT + 0.000031;
        $lngSama = self::RS_LNG + 0.000041;

        $this->sebagai($user1)
            ->postJson('/api/mobile/absen', [
                'tipe' => 'datang',
                'lat' => $latSama,
                'lng' => $lngSama,
                'akurasi' => 12.4,
            ])
            ->assertOk()
            ->assertJsonPath('anomali', false);

        $this->sebagai($user2)
            ->postJson('/api/mobile/absen', [
                'tipe' => 'datang',
                'lat' => $latSama,
                'lng' => $lngSama,
                'akurasi' => 13.1,
            ])
            ->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('anomali', true)
            ->assertJsonPath('anomali_berat', true);

        $absen2 = Absensi::where('user_id', $user2->id)->first();
        $this->assertStringContainsString(AnomaliService::LABEL_BERAT, (string) $absen2->catatan_anomali);
        $this->assertStringContainsString('pegawai lain', (string) $absen2->catatan_anomali);

        $this->assertDatabaseHas('notifikasis', [
            'user_id' => $user2->id,
            'kategori' => 'keamanan',
        ]);
    }

    public function test_request_tanpa_nonce_browser_cache_lama_tetap_aman_tanpa_false_positive(): void
    {
        $user = $this->buatPegawaiDenganShift('Pegawai Cache Lama');

        $this->sebagai($user)
            ->postJson('/api/mobile/absen', [
                'tipe' => 'datang',
                'lat' => self::RS_LAT + 0.000051,
                'lng' => self::RS_LNG + 0.000061,
                'akurasi' => 18.2,
            ])
            ->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('anomali', false)
            ->assertJsonPath('anomali_berat', false);
    }

    public function test_akurasi_indoor_180m_hanya_anomali_ringan_dan_mengirim_notifikasi(): void
    {
        $user = $this->buatPegawaiDenganShift('Pegawai Indoor');

        $this->sebagai($user)
            ->postJson('/api/mobile/absen', [
                'tipe' => 'datang',
                'lat' => self::RS_LAT + 0.000071,
                'lng' => self::RS_LNG + 0.000081,
                'akurasi' => 180.5,
            ])
            ->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('anomali', true)
            ->assertJsonPath('anomali_berat', false);

        $absen = Absensi::where('user_id', $user->id)->first();
        $this->assertTrue((bool) $absen->flag_anomali);
        $this->assertStringNotContainsString(AnomaliService::LABEL_BERAT, (string) $absen->catatan_anomali);

        $notif = Notifikasi::where('user_id', $user->id)->where('kategori', 'keamanan')->first();
        $this->assertNotNull($notif);
        $this->assertStringContainsString('anomali lokasi', strtolower($notif->isi));
    }
}
