<?php

namespace App\Services;

use App\Models\JadwalShift;
use App\Models\Shift;
use App\Models\User;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Pembuat template Excel import jadwal shift.
 *
 * Dipakai bersama oleh halaman admin (admin/jadwal/template) dan API mobile
 * (api/mobile/jadwal/template) supaya format berkasnya selalu sama.
 *
 * Format grid: NIP | Email | Nama Lengkap | 01 | 02 | ... , baris pegawai
 * terisi otomatis (NIP, Email, Nama Lengkap) dan setiap sel tanggal memakai
 * dropdown shift lengkap dengan jam (mis. "Pagi = 07:30 - 14:00").
 */
class JadwalTemplateService
{
    /**
     * Buat berkas template dan kembalikan path file sementara.
     *
     * Pemanggil yang mengirim berkas (response()->download) bertanggung jawab
     * menghapus file ini setelah dikirim.
     *
     * @param  Collection<int, User>|null  $pegawai  Daftar pegawai yang diisi otomatis; bila null ambil semua pegawai aktif non-admin.
     */
    public function buat(int $bulan, int $tahun, ?Collection $pegawai = null): string
    {
        $hariDalamBulan = (int) cal_days_in_month(CAL_GREGORIAN, $bulan, $tahun);

        $daftarPegawai = $pegawai ?? User::where('role', '!=', 'admin')
            ->where('status', 'aktif')
            ->orderBy('nama_lengkap')
            ->get(['id', 'nip', 'email', 'nama_lengkap']);

        $shiftAktif = Shift::where('aktif', 1)
            ->orderBy('kategori')
            ->orderBy('jam_masuk')
            ->get();

        $labelShiftById = [];
        foreach ($shiftAktif as $s) {
            $labelShiftById[(int) $s->id] = $this->formatLabelShift($s);
        }

        // Ambil jadwal eksisting pada bulan/tahun terpilih agar tidak mulai dari nol
        // jika pegawai sudah pernah memiliki jadwal di bulan tersebut.
        $jadwalEksisting = [];
        $pegawaiIds = $daftarPegawai->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($pegawaiIds !== []) {
            $awal = sprintf('%04d-%02d-01', $tahun, $bulan);
            $akhir = sprintf('%04d-%02d-%02d', $tahun, $bulan, $hariDalamBulan);

            JadwalShift::whereIn('user_id', $pegawaiIds)
                ->where('tanggal_berlaku', '>=', $awal)
                ->where('tanggal_berlaku', '<=', $akhir)
                ->get(['user_id', 'tanggal_berlaku', 'shift_id'])
                ->each(function ($j) use (&$jadwalEksisting) {
                    $tgl = substr((string) $j->tanggal_berlaku, 0, 10);
                    $jadwalEksisting[(int) $j->user_id][$tgl] = (int) $j->shift_id;
                });
        }

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Jadwal');

        $sheet->setCellValue('A1', 'NIP');
        $sheet->setCellValue('B1', 'Email');
        $sheet->setCellValue('C1', 'Nama Lengkap');

        for ($hari = 1; $hari <= $hariDalamBulan; $hari++) {
            $kolom = Coordinate::stringFromColumnIndex($hari + 3);
            $sheet->setCellValue($kolom.'1', sprintf('%02d', $hari));
        }

        $kolomTerakhir = Coordinate::stringFromColumnIndex($hariDalamBulan + 3);
        $sheet->getStyle('A1:'.$kolomTerakhir.'1')->getFont()->setBold(true);

        // Isi otomatis NIP, Email, Nama Lengkap, dan jadwal eksisting (jika ada).
        $baris = 2;
        foreach ($daftarPegawai as $p) {
            $nip = trim((string) ($p->nip ?? ''));
            $email = trim((string) ($p->email ?? ''));
            $nama = trim((string) ($p->nama_lengkap ?? ''));

            $sheet->setCellValueExplicit('A'.$baris, $nip, DataType::TYPE_STRING);
            $sheet->setCellValue('B'.$baris, $email);
            $sheet->setCellValue('C'.$baris, $nama);

            $petaUser = $jadwalEksisting[(int) $p->id] ?? [];
            if ($petaUser !== []) {
                for ($hari = 1; $hari <= $hariDalamBulan; $hari++) {
                    $tgl = sprintf('%04d-%02d-%02d', $tahun, $bulan, $hari);
                    $shiftId = $petaUser[$tgl] ?? null;
                    if ($shiftId && isset($labelShiftById[$shiftId])) {
                        $kolom = Coordinate::stringFromColumnIndex($hari + 3);
                        $sheet->setCellValue($kolom.$baris, $labelShiftById[$shiftId]);
                    }
                }
            }

            $baris++;
        }

        $barisAkhir = max(501, $baris + 50);

        // NIP sering dibaca Excel sebagai angka panjang, kunci sebagai teks.
        $sheet->getStyle('A2:A'.$barisAkhir)->getNumberFormat()->setFormatCode('@');

        $lebar = ['A' => 22, 'B' => 28, 'C' => 26];
        foreach ($lebar as $kolom => $px) {
            $sheet->getColumnDimension($kolom)->setWidth($px);
        }
        for ($hari = 1; $hari <= $hariDalamBulan; $hari++) {
            $kolom = Coordinate::stringFromColumnIndex($hari + 3);
            $sheet->getColumnDimension($kolom)->setWidth(20);
        }

        $pilihan = array_values($labelShiftById);
        $this->tambahDropdownShift($spreadsheet, $sheet, $kolomTerakhir, $barisAkhir, $pilihan);

        // Bekukan baris header dan tiga kolom identitas saat file dibuka.
        $sheet->freezePane('D2');

        $petunjuk = $spreadsheet->createSheet();
        $petunjuk->setTitle('Petunjuk');

        $contohShift = $pilihan[0] ?? 'Pagi = 07:30 - 14:00';
        $contoh = ['198605142010011001', 'budi@rsud-mrk.id', 'Budi Santoso'];
        $contohJadwal = [];
        for ($hari = 1; $hari <= $hariDalamBulan; $hari++) {
            $contohJadwal[] = ($hari % 7 === 0) ? null : $contohShift;
        }

        $barisPetunjuk = [
            ['Import Jadwal Shift — '.BULAN_ID[$bulan].' '.$tahun],
            [],
            ['1', 'Kolom NIP, Email, dan Nama Lengkap pegawai sudah terisi otomatis di sheet Jadwal.'],
            ['', 'Anda dapat menambah/menghapus baris pegawai sesuai kebutuhan. Pegawai yang tidak ada di file tidak tersentuh.'],
            ['', 'Hanya pegawai aktif (role selain admin) yang bisa diimpor.'],
            ['2', 'Kolom tanggal dimulai setelah kolom Nama Lengkap, bernomor 01 sampai '.$hariDalamBulan.'.'],
            ['', 'Pilih jam shift langsung dari dropdown di tiap tanggal (mis. "'.$contohShift.'"). Sel kosong berarti libur.'],
            ['3', 'Jadwal bulan '.BULAN_ID[$bulan].' '.$tahun.' untuk pegawai pada baris tersebut'],
            ['', 'dihapus lalu diisi ulang dari isi file. Baris tanpa nilai shift sama sekali akan mengosongkan jadwal bulan itu.'],
            ['4', 'Satu pegawai hanya boleh satu baris.'],
            ['5', 'Bila ada satu sel shift yang tidak dikenal, seluruh baris dilewati tanpa'],
            ['', 'mengubah data, agar jadwal lama tidak terhapus sebagian.'],
            [],
            ['Contoh baris (baris contoh ini boleh dihapus):'],
            array_merge($contoh, $contohJadwal),
        ];

        foreach ($barisPetunjuk as $no => $nilai) {
            foreach ((array) $nilai as $kol => $isi) {
                if ($isi === null || $isi === '') {
                    continue;
                }
                $petunjuk->setCellValue(Coordinate::stringFromColumnIndex($kol + 1).($no + 1), $isi);
            }
        }
        $petunjuk->getStyle('A1')->getFont()->setBold(true);
        $petunjuk->getStyle('A14')->getFont()->setBold(true);
        $petunjuk->getColumnDimension('A')->setWidth(4);
        $petunjuk->getColumnDimension('B')->setWidth(120);

        $spreadsheet->setActiveSheetIndex(0);

        // Tulis langsung ke file temp; nama berkas yang dikirim sudah diatur
        // lewat response()->download, jadi tidak ada file stub yang tertinggal.
        $temp = tempnam(sys_get_temp_dir(), 'tpl_jadwal_');
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($temp);

        return $temp;
    }

