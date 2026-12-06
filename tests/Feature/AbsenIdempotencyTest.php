<?php

namespace Tests\Feature;

use App\Models\Absensi;
use App\Models\ApiToken;
use App\Models\JadwalShift;
use App\Models\Pengaturan;
use App\Models\Profesi;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AbsenIdempotencyTest extends TestCase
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

    private function buatUser(string $nama, ?string $namaProfesi = null, bool $denganShift = true): User
    {
        $urut = ++self::$urut;
        $profesiId = $namaProfesi ? Profesi::firstOrCreate(['nama' => $namaProfesi])->id : null;

        $user = User::create([
            'nama_lengkap' => $nama,
            'nip' => '19920'.(100 + $urut),
            'email' => str($nama)->slug().$urut.'@contoh.test',
            'password_hash' => bcrypt('rahasia-kuat'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'profesi_id' => $profesiId,
            'email_verified_at' => now(),
        ]);

        if ($denganShift) {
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
        }

        return $user;
    }

    private function sebagai(User $user): self
    {
        $token = ApiToken::create([
            'user_id' => $user->id,
            'token' => 'tok-idem-'.$user->id.'-'.++self::$urut,
            'expires_at' => now()->addDays(7),
            'last_aktivitas' => now(),
        ]);

        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withUnencryptedCookie('auth_token', $token->token)
            ->withCredentials();
    }

    public function test_retry_absen_masuk_dan_pulang_dengan_client_request_id_sama_tidak_gagal_atau_duplikat(): void
    {
        $dokter = $this->buatUser('dr. Uji Jaringan', 'Dokter', false);

        $nonceMasuk = $this->sebagai($dokter)
            ->getJson('/api/mobile/absen/sesi')
            ->assertOk()
            ->json('nonce');

        $reqIdMasuk = 'req_masuk_'.bin2hex(random_bytes(10));
        $payloadMasuk = [
            'tipe' => 'datang',
            'lat' => self::RS_LAT + 0.000010,
            'lng' => self::RS_LNG + 0.000010,
            'akurasi' => 12.5,
            'nonce' => $nonceMasuk,
            'client_request_id' => $reqIdMasuk,
        ];

        // Percobaan 1 berhasil tersimpan di server
        $res1 = $this->sebagai($dokter)
            ->postJson('/api/mobile/absen', $payloadMasuk)
            ->assertOk()
            ->assertJsonPath('sukses', true);

        // Percobaan 2 (simulasi respons 1 timeout di 3G sehingga klien retry dengan client_request_id sama)
        $res2 = $this->sebagai($dokter)
            ->postJson('/api/mobile/absen', $payloadMasuk)
            ->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('anomali_berat', false);

        $this->assertSame($res1->json('pesan'), $res2->json('pesan'));
        $this->assertSame(1, Absensi::where('user_id', $dokter->id)->count());

        // Sekarang absen pulang + simulasi retry timeout
        $noncePulang = $this->sebagai($dokter)
            ->getJson('/api/mobile/absen/sesi')
            ->assertOk()
            ->json('nonce');

        $reqIdPulang = 'req_pulang_'.bin2hex(random_bytes(10));
        $payloadPulang = [
            'tipe' => 'pulang',
            'lat' => self::RS_LAT + 0.000012,
            'lng' => self::RS_LNG + 0.000011,
            'akurasi' => 13.0,
            'nonce' => $noncePulang,
            'client_request_id' => $reqIdPulang,
        ];

        $this->sebagai($dokter)
            ->postJson('/api/mobile/absen', $payloadPulang)
            ->assertOk()
            ->assertJsonPath('sukses', true);

        $this->sebagai($dokter)
            ->postJson('/api/mobile/absen', $payloadPulang)
            ->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('anomali_berat', false);

        $this->assertSame(1, Absensi::where('user_id', $dokter->id)->whereNotNull('waktu_pulang')->count());
    }

    public function test_replay_nonce_dengan_client_request_id_berbeda_tetap_memicu_anomali_berat(): void
    {
        $dokter = $this->buatUser('dr. Replay Check', 'Dokter', false);

        $nonce = $this->sebagai($dokter)
            ->getJson('/api/mobile/absen/sesi')
            ->assertOk()
            ->json('nonce');

        // Sesi 1 masuk + pulang normal
        $this->sebagai($dokter)
            ->postJson('/api/mobile/absen', [
                'tipe' => 'datang',
                'lat' => self::RS_LAT + 0.000010,
                'lng' => self::RS_LNG + 0.000010,
                'akurasi' => 12.0,
                'nonce' => $nonce,
                'client_request_id' => 'req_awal_'.bin2hex(random_bytes(10)),
            ])
            ->assertOk()
            ->assertJsonPath('sukses', true);

        // Replay nonce yang sama dengan client_request_id BERBEDA tetap harus terdeteksi anomali berat
        $this->sebagai($dokter)
            ->postJson('/api/mobile/absen', [
                'tipe' => 'pulang',
                'lat' => self::RS_LAT + 0.000010,
                'lng' => self::RS_LNG + 0.000010,
                'akurasi' => 12.0,
                'nonce' => $nonce,
                'client_request_id' => 'req_beda_'.bin2hex(random_bytes(10)),
            ])
            ->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('anomali_berat', true);
    }
}
