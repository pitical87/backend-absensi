<?php

namespace Tests\Feature;

use App\Models\HariLibur;
use App\Models\JadwalShift;
use App\Models\JadwalTemplateMingguan;
use App\Models\Shift;
use App\Models\SubUnit;
use App\Models\UnitKerja;
use App\Models\User;
use App\Services\JadwalEfektifService;
use App\Services\RekapService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class JadwalTemplateMingguanTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::create([
            'nama_lengkap' => 'Admin Jadwal',
            'email' => 'admin.template@contoh.test',
            'password_hash' => bcrypt('rahasia-kuat'),
            'role' => 'admin',
            'status' => 'aktif',
            'email_verified_at' => now(),
        ]);

        $this->withSession([
            'uid' => (int) $admin->id,
            'role' => 'admin',
            'nama' => $admin->nama_lengkap,
        ]);

        return $admin;
    }

    private function setupSubUnit(): SubUnit
    {
        $unit = UnitKerja::create(['nama' => 'Unit Template']);

        return SubUnit::create(['unit_kerja_id' => $unit->id, 'nama' => 'TU']);
    }

    private function pegawai(SubUnit $subUnit): User
    {
        return User::create([
            'nama_lengkap' => 'Pegawai Template',
            'email' => 'pegawai.template@contoh.test',
            'password_hash' => bcrypt('rahasia-kuat'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'unit_kerja_id' => $subUnit->unit_kerja_id,
            'sub_unit_id' => $subUnit->id,
        ]);
    }

    private function shift(string $kategori, string $masuk, string $pulang): Shift
    {
        return Shift::create([
            'kategori' => $kategori,
            'jam_masuk' => $masuk,
            'jam_pulang' => $pulang,
        ]);
    }

    public function test_admin_dapat_menyimpan_template_shift_per_hari_sub_unit(): void
    {
        $this->admin();
        $subUnit = $this->setupSubUnit();
        $pagi = $this->shift('Pagi', '08:00', '14:00');
        $malam = $this->shift('Malam', '20:00', '08:00');

        $this->postJson(route('admin.jadwal.template-mingguan'), [
            'sub_unit_id' => $subUnit->id,
            'jadwal' => [1 => $pagi->id, 2 => '', 7 => $malam->id],
        ])->assertOk()->assertJson([
            'pesan' => 'Template jadwal mingguan berhasil disimpan.',
        ]);

        $this->assertDatabaseHas('jadwal_template_mingguan', [
            'sub_unit_id' => $subUnit->id,
            'hari' => 1,
            'shift_id' => $pagi->id,
        ]);
        $this->assertDatabaseHas('jadwal_template_mingguan', [
            'sub_unit_id' => $subUnit->id,
            'hari' => 7,
            'shift_id' => $malam->id,
        ]);
        $this->assertDatabaseMissing('jadwal_template_mingguan', [
            'sub_unit_id' => $subUnit->id,
            'hari' => 2,
        ]);

        $this->get(route('admin.jadwal.template-mingguan.index', ['sub_unit' => $subUnit->id]))
            ->assertOk()
            ->assertSee('Template Jadwal Mingguan')
            ->assertSee('Tambah Template')
            ->assertSee('value="'.$pagi->id.'"', false);
        $this->get(route('admin.jadwal.template-mingguan.data'))
            ->assertOk()
            ->assertJsonPath('data.0.unit_nama', 'Unit Template')
            ->assertJsonPath('data.0.sub_unit_nama', 'TU')
            ->assertJsonPath('data.0.jadwal.1.jam_masuk', '08:00');
    }

    public function test_admin_dapat_menghapus_template_mingguan_sub_unit(): void
    {
        $this->admin();
        $subUnit = $this->setupSubUnit();
        $pagi = $this->shift('Pagi', '08:00', '14:00');
        JadwalTemplateMingguan::create([
            'sub_unit_id' => $subUnit->id,
            'hari' => 1,
            'shift_id' => $pagi->id,
        ]);

        $this->postJson(route('admin.jadwal.template-mingguan.hapus'), [
            'sub_unit_id' => $subUnit->id,
        ])->assertOk()->assertJson([
            'pesan' => 'Template jadwal untuk sub unit TU berhasil dihapus.',
        ]);

        $this->assertDatabaseMissing('jadwal_template_mingguan', [
            'sub_unit_id' => $subUnit->id,
        ]);
        $this->get(route('admin.jadwal.index', ['sub_unit' => $subUnit->id]))
            ->assertOk()
            ->assertDontSee('Template Jadwal Mingguan');
    }

    public function test_template_diterapkan_hanya_pada_hari_yang_diatur_dan_tidak_pada_hari_libur(): void
    {
        $subUnit = $this->setupSubUnit();
        $pegawai = $this->pegawai($subUnit);
        $pagi = $this->shift('Pagi', '08:00', '14:00');
        $tanggal = '2026-10-26'; // Senin

        JadwalTemplateMingguan::create([
            'sub_unit_id' => $subUnit->id,
            'hari' => 1,
            'shift_id' => $pagi->id,
        ]);

        $service = app(JadwalEfektifService::class);
        $peta = $service->petaUntukPegawai($pegawai, $tanggal, '2026-10-27');
        $this->assertSame([$tanggal => (int) $pagi->id], $peta);

        HariLibur::create(['tanggal' => $tanggal, 'keterangan' => 'Hari libur uji']);
        $this->assertSame([], $service->petaUntukPegawai($pegawai, $tanggal, $tanggal));
    }

    public function test_jadwal_per_tanggal_mengalahkan_template_meskipun_tanggal_libur(): void
    {
        $subUnit = $this->setupSubUnit();
        $pegawai = $this->pegawai($subUnit);
        $pagi = $this->shift('Pagi', '08:00', '14:00');
        $sore = $this->shift('Sore', '14:00', '20:00');
        $tanggal = '2026-10-26';

        JadwalTemplateMingguan::create([
            'sub_unit_id' => $subUnit->id,
            'hari' => 1,
            'shift_id' => $pagi->id,
        ]);
        HariLibur::create(['tanggal' => $tanggal, 'keterangan' => 'Hari libur uji']);
        JadwalShift::create([
            'user_id' => $pegawai->id,
            'shift_id' => $sore->id,
            'tanggal_berlaku' => $tanggal,
        ]);

        $this->assertSame(
            [$tanggal => (int) $sore->id],
            app(JadwalEfektifService::class)->petaUntukPegawai($pegawai, $tanggal, $tanggal)
        );
    }

    public function test_hari_libur_mingguan_tidak_mewarisi_shift_hari_sebelumnya(): void
    {
        Carbon::setTestNow('2026-10-27 08:00:00'); // Selasa
        try {
            $subUnit = $this->setupSubUnit();
            $pegawai = $this->pegawai($subUnit);
            $pagi = $this->shift('Pagi', '08:00', '14:00');
            JadwalTemplateMingguan::create([
                'sub_unit_id' => $subUnit->id,
                'hari' => 1,
                'shift_id' => $pagi->id,
            ]);

            $this->assertNull($pegawai->shift);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_shift_pegawai_diambil_dari_template_pada_hari_yang_diatur(): void
    {
        Carbon::setTestNow('2026-10-26 08:00:00'); // Senin
        try {
            $subUnit = $this->setupSubUnit();
            $pegawai = $this->pegawai($subUnit);
            $pagi = $this->shift('Pagi', '08:00', '14:00');
            JadwalTemplateMingguan::create([
                'sub_unit_id' => $subUnit->id,
                'hari' => 1,
                'shift_id' => $pagi->id,
            ]);

            $this->assertSame((int) $pagi->id, (int) $pegawai->shift->id);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_rekap_menghitung_hari_template_sebagai_hari_efektif(): void
    {
        Carbon::setTestNow('2026-10-28 12:00:00');
        try {
            $subUnit = $this->setupSubUnit();
            $pegawai = $this->pegawai($subUnit);
            $pagi = $this->shift('Pagi', '08:00', '14:00');
            JadwalTemplateMingguan::create([
                'sub_unit_id' => $subUnit->id,
                'hari' => 1,
                'shift_id' => $pagi->id,
            ]);

            $rekap = app(RekapService::class)->hitung($pegawai->id, 10, 2026);

            $this->assertSame(4, $rekap['hari_efektif']);
            $this->assertSame(4, $rekap['alpa']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_simpan_template_semua_hari_kosong_ditolak_tanpa_menghapus_template_lama(): void
    {
        $this->admin();
        $subUnit = $this->setupSubUnit();
        $pagi = $this->shift('Pagi', '08:00', '14:00');
        JadwalTemplateMingguan::create([
            'sub_unit_id' => $subUnit->id,
            'hari' => 1,
            'shift_id' => $pagi->id,
        ]);

        $this->postJson(route('admin.jadwal.template-mingguan'), [
            'sub_unit_id' => $subUnit->id,
            'jadwal' => [1 => '', 2 => '', 3 => ''],
        ])->assertStatus(422)->assertJsonValidationErrors(['jadwal']);

        $this->assertDatabaseHas('jadwal_template_mingguan', [
            'sub_unit_id' => $subUnit->id,
            'hari' => 1,
            'shift_id' => $pagi->id,
        ]);
    }

    public function test_data_template_melaporkan_jumlah_pegawai_sub_unit_dan_pegawai_tanpa_sub_unit(): void
    {
        $this->admin();
        $subUnit = $this->setupSubUnit();
        $this->pegawai($subUnit);
        User::create([
            'nama_lengkap' => 'Pegawai Tanpa Sub',
            'email' => 'tanpa.sub@contoh.test',
            'password_hash' => bcrypt('rahasia-kuat'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'unit_kerja_id' => $subUnit->unit_kerja_id,
            'sub_unit_id' => null,
        ]);
        $pagi = $this->shift('Pagi', '08:00', '14:00');
        JadwalTemplateMingguan::create([
            'sub_unit_id' => $subUnit->id,
            'hari' => 1,
            'shift_id' => $pagi->id,
        ]);

        $this->getJson(route('admin.jadwal.template-mingguan.data'))
            ->assertOk()
            ->assertJsonPath('data.0.jumlah_pegawai', 1)
            ->assertJsonPath('data.0.pegawai_tanpa_sub_unit', 1)
            ->assertJsonPath('data.0.jadwal.1.aktif', true);
    }

    public function test_jadwal_efektif_menormalisasi_tanggal_berformat_datetime(): void
    {
        $subUnit = $this->setupSubUnit();
        $pegawai = $this->pegawai($subUnit);
        $pagi = $this->shift('Pagi', '08:00', '14:00');
        $tanggal = '2026-10-26'; // Senin
        JadwalTemplateMingguan::create([
            'sub_unit_id' => $subUnit->id,
            'hari' => 1,
            'shift_id' => $pagi->id,
        ]);

        $service = app(JadwalEfektifService::class);
        $petaBanyak = $service->petaUntukBanyakPegawai([$pegawai], '2026-10-26 00:00:00', '2026-10-26 00:00:00');
        $this->assertSame([$pegawai->id => [$tanggal => (int) $pagi->id]], $petaBanyak);
        $this->assertSame((int) $pagi->id, (int) $service->shiftUntukTanggal($pegawai, '2026-10-26 00:00:00')?->id);
    }

    public function test_pegawai_template_mingguan_bisa_ajukan_dan_disetujui_ubah_jadwal(): void
    {
        Carbon::setTestNow('2026-10-25 08:00:00'); // Minggu
        try {
            $admin = $this->admin();
            $subUnit = $this->setupSubUnit();
            $pegawai = $this->pegawai($subUnit);
            $pagi = $this->shift('Pagi', '08:00', '14:00');
            $sore = $this->shift('Sore', '14:00', '20:00');
            JadwalTemplateMingguan::create([
                'sub_unit_id' => $subUnit->id,
                'hari' => 1, // Senin
                'shift_id' => $pagi->id,
            ]);

            $svc = app(\App\Services\UbahJadwalService::class);
            $mendatang = $svc->jadwalMendatang($pegawai->id);
            $this->assertNotEmpty($mendatang);
            $this->assertSame('2026-10-26', Carbon::parse($mendatang[0]->tanggal_berlaku)->toDateString());

            $simpan = $svc->simpan($pegawai, '2026-10-26', $sore->id, 'Tukar dinas');
            $this->assertTrue($simpan['ok'], $simpan['pesan']);
            $this->assertNull($simpan['pengajuan']->jadwal_shift_id);

            $putusan = $svc->putuskan($simpan['pengajuan'], 'setuju', $admin->id, 'OK');
            $this->assertTrue($putusan['ok'], $putusan['pesan']);
            $this->assertDatabaseHas('jadwal_shift', [
                'user_id' => $pegawai->id,
                'shift_id' => $sore->id,
                'tanggal_berlaku' => '2026-10-26',
            ]);
            // Hari Senin minggu berikutnya tetap mengikuti template (Pagi)
            $this->assertSame(
                (int) $pagi->id,
                (int) app(JadwalEfektifService::class)->shiftUntukTanggal($pegawai, '2026-11-02')?->id
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_api_kelola_jadwal_menampilkan_jadwal_dari_template_mingguan(): void
    {
        Carbon::setTestNow('2026-10-26 08:00:00');
        try {
            $admin = $this->admin();
            $subUnit = $this->setupSubUnit();
            $pegawai = $this->pegawai($subUnit);
            $pagi = $this->shift('Pagi', '08:00', '14:00');
            JadwalTemplateMingguan::create([
                'sub_unit_id' => $subUnit->id,
                'hari' => 1,
                'shift_id' => $pagi->id,
            ]);

            $token = \App\Models\ApiToken::create([
                'user_id' => $admin->id,
                'token' => 'tok-kelola-template',
                'expires_at' => now()->addDays(7),
                'last_aktivitas' => now(),
            ]);

            $res = $this->withCredentials()
                ->withUnencryptedCookie('auth_token', $token->token)
                ->getJson('/api/mobile/jadwal/kelola?bulan=10&tahun=2026')
                ->assertOk()
                ->assertJsonPath('sukses', true);

            $this->assertSame((int) $pagi->id, $res->json('jadwal_pegawai.'.$pegawai->id.'.2026-10-26'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_edit_pegawai_tanpa_field_shift_tidak_menghapus_jadwal_manual_hari_ini(): void
    {
        Carbon::setTestNow('2026-10-26 08:00:00');
        try {
            $this->admin();
            $subUnit = $this->setupSubUnit();
            $profesi = \App\Models\Profesi::create(['nama' => 'Perawat']);
            $pegawai = $this->pegawai($subUnit);
            $pegawai->update(['profesi_id' => $profesi->id, 'email' => 'pegawai.template@gmail.com']);
            $pagi = $this->shift('Pagi', '08:00', '14:00');

            JadwalShift::create([
                'user_id' => $pegawai->id,
                'shift_id' => $pagi->id,
                'tanggal_berlaku' => '2026-10-26',
            ]);

            $this->post('/admin/pegawai/simpan', [
                'id' => $pegawai->id,
                'nama_lengkap' => 'Pegawai Template Diedit',
                'email' => $pegawai->email,
                'unit_kerja_id' => $subUnit->unit_kerja_id,
                'sub_unit_id' => $subUnit->id,
                'profesi_id' => $profesi->id,
                'jabatan_kategori' => 'Staf/Pelaksana',
                'posisi' => 'Staf',
                'status_pegawai' => 'Non-PNS',
            ])->assertRedirect('admin/pegawai');

            $this->assertDatabaseHas('jadwal_shift', [
                'user_id' => $pegawai->id,
                'shift_id' => $pagi->id,
                'tanggal_berlaku' => '2026-10-26',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }
}