    /**
     * Nama berkas template, mis. template_jadwal_2027-03.xlsx
     */
    public function namaBerkas(int $bulan, int $tahun): string
    {
        return sprintf('template_jadwal_%04d-%02d.xlsx', $tahun, $bulan);
    }

    /**
     * Nama shift beserta jam siap pakai untuk dropdown, mis. "Pagi = 07:30 - 14:00".
     * Format ini dikenali langsung oleh JadwalImportService::petaShift().
     *
     * @return array<int, string>
     */
    public function pilihanShift(): array
    {
        return Shift::where('aktif', 1)
            ->orderBy('kategori')
            ->orderBy('jam_masuk')
            ->get()
            ->map(fn (Shift $s) => $this->formatLabelShift($s))
            ->values()
            ->all();
    }

    private function formatLabelShift(Shift $shift): string
    {
        return $shift->kategori.' = '.$shift->jam_masuk->format('H:i').' - '.$shift->jam_pulang->format('H:i');
    }

    /**
     * Dropdown jam shift (disimpan di sheet "Daftar" yang disembunyikan).
     *
     * @param  array<int, string>  $pilihan
     */
    private function tambahDropdownShift(
        Spreadsheet $spreadsheet,
        Worksheet $jadwal,
        string $kolomTerakhir,
        int $barisAkhir,
        array $pilihan
    ): void {
        if ($pilihan === []) {
            return;
        }

        $daftar = $spreadsheet->createSheet();
        $daftar->setTitle('Daftar');
        $daftar->setCellValue('A1', 'Daftar Shift');

        $baris = 2;
        foreach ($pilihan as $nilai) {
            $daftar->setCellValue('A'.$baris++, $nilai);
        }
        $jumlah = $baris - 1;
        $daftar->setSheetState(Worksheet::SHEETSTATE_HIDDEN);

        $dv = new DataValidation;
        $dv->setType(DataValidation::TYPE_LIST);
        $dv->setFormula1('Daftar!$A$2:$A$'.$jumlah);
        $dv->setAllowBlank(true);
        // Di PhpSpreadsheet, setShowDropDown(true) menulis showDropDown="0" di OOXML
        // sehingga tombol panah dropdown tampil di Excel, LibreOffice, dan Google Sheets.
        $dv->setShowDropDown(true);
        $dv->setShowErrorMessage(true);
        $dv->setErrorTitle('Nilai tidak valid');
        $dv->setError('Pilih jam shift dari daftar dropdown.');
        $jadwal->setDataValidation('D2:'.$kolomTerakhir.$barisAkhir, $dv);
    }
}
