<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\AtasanLangsung;
use App\Models\JadwalShift;
use App\Models\Shift;
use App\Models\User;
use App\Services\JadwalImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class JadwalTemplateTest extends TestCase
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

    public function test_template_otomatis_berisi_nip_email_nama_bawahan_dan_dropdown_jam_shift(): void
    {
        $atasan = User::create([
            'nama_lengkap' => 'Kepala Ruangan',
            'email' => 'karu@contoh.test',
            'nip' => '198001012005011001',
            'password_hash' => bcrypt('rahasia123'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'email_verified_at' => now(),
        ]);

        $bawahan = User::create([
            'nama_lengkap' => 'Perawat Satu',
            'email' => 'perawat1@contoh.test',
            'nip' => '199205142019032004',
            'password_hash' => bcrypt('rahasia123'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'email_verified_at' => now(),
        ]);

        User::create([
            'nama_lengkap' => 'Pegawai Lain',
            'email' => 'lain@contoh.test',
            'nip' => '199501012020011009',
            'password_hash' => bcrypt('rahasia123'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'email_verified_at' => now(),
        ]);

        AtasanLangsung::create([
            'user_id' => $bawahan->id,
            'atasan_id' => $atasan->id,
        ]);

        $shiftPagi = Shift::create([
            'kategori' => 'Pagi',
            'jam_masuk' => '07:30:00',
            'jam_pulang' => '14:00:00',
            'aktif' => true,
        ]);

        $shiftSore = Shift::create([
            'kategori' => 'Sore',
            'jam_masuk' => '14:00:00',
            'jam_pulang' => '21:00:00',
            'aktif' => true,
        ]);

        JadwalShift::create([
            'user_id' => $bawahan->id,
            'shift_id' => $shiftPagi->id,
            'tanggal_berlaku' => '2026-12-01',
            'diubah_oleh' => $atasan->id,
        ]);

        $token = $this->buatToken($atasan);

        $res = $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $token)
            ->get('/api/mobile/jadwal/template?bulan=12&tahun=2026');

        $res->assertOk();

        $file = $res->getFile()->getPathname();
        $spreadsheet = IOFactory::load($file);
        $sheet = $spreadsheet->getSheetByName('Jadwal');
        $this->assertNotNull($sheet);

        // Header kolom
        $this->assertSame('NIP', $sheet->getCell('A1')->getValue());
        $this->assertSame('Email', $sheet->getCell('B1')->getValue());
        $this->assertSame('Nama Lengkap', $sheet->getCell('C1')->getValue());
        $this->assertSame('01', (string) $sheet->getCell('D1')->getValue());
        $this->assertSame('31', (string) $sheet->getCell('AH1')->getValue());

        // Baris 2 & 3 otomatis terisi atasan sendiri + bawahan (NIP sebagai teks utuh, urut nama)
        $this->assertSame('198001012005011001', (string) $sheet->getCell('A2')->getValue());
        $this->assertSame('karu@contoh.test', $sheet->getCell('B2')->getValue());
        $this->assertSame('Kepala Ruangan', $sheet->getCell('C2')->getValue());

        $this->assertSame('199205142019032004', (string) $sheet->getCell('A3')->getValue());
        $this->assertSame('perawat1@contoh.test', $sheet->getCell('B3')->getValue());
        $this->assertSame('Perawat Satu', $sheet->getCell('C3')->getValue());
        $this->assertSame('Pagi = 07:30 - 14:00', $sheet->getCell('D3')->getValue());

        // Pegawai lain (bukan bawahan) tidak masuk daftar template atasan ini
        $this->assertNull($sheet->getCell('C4')->getValue());

        // Dropdown aktif & menampilkan panah pilihan (showDropDown = true) dengan jam shift
        $dv = $sheet->getCell('E3')->getDataValidation();
        $this->assertSame(DataValidation::TYPE_LIST, $dv->getType());
        $this->assertTrue($dv->getShowDropDown());
        $this->assertSame('Daftar!$A$2:$A$3', $dv->getFormula1());

        $daftar = $spreadsheet->getSheetByName('Daftar');
        $this->assertNotNull($daftar);
        $this->assertSame('Pagi = 07:30 - 14:00', $daftar->getCell('A2')->getValue());
        $this->assertSame('Sore = 14:00 - 21:00', $daftar->getCell('A3')->getValue());

        // Pilih jam shift dari dropdown di tanggal 2 lalu impor kembali
        $sheet->setCellValue('E3', 'Sore = 14:00 - 21:00');
        $tempEdit = tempnam(sys_get_temp_dir(), 'tpl_edit_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($tempEdit);

        $hasil = app(JadwalImportService::class)->impor($tempEdit, 12, 2026, (int) $atasan->id);
        @unlink($tempEdit);

        $this->assertSame(2, $hasil['sukses']);
        $this->assertSame(2, $hasil['entri']);
        $this->assertEmpty($hasil['galat']);
        $this->assertDatabaseHas('jadwal_shift', [
            'user_id' => $bawahan->id,
            'tanggal_berlaku' => '2026-12-01',
            'shift_id' => $shiftPagi->id,
        ]);
        $this->assertDatabaseHas('jadwal_shift', [
            'user_id' => $bawahan->id,
            'tanggal_berlaku' => '2026-12-02',
            'shift_id' => $shiftSore->id,
        ]);
    }

    public function test_upload_template_via_endpoint_import_otomatis_tersimpan_dan_tampil_di_kelola(): void
    {
        $atasan = User::create([
            'nama_lengkap' => 'Kepala Ruangan Upload',
            'email' => 'karu-upload@contoh.test',
            'nip' => '198101012006011001',
            'password_hash' => bcrypt('rahasia123'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'email_verified_at' => now(),
        ]);

        $bawahan = User::create([
            'nama_lengkap' => 'Perawat Upload',
            'email' => 'perawat-upload@contoh.test',
            'nip' => '199306152020032005',
            'password_hash' => bcrypt('rahasia123'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'email_verified_at' => now(),
        ]);

        AtasanLangsung::create([
            'user_id' => $bawahan->id,
            'atasan_id' => $atasan->id,
        ]);

        $shiftPagi = Shift::create([
            'kategori' => 'Pagi',
            'jam_masuk' => '07:30:00',
            'jam_pulang' => '14:00:00',
            'aktif' => true,
        ]);

        $shiftMalam = Shift::create([
            'kategori' => 'Malam',
            'jam_masuk' => '21:00:00',
            'jam_pulang' => '07:30:00',
            'aktif' => true,
        ]);

        $token = $this->buatToken($atasan);

        // 1. Unduh template untuk Desember 2026
        $download = $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $token)
            ->get('/api/mobile/jadwal/template?bulan=12&tahun=2026');
        $download->assertOk();

        // 2. Isi shift dari dropdown pada beberapa tanggal
        $spreadsheet = IOFactory::load($download->getFile()->getPathname());
        $sheet = $spreadsheet->getSheetByName('Jadwal');
        $sheet->setCellValue('D3', 'Pagi = 07:30 - 14:00');   // 2026-12-01 (Perawat Upload)
        $sheet->setCellValue('E3', 'Malam = 21:00 - 07:30');  // 2026-12-02 (Perawat Upload)
        $sheet->setCellValue('F3', 'Pagi = 07:30 - 14:00');   // 2026-12-03 (Perawat Upload)

        $tempXlsx = tempnam(sys_get_temp_dir(), 'upload_jadwal_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($tempXlsx);

        $uploaded = new UploadedFile(
            $tempXlsx,
            'template_jadwal_2026-12.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        // 3. Upload via POST /api/mobile/jadwal/import (sesuai panggilan frontend)
        $impor = $this->withCredentials()
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withUnencryptedCookie('auth_token', $token)
            ->post('/api/mobile/jadwal/import', [
                'bulan' => 12,
                'tahun' => 2026,
                'file' => $uploaded,
            ]);

        @unlink($tempXlsx);

        $impor->assertOk()
            ->assertJsonPath('sukses', true)
            ->assertJsonPath('pegawai', 2)
            ->assertJsonPath('entri', 3)
            ->assertJsonPath('galat', []);

        // 4. Verifikasi langsung muncul di GET /api/mobile/jadwal/kelola
        $kelola = $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $token)
            ->getJson('/api/mobile/jadwal/kelola?bulan=12&tahun=2026');

        $kelola->assertOk()
            ->assertJsonPath('jadwal_pegawai.'.$bawahan->id.'.2026-12-01', $shiftPagi->id)
            ->assertJsonPath('jadwal_pegawai.'.$bawahan->id.'.2026-12-02', $shiftMalam->id)
            ->assertJsonPath('jadwal_pegawai.'.$bawahan->id.'.2026-12-03', $shiftPagi->id);
    }

    public function test_import_tetap_berhasil_untuk_nip_duplikat_dan_rumus_excel(): void
    {
        $atasan = User::create([
            'nama_lengkap' => 'Atasan Uji',
            'email' => 'atasan-dup@contoh.test',
            'nip' => '198001012005011009',
            'password_hash' => bcrypt('rahasia123'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'email_verified_at' => now(),
        ]);

        // Dua pegawai non-PNS dengan NIP placeholder sama ("0")
        $pegawai1 = User::create([
            'nama_lengkap' => 'Pegawai Kontrak A',
            'email' => 'kontrak-a@contoh.test',
            'nip' => '0',
            'password_hash' => bcrypt('rahasia123'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'email_verified_at' => now(),
        ]);

        $pegawai2 = User::create([
            'nama_lengkap' => 'Pegawai Kontrak B',
            'email' => 'kontrak-b@contoh.test',
            'nip' => '0',
            'password_hash' => bcrypt('rahasia123'),
            'role' => 'pegawai',
            'status' => 'aktif',
            'email_verified_at' => now(),
        ]);

        AtasanLangsung::create(['user_id' => $pegawai1->id, 'atasan_id' => $atasan->id]);
        AtasanLangsung::create(['user_id' => $pegawai2->id, 'atasan_id' => $atasan->id]);

        $shiftPagi = Shift::create([
            'kategori' => 'Pagi',
            'jam_masuk' => '07:30:00',
            'jam_pulang' => '14:00:00',
            'aktif' => true,
        ]);

        $token = $this->buatToken($atasan);
        $download = $this->withCredentials()
            ->withUnencryptedCookie('auth_token', $token)
            ->get('/api/mobile/jadwal/template?bulan=12&tahun=2026');
        $download->assertOk();

        $spreadsheet = IOFactory::load($download->getFile()->getPathname());
        $sheet = $spreadsheet->getSheetByName('Jadwal');
        // Baris 2 = Atasan Uji, Baris 3 = Pegawai Kontrak A, Baris 4 = Pegawai Kontrak B
        $sheet->setCellValue('D3', 'Pagi = 07:30 - 14:00');
        // Pegawai Kontrak B menyalin shift pakai rumus Excel (=D3)
        $sheet->setCellValue('D4', '=D3');

        $tempXlsx = tempnam(sys_get_temp_dir(), 'upload_dup_').'.xlsx';
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($tempXlsx);

        $hasil = app(JadwalImportService::class)->impor($tempXlsx, 12, 2026, (int) $atasan->id);
        @unlink($tempXlsx);

        $this->assertSame(3, $hasil['sukses']);
        $this->assertSame(2, $hasil['entri']);
        $this->assertEmpty($hasil['galat']);
        $this->assertDatabaseHas('jadwal_shift', [
            'user_id' => $pegawai1->id,
            'tanggal_berlaku' => '2026-12-01',
            'shift_id' => $shiftPagi->id,
        ]);
        $this->assertDatabaseHas('jadwal_shift', [
            'user_id' => $pegawai2->id,
            'tanggal_berlaku' => '2026-12-01',
            'shift_id' => $shiftPagi->id,
        ]);
    }
}
