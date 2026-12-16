<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AtasanLangsung;
use App\Models\HariLibur;
use App\Models\JadwalShift;
use App\Models\JadwalTemplateMingguan;
use App\Models\Shift;
use App\Models\SubUnit;
use App\Models\User;
use App\Services\AtasanLangsungService;
use App\Services\JadwalImportService;
use App\Services\JadwalTemplateService;
use App\Services\ParafQrService;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class JadwalController extends Controller
{
    public function jadwal(Request $req): JsonResponse
    {
        $user = $req->get('user');

        $shift = $user->shift;

        return response()->json([
            'sukses' => true,
            'shift' => $shift ? [
                'id' => $shift->id,
                'kategori' => $shift->kategori,
                'jam_masuk' => Carbon::parse($shift->jam_masuk)->format('H:i'),
                'jam_pulang' => Carbon::parse($shift->jam_pulang)->format('H:i'),
            ] : null,
            'izinkan_pilih' => pengaturan('izinkan_pilih_shift', '1') === '1',
        ]);
    }

    private function barisJadwal(string $tgl, ?Shift $shift): array
    {
        return [
            'tanggal' => $tgl,
            'hari' => Carbon::parse($tgl)->locale('id')->translatedFormat('l'),
            'shift' => $shift ? [
                'id' => $shift->id,
                'kategori' => $shift->kategori,
                'jam_masuk' => Carbon::parse($shift->jam_masuk)->format('H:i'),
                'jam_pulang' => Carbon::parse($shift->jam_pulang)->format('H:i'),
            ] : null,
        ];
    }

    private function jadwalRentang(User $user, string $mulai, string $sampai): array
    {
        $peta = app(\App\Services\JadwalEfektifService::class)
            ->petaUntukPegawai($user, $mulai, $sampai);
        $shiftById = Shift::whereIn('id', array_values($peta))
            ->get()
            ->keyBy('id');

        $hasil = [];
        for ($t = strtotime($mulai); $t <= strtotime($sampai); $t += 86400) {
            $tgl = date('Y-m-d', $t);
            $shift = isset($peta[$tgl]) ? $shiftById->get($peta[$tgl]) : null;
            $hasil[] = $this->barisJadwal($tgl, $shift);
        }

        return $hasil;
    }

    public function jadwalHariIni(Request $req): JsonResponse
    {
        $user = $req->get('user');

        return response()->json([
            'sukses' => true,
            'data' => $this->jadwalRentang($user, now()->toDateString(), now()->toDateString()),
        ]);
    }

    public function jadwalMingguan(Request $req): JsonResponse
    {
        $user = $req->get('user');
        $mulai = now()->startOfWeek(Carbon::MONDAY);

        if ($req->query('mulai')) {
            try {
                $mulai = Carbon::createFromFormat('Y-m-d', $req->query('mulai'));
            } catch (\Throwable) {
                return response()->json(['sukses' => false, 'pesan' => 'Parameter mulai harus format Y-m-d.'], 422);
            }
            if (! $mulai) {
                return response()->json(['sukses' => false, 'pesan' => 'Parameter mulai harus format Y-m-d.'], 422);
            }
        }

        $sampai = (clone $mulai)->addDays(6);

        return response()->json([
            'sukses' => true,
            'periode' => ['mulai' => $mulai->toDateString(), 'sampai' => $sampai->toDateString()],
            'data' => $this->jadwalRentang($user, $mulai->toDateString(), $sampai->toDateString()),
        ]);
    }

    public function jadwalBulanan(Request $req): JsonResponse
    {
        $user = $req->get('user');
        $bulan = (int) ($req->query('bulan') ?: now()->month);
        $tahun = (int) ($req->query('tahun') ?: now()->year);

        if ($bulan < 1 || $bulan > 12 || $tahun < 2000 || $tahun > (int) now()->year + 1) {
            return response()->json(['sukses' => false, 'pesan' => 'Parameter bulan/tahun tidak valid.'], 422);
        }

        $awal = sprintf('%04d-%02d-01', $tahun, $bulan);
        $akhir = sprintf('%04d-%02d-%02d', $tahun, $bulan, Carbon::createFromDate($tahun, $bulan, 1)->daysInMonth);

        return response()->json([
            'sukses' => true,
            'periode' => ['bulan' => $bulan, 'tahun' => $tahun, 'label' => (BULAN_ID[$bulan] ?? $bulan).' '.$tahun],
            'data' => $this->jadwalRentang($user, $awal, $akhir),
        ]);
    }

    public function jadwalSayaPdf(Request $req, ParafQrService $parafQr): Response|JsonResponse
    {
        $user = $req->get('user');
        $bulan = (int) ($req->query('bulan') ?: now()->month);
        $tahun = (int) ($req->query('tahun') ?: now()->year);

        if ($bulan < 1 || $bulan > 12 || $tahun < 2000 || $tahun > (int) now()->year + 1) {
            return response()->json([
                'sukses' => false,
                'pesan' => 'Parameter bulan/tahun tidak valid.',
            ], 422);
        }

        $pegawai = User::with(['unitKerja', 'subUnit', 'jabatan', 'profesi'])
            ->find((int) $user->id);

        if (! $pegawai) {
            return response()->json([
                'sukses' => false,
                'pesan' => 'Pegawai tidak ditemukan.',
            ], 404);
        }

        $hariDalamBulan = (int) Carbon::createFromDate($tahun, $bulan, 1)->daysInMonth;
        $awal = sprintf('%04d-%02d-01', $tahun, $bulan);
        $akhir = sprintf('%04d-%02d-%02d', $tahun, $bulan, $hariDalamBulan);

        pastikan_libur_tetap($tahun);
        $liburMap = [];
        foreach (HariLibur::where('tanggal', '>=', $awal)->where('tanggal', '<=', $akhir)->get() as $libur) {
            $liburMap[$libur->tanggal->format('Y-m-d')] = $libur->keterangan ?: 'Hari Libur';
        }

        $peta = app(\App\Services\JadwalEfektifService::class)
            ->petaUntukPegawai($pegawai, $awal, $akhir);
        $shiftById = Shift::whereIn('id', array_values($peta))
            ->get()
            ->keyBy('id');

        $baris = [];
        $totalMasuk = 0;
        $totalLibur = 0;
        $hitungShift = [];

        for ($hari = 1; $hari <= $hariDalamBulan; $hari++) {
            $tgl = sprintf('%04d-%02d-%02d', $tahun, $bulan, $hari);
            $carbon = Carbon::createFromDate($tahun, $bulan, $hari);
            $isMinggu = $carbon->dayOfWeek === Carbon::SUNDAY;
            $hariTanggal = HARI_ID[(int) $carbon->dayOfWeek].', '.$carbon->format('d/m/Y');

            $shift = isset($peta[$tgl]) ? $shiftById->get($peta[$tgl]) : null;
            $ketLibur = $liburMap[$tgl] ?? '';

            if ($shift) {
                $totalMasuk++;
                $kat = (string) $shift->kategori;
                $hitungShift[$kat] = ($hitungShift[$kat] ?? 0) + 1;
                $ket = $ketLibur !== '' ? $ketLibur : ($shift->lintas_hari ? 'Lintas hari' : '');

                $baris[] = [
                    'no' => $hari,
                    'hari_tanggal' => $hariTanggal,
                    'minggu' => $isMinggu,
                    'shift' => $kat,
                    'jam_masuk' => Carbon::parse($shift->jam_masuk)->format('H:i'),
                    'jam_pulang' => Carbon::parse($shift->jam_pulang)->format('H:i'),
                    'ket' => $ket,
                ];
            } else {
                $totalLibur++;
                $baris[] = [
                    'no' => $hari,
                    'hari_tanggal' => $hariTanggal,
                    'minggu' => $isMinggu,
                    'shift' => '-',
                    'jam_masuk' => '-',
                    'jam_pulang' => '-',
                    'ket' => $ketLibur !== '' ? $ketLibur : 'Libur / Tidak terjadwal',
                ];
            }
        }

        $rincianParts = [];
        foreach ($hitungShift as $kat => $jumlah) {
            $rincianParts[] = "{$kat}: {$jumlah}";
        }

        $atasanId = AtasanLangsung::where('user_id', (int) $pegawai->id)
            ->where('atasan_id', '!=', (int) $pegawai->id)
            ->value('atasan_id');
        $atasanUser = $atasanId ? User::find((int) $atasanId) : null;

        $instansiDefault = strtoupper((string) pengaturan('nama_instansi', 'RSUD MERAUKE'));
        $unitKerja = $pegawai->subUnit?->nama
            ?? $pegawai->unitKerja?->nama
            ?? $instansiDefault;
        $jabatan = $pegawai->jabatan?->nama
            ?? $pegawai->profesi?->nama
            ?? '-';

        $logoKiri = $this->gambarKeDataUri(public_path('assets/img/kop-kabupaten-merauke.png'));
        $logoKanan = $this->gambarKeDataUri(public_path('assets/img/kop-rsud-merauke.png'));
        $namaBulan = BULAN_ID[$bulan] ?? (string) $bulan;

        $html = view('pdf.jadwal_shift_pribadi', [
            'pegawai' => [
                'nama' => (string) $pegawai->nama_lengkap,
                'nip' => (string) ($pegawai->nip ?? ''),
                'pangkat_gol' => (string) ($pegawai->pangkat_gol ?? '-'),
                'jabatan' => (string) $jabatan,
                'unit_kerja' => (string) $unitKerja,
                'qr_paraf' => $parafQr->qrDataUri((int) $pegawai->id),
            ],
            'atasan' => [
                'nama' => (string) ($atasanUser?->nama_lengkap ?? ''),
                'nip' => (string) ($atasanUser?->nip ?? ''),
            ],
            'baris' => $baris,
            'ringkasan' => [
                'total_masuk' => $totalMasuk,
                'total_libur' => $totalLibur,
                'rincian_shift' => implode(', ', $rincianParts),
            ],
            'bulan' => $bulan,
            'tahun' => $tahun,
            'namaBulan' => $namaBulan,
            'tanggalCetak' => tgl_id(now()->format('Y-m-d'), false),
            'logoKiri' => $logoKiri,
            'logoKanan' => $logoKanan,
        ])->render();

        $options = new Options;
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'Helvetica');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');

        @set_time_limit(120);
        ini_set('memory_limit', '256M');
        $dompdf->render();

        catat_aktivitas(
            'Cetak Jadwal Shift Pribadi',
            sprintf('%s mengunduh PDF jadwal %s %d', $pegawai->nama_lengkap, $namaBulan, $tahun),
            (int) $pegawai->id
        );

        $namaFile = sprintf('jadwal-shift-%04d-%02d.pdf', $tahun, $bulan);

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$namaFile.'"',
        ]);
    }

    private function gambarKeDataUri(string $path): ?string
    {
        if (! is_file($path)) {
            return null;
        }

        $isi = file_get_contents($path);
        if ($isi === false) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode($isi);
    }

    /**
     * Hanya admin atau pegawai yang tercatat memiliki bawahan langsung yang
     * berwenang mengakses endpoint kelola jadwal.
     */
    private function cekWewenangKelola(Request $req): ?JsonResponse
    {
        $user = $req->get('user');
        if (! $user) {
            return response()->json(['sukses' => false, 'pesan' => 'Tidak terautentikasi.'], 401);
        }
        if ($user->role === 'admin' || app(AtasanLangsungService::class)->punyaBawahan($user)) {
            return null;
        }

        return response()->json([
            'sukses' => false,
            'pesan' => 'Menu kelola jadwal hanya tersedia bagi atasan langsung yang memiliki bawahan.',
        ], 403);
    }

    /**
     * Rekapitulasi pengaturan jadwal shift pegawai — serupa halaman admin/jadwal.
     * Menyediakan daftar sub unit, shift aktif, pegawai per sub unit beserta grid
     * jadwal bulanan, serta seluruh pegawai aktif dan karyawan yang punya jadwal
     * tersimpan pada bulan terpilih.
     */
    public function kelola(Request $req): JsonResponse
    {
        if ($tolak = $this->cekWewenangKelola($req)) {
            return $tolak;
        }

        $bulan = (int) ($req->query('bulan') ?: now()->month);
        $tahun = (int) ($req->query('tahun') ?: now()->year);
        $subUnitId = (int) $req->query('sub_unit');

        if ($bulan < 1 || $bulan > 12 || $tahun < 2000 || $tahun > (int) now()->year + 1) {
            return response()->json(['sukses' => false, 'pesan' => 'Parameter bulan/tahun tidak valid.'], 422);
        }

        $subUnits = SubUnit::select('sub_unit.id', 'sub_unit.nama', 'uk.nama as unit_nama')
            ->join('unit_kerja as uk', 'uk.id', '=', 'sub_unit.unit_kerja_id')
            ->orderBy('uk.nama')->orderBy('sub_unit.nama')
            ->get()
            ->map(fn ($su) => [
                'id' => (int) $su->id,
                'nama' => $su->nama,
                'unit_nama' => $su->unit_nama,
            ])
            ->values();

        $awal = sprintf('%04d-%02d-01', $tahun, $bulan);
        $akhir = sprintf('%04d-%02d-%02d', $tahun, $bulan,
            cal_days_in_month(CAL_GREGORIAN, $bulan, $tahun));

        $pegawai = collect();
        $jadwal = [];
        $templateMingguan = [];

        if ($subUnitId) {
            $pegawai = User::where('sub_unit_id', $subUnitId)
                ->where('role', '!=', 'admin')
                ->where('status', 'aktif')
                ->orderBy('nama_lengkap')
                ->get()
                ->map(fn ($p) => [
                    'id' => (int) $p->id,
                    'nama_lengkap' => $p->nama_lengkap,
                ])
                ->values();

            $userIds = User::where('sub_unit_id', $subUnitId)
                ->where('role', '!=', 'admin')
                ->pluck('id')
                ->toArray();

            JadwalShift::whereIn('user_id', $userIds)
                ->where('tanggal_berlaku', '>=', $awal)
                ->where('tanggal_berlaku', '<=', $akhir)
                ->get()
                ->each(function ($j) use (&$jadwal) {
                    $jadwal[(string) $j->user_id][(string) $j->tanggal_berlaku] = (int) $j->shift_id;
                });

            $templateMingguan = JadwalTemplateMingguan::where('sub_unit_id', $subUnitId)
                ->pluck('shift_id', 'hari')
                ->map(fn ($shiftId) => (int) $shiftId)
                ->all();
        }

        $shiftList = Shift::where('aktif', 1)->orderBy('jam_masuk')->get()
            ->map(fn ($s) => [
                'id' => (int) $s->id,
                'kategori' => $s->kategori,
                'jam_masuk' => Carbon::parse($s->jam_masuk)->format('H:i'),
                'jam_pulang' => Carbon::parse($s->jam_pulang)->format('H:i'),
            ])
            ->values();

        $semuaPegawai = User::select('users.id', 'users.nama_lengkap',
                'uk.nama AS unit_nama', 'su.nama AS sub_unit_nama')
            ->leftJoin('unit_kerja as uk', 'uk.id', '=', 'users.unit_kerja_id')
            ->leftJoin('sub_unit as su', 'su.id', '=', 'users.sub_unit_id')
            ->where('role', '!=', 'admin')
            ->where('status', 'aktif')
            ->orderBy('nama_lengkap')
            ->get()
            ->map(fn ($p) => [
                'id' => (int) $p->id,
                'nama_lengkap' => $p->nama_lengkap,
                'unit_nama' => $p->unit_nama,
                'sub_unit_nama' => $p->sub_unit_nama,
            ])
            ->values();

        $aktifUsers = User::where('role', '!=', 'admin')
            ->where('status', 'aktif')
            ->get(['id', 'sub_unit_id']);

        $petaEfektif = app(\App\Services\JadwalEfektifService::class)
            ->petaUntukBanyakPegawai($aktifUsers, $awal, $akhir);

        $jadwalPegawai = [];
        foreach ($petaEfektif as $uid => $perTanggal) {
            if ($perTanggal !== []) {
                $jadwalPegawai[(string) $uid] = $perTanggal;
            }
        }

        $pegawaiBertugas = collect();
        if ($jadwalPegawai) {
            $pegawaiBertugas = User::select('users.id', 'users.nama_lengkap',
                    'uk.nama AS unit_nama', 'su.nama AS sub_unit_nama')
                ->leftJoin('unit_kerja as uk', 'uk.id', '=', 'users.unit_kerja_id')
                ->leftJoin('sub_unit as su', 'su.id', '=', 'users.sub_unit_id')
                ->whereIn('users.id', array_keys($jadwalPegawai))
                ->orderBy('users.nama_lengkap')
                ->get()
                ->map(fn ($p) => [
                    'id' => (int) $p->id,
                    'nama_lengkap' => $p->nama_lengkap,
                    'unit_nama' => $p->unit_nama,
                    'sub_unit_nama' => $p->sub_unit_nama,
                ])
                ->values();
        }

        return response()->json([
            'sukses' => true,
            'periode' => [
                'bulan' => $bulan,
                'tahun' => $tahun,
                'label' => (BULAN_ID[$bulan] ?? $bulan).' '.$tahun,
                'hari_dalam_bulan' => (int) cal_days_in_month(CAL_GREGORIAN, $bulan, $tahun),
            ],
            'sub_unit_dipilih' => $subUnitId ? $subUnits->firstWhere('id', $subUnitId) : null,
            'sub_units' => $subUnits,
            'shift' => $shiftList,
            'pegawai' => $pegawai,
            'jadwal' => $jadwal,
            'template_mingguan' => $templateMingguan,
            'semua_pegawai' => $semuaPegawai,
            'jadwal_pegawai' => $jadwalPegawai,
            'pegawai_bertugas' => $pegawaiBertugas,
        ]);
    }

    /**
     * Simpan jadwal shift satu sub unit untuk satu bulan — serupa admin/jadwal aksi().
     * Body: sub_unit_id, bulan, tahun, grid[user_id][YYYY-MM-DD] = shift_id.
     * Jadwal lama milih pegawai sub unit pada bulan tsb diganti total.
     */
    public function simpanUnit(Request $req): JsonResponse
    {
        if ($tolak = $this->cekWewenangKelola($req)) {
            return $tolak;
        }

        $user = $req->get('user');

        $subUnitId = (int) $req->input('sub_unit_id');
        $bulan = (int) $req->input('bulan', now()->month);
        $tahun = (int) $req->input('tahun', now()->year);
        $grid = $req->input('grid', []);

        if (! $subUnitId) {
            return response()->json(['sukses' => false, 'pesan' => 'Parameter sub_unit_id wajib diisi.'], 422);
        }

        if ($bulan < 1 || $bulan > 12 || $tahun < 2000 || $tahun > (int) now()->year + 1) {
            return response()->json(['sukses' => false, 'pesan' => 'Parameter bulan/tahun tidak valid.'], 422);
        }

        $awal = sprintf('%04d-%02d-01', $tahun, $bulan);
        $akhir = sprintf('%04d-%02d-%02d', $tahun, $bulan,
            cal_days_in_month(CAL_GREGORIAN, $bulan, $tahun));

        $userIds = User::where('sub_unit_id', $subUnitId)
            ->where('role', '!=', 'admin')
            ->pluck('id')
            ->toArray();

        $terhapus = JadwalShift::whereIn('user_id', $userIds)
            ->where('tanggal_berlaku', '>=', $awal)
            ->where('tanggal_berlaku', '<=', $akhir)
            ->delete();

        $rows = [];
        foreach ((array) $grid as $userId => $dates) {
            foreach ((array) $dates as $tanggal => $shiftId) {
                if (! $shiftId || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $tanggal)) {
                    continue;
                }
                $rows[] = [
                    'user_id' => (int) $userId,
                    'shift_id' => (int) $shiftId,
                    'tanggal_berlaku' => $tanggal,
                    'diubah_oleh' => $user->id,
                    'created_at' => now(),
                ];
            }
        }

        if ($rows) {
            JadwalShift::insert($rows);
        }

        $subUnitNama = SubUnit::find($subUnitId)?->nama ?? '#'.$subUnitId;
        catat_aktivitas('Atur Jadwal Shift (Mobile)', $user->nama_lengkap
            . " · Sub Unit $subUnitNama bulan ".BULAN_ID[$bulan]."/$tahun · ".count($rows).' entri');

        return response()->json([
            'sukses' => true,
            'pesan' => 'Jadwal shift '.$subUnitNama.' berhasil disimpan ('.count($rows).' entri).',
            'sub_unit_id' => $subUnitId,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'terhapus' => $terhapus,
            'disimpan' => count($rows),
        ]);
    }

    public function simpanTemplateMingguan(Request $req): JsonResponse
    {
        $user = $req->get('user');
        if (! $user || $user->role !== 'admin') {
            return response()->json([
                'sukses' => false,
                'pesan' => 'Hanya admin yang dapat mengubah template jadwal mingguan.',
            ], 403);
        }

        $data = $req->validate([
            'sub_unit_id' => ['required', 'integer', 'exists:sub_unit,id'],
            'jadwal' => ['nullable', 'array'],
            'jadwal.*' => ['nullable', 'integer', 'exists:shift,id'],
        ]);

        $jadwal = collect($data['jadwal'] ?? [])
            ->filter(fn ($shiftId) => $shiftId !== null && $shiftId !== '')
            ->map(fn ($shiftId, $hari) => [
                'hari' => (int) $hari,
                'shift_id' => (int) $shiftId,
            ])
            ->values();

        if ($jadwal->isEmpty()) {
            throw ValidationException::withMessages([
                'jadwal' => 'Pilih minimal satu hari kerja dan shift untuk template mingguan.',
            ]);
        }

        if ($jadwal->contains(fn ($baris) => $baris['hari'] < 1 || $baris['hari'] > 7)
            || Shift::whereIn('id', $jadwal->pluck('shift_id'))
                ->where('aktif', false)
                ->exists()) {
            throw ValidationException::withMessages([
                'jadwal' => 'Pilih hari dan shift yang aktif untuk template mingguan.',
            ]);
        }

        $subUnitId = (int) $data['sub_unit_id'];
        DB::transaction(function () use ($subUnitId, $jadwal) {
            JadwalTemplateMingguan::where('sub_unit_id', $subUnitId)->delete();
            foreach ($jadwal as $baris) {
                JadwalTemplateMingguan::create([
                    'sub_unit_id' => $subUnitId,
                    'hari' => $baris['hari'],
                    'shift_id' => $baris['shift_id'],
                ]);
            }
        });

        $nama = SubUnit::find($subUnitId)?->nama ?? '#'.$subUnitId;
        catat_aktivitas('Atur Template Jadwal Mingguan (Mobile)',
            $user->nama_lengkap." · Sub Unit $nama", (int) $user->id);

        return response()->json([
            'sukses' => true,
            'pesan' => "Template jadwal mingguan untuk $nama berhasil disimpan.",
            'sub_unit_id' => $subUnitId,
            'template_mingguan' => $jadwal->keyBy('hari')->map(fn ($baris) => $baris['shift_id']),
        ]);
    }

    /**
     * Simpan jadwal bulanan untuk banyak pegawai terpilih sekaligus —
     * serupa admin/jadwal aksiPegawai(). Body: bulan, tahun, users[], grid.
     */
    public function simpanPegawai(Request $req): JsonResponse
    {
        if ($tolak = $this->cekWewenangKelola($req)) {
            return $tolak;
        }

        $user = $req->get('user');

        $bulan = (int) $req->input('bulan', now()->month);
        $tahun = (int) $req->input('tahun', now()->year);
        $pilih = array_map('intval', (array) $req->input('users', []));
        $grid = $req->input('grid', []);

        if ($bulan < 1 || $bulan > 12 || $tahun < 2000 || $tahun > (int) now()->year + 1) {
            return response()->json(['sukses' => false, 'pesan' => 'Parameter bulan/tahun tidak valid.'], 422);
        }

        $userIds = User::whereIn('id', $pilih)
            ->where('role', '!=', 'admin')
            ->pluck('id')
            ->all();

        if (empty($userIds)) {
            return response()->json(['sukses' => false, 'pesan' => 'Tambahkan minimal satu pegawai.'], 422);
        }

        $awal = sprintf('%04d-%02d-01', $tahun, $bulan);
        $akhir = sprintf('%04d-%02d-%02d', $tahun, $bulan,
            cal_days_in_month(CAL_GREGORIAN, $bulan, $tahun));

        $rows = [];
        foreach ((array) $grid as $userId => $dates) {
            if (! in_array((int) $userId, $userIds, true)) {
                continue;
            }
            foreach ((array) $dates as $tanggal => $shiftId) {
                if (! $shiftId || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $tanggal)) {
                    continue;
                }
                $rows[] = [
                    'user_id' => (int) $userId,
                    'shift_id' => (int) $shiftId,
                    'tanggal_berlaku' => $tanggal,
                    'diubah_oleh' => $user->id,
                    'created_at' => now(),
                ];
            }
        }

        JadwalShift::whereIn('user_id', $userIds)
            ->where('tanggal_berlaku', '>=', $awal)
            ->where('tanggal_berlaku', '<=', $akhir)
            ->delete();

        if ($rows) {
            foreach (array_chunk($rows, 500) as $potongan) {
                JadwalShift::insert($potongan);
            }
        }

        catat_aktivitas('Atur Jadwal Shift Pegawai (Mobile)', $user->nama_lengkap
            . ' · '.count($userIds).' pegawai · '.count($rows).' entri · bulan '.BULAN_ID[$bulan]."/$tahun");

        return response()->json([
            'sukses' => true,
            'pesan' => 'Jadwal '.count($userIds).' pegawai berhasil disimpan ('.count($rows).' entri).',
            'bulan' => $bulan,
            'tahun' => $tahun,
            'pegawai' => count($userIds),
            'disimpan' => count($rows),
        ]);
    }
    /**
     * Unduh template Excel import jadwal — serupa admin/jadwal/template.
     *
     * Query: bulan, tahun (opsional, default bulan ini). Mengembalikan berkas
     * .xlsx, bukan JSON.
     */
    public function template(Request $req, JadwalTemplateService $template)
    {
        if ($tolak = $this->cekWewenangKelola($req)) {
            return $tolak;
        }

        [$bulan, $tahun] = $this->periodeImport($req);
        $user = $req->get('user');

        $pegawai = null;
        if ($user->role !== 'admin') {
            $bawahanIds = collect(app(AtasanLangsungService::class)->daftarBawahan($user))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->values()
                ->all();

            if ($bawahanIds !== []) {
                $pegawai = User::whereIn('id', $bawahanIds)
                    ->where('role', '!=', 'admin')
                    ->where('status', 'aktif')
                    ->orderBy('nama_lengkap')
                    ->get(['id', 'nip', 'email', 'nama_lengkap']);
            }
        }

        return response()
            ->download($template->buat($bulan, $tahun, $pegawai), $template->namaBerkas($bulan, $tahun))
            ->deleteFileAfterSend(true);
    }

    /**
     * Import jadwal shift dari Excel — serupa admin/jadwal/import.
     *
     * Multipart: file (xlsx/xls/csv), bulan, tahun. Format grid:
     * NIP | Email | Nama Lengkap | 01 | 02 | ... . Satu baris = satu pegawai,
     * jadwal bulan tujuan untuk pegawai tersebut diganti penuh oleh isi file.
     * Sel kosong tidak membuat override, sehingga template mingguan tetap berlaku.
     */
    public function impor(Request $req, JadwalImportService $import): JsonResponse
    {
        if ($tolak = $this->cekWewenangKelola($req)) {
            return $tolak;
        }

        $user = $req->get('user');

        $req->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv'],
        ]);

        [$bulan, $tahun] = $this->periodeImport($req);

        $hasil = $import->impor($req->file('file')->getRealPath(), $bulan, $tahun, (int) $user->id);

        $pesan = $hasil['sukses'] > 0
            ? $hasil['sukses'].' pegawai berhasil diimpor ('.$hasil['entri'].' entri jadwal).'
            : 'Tidak ada jadwal yang diimpor.';
        if ($hasil['galat']) {
            $pesan .= ' '.count($hasil['galat']).' catatan.';
        }

        catat_aktivitas('Import Jadwal Shift (Mobile)', $user->nama_lengkap
            . ' · bulan '.BULAN_ID[$bulan]."/$tahun"
            .' · '.$hasil['sukses'].' pegawai · '.$hasil['entri'].' entri'
            .($hasil['galat'] ? ' · '.count($hasil['galat']).' catatan' : ''), (int) $user->id);

        return response()->json([
            'sukses' => $hasil['sukses'] > 0,
            'pesan' => $pesan,
            'bulan' => $bulan,
            'tahun' => $tahun,
            'pegawai' => $hasil['sukses'],
            'entri' => $hasil['entri'],
            'galat' => $hasil['galat'],
        ]);
    }

    /**
     * Periode import dari request, dibatasi +-3 tahun seperti halaman admin.
     *
     * @return array{0: int, 1: int}
     */
    private function periodeImport(Request $req): array
    {
        $bulan = (int) ($req->input('bulan') ?: now()->month);
        $tahun = (int) ($req->input('tahun') ?: now()->year);

        if ($bulan < 1 || $bulan > 12) {
            $bulan = (int) now()->month;
        }
        if ($tahun < now()->year - 3 || $tahun > now()->year + 3) {
            $tahun = (int) now()->year;
        }

        return [$bulan, $tahun];
    }
}
