<?php

namespace App\Services;

use App\Models\HariLibur;
use App\Models\Izin;
use App\Models\Shift;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Perhitungan peringkat Pegawai Teladan bulanan berbasis 2 Pilar (Skala 0 – 100).
 *
 * Syarat wajib:
 * - L >= 1 (pegawai wajib memiliki minimal 1 hari hadir yang terisi logbook;
 *   jika L = 0 otomatis gugur).
 *
 * Pembagi hari kerja efektif sesuai jadwal:
 * - D = max(H, J)
 *
 * Pilar Ketepatan (maks. 50 poin):
 * - B_jadwal  = min(5, SUM(bintang_harian) / D)
 * - Ketepatan = (B_jadwal / 5) * 50 = 10 * B_jadwal
 *
 * Pilar Kinerja (maks. 50 poin):
 * - S_logbook   = (L / D) * 25
 * - S_jam_kerja = min(1, M_efektif / M_target) * 25
 * - Kinerja     = S_logbook + S_jam_kerja
 *
 * Skor Total = round(Ketepatan + Kinerja, 2)  (0.00 – 100.00)
 *
 * Tie-breaker bila Skor Total sama:
 * 1. M_efektif terbesar (jam kerja berlogbook paling lama)
 * 2. T terbesar (jumlah hari masuk tepat waktu terbanyak)
 * 3. B_jadwal terbesar
 * 4. nama_lengkap ASC
 */
class PegawaiTeladanService
{
    public function __construct(
        private readonly JadwalEfektifService $jadwalEfektifService
    ) {}

    public function peringkat(int $tahun, int $bulan, ?int $unitId = null, ?int $limit = null): Collection
    {
        $hariDalamBulan = (int) Carbon::createFromDate($tahun, $bulan, 1)->daysInMonth;
        $awal = sprintf('%04d-%02d-01', $tahun, $bulan);
        $akhirBulan = sprintf('%04d-%02d-%02d', $tahun, $bulan, $hariDalamBulan);

        $sekarang = Carbon::now();
        if ($tahun > $sekarang->year || ($tahun === $sekarang->year && $bulan > $sekarang->month)) {
            $akhirJadwal = null;
        } elseif ($tahun === $sekarang->year && $bulan === $sekarang->month) {
            $akhirJadwal = $sekarang->toDateString();
        } else {
            $akhirJadwal = $akhirBulan;
        }

        // Gunakan total_bintang harian (fallback bintang_masuk bila sesi hari ini belum pulang),
        // dan pastikan nilainya tidak pernah melebihi batas maksimum 5 bintang.
        $bintangHarian = 'CASE '
            .'WHEN COALESCE(k.total_bintang, k.bintang_masuk, 0) > 5 THEN 5 '
            .'WHEN COALESCE(k.total_bintang, k.bintang_masuk, 0) < 0 THEN 0 '
            .'ELSE COALESCE(k.total_bintang, k.bintang_masuk, 0) END';

        $tepatWaktuMasuk = 'SUM(CASE WHEN COALESCE(k.menit_telat, 0) = 0 AND COALESCE(k.bintang_masuk, 5) >= 4 THEN 1 ELSE 0 END)';
        $totalMenitKerja = 'COALESCE(SUM(COALESCE(a.total_menit_kerja, 0)), 0)';
        $menitKerjaEfektif = 'COALESCE(SUM(CASE WHEN lb.tgl IS NOT NULL THEN COALESCE(a.total_menit_kerja, 0) ELSE 0 END), 0)';
        $hariLogbook = 'SUM(CASE WHEN lb.tgl IS NOT NULL THEN 1 ELSE 0 END)';

        // Deduplikasi 1 baris per (user_id, tanggal) agar menulis banyak logbook di 1 hari
        // tetap dihitung sebagai 1 hari berlogbook dan tidak menggandakan agregasi absensi.
        $subLogbook = DB::table('logbooks')
            ->selectRaw('user_id, DATE(tanggal) AS tgl')
            ->whereNotNull('user_id')
            ->whereBetween('tanggal', [$awal, $akhirBulan.' 23:59:59'])
            ->groupBy('user_id', DB::raw('DATE(tanggal)'));

        $rows = DB::table('keterlambatan as k')
            ->join('absensi as a', 'a.id', '=', 'k.absensi_id')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('unit_kerja as uk', 'uk.id', '=', 'u.unit_kerja_id')
            ->leftJoin('sub_unit as su', 'su.id', '=', 'u.sub_unit_id')
            ->leftJoinSub($subLogbook, 'lb', function ($join) {
                $join->on('lb.user_id', '=', 'a.user_id')
                    ->whereRaw('lb.tgl = DATE(a.tanggal)');
            })
            ->whereBetween('a.tanggal', [$awal, $akhirBulan])
            ->where('u.role', '!=', 'admin')
            ->whereRaw('COALESCE(k.total_bintang, k.bintang_masuk) IS NOT NULL')
            ->when($unitId, fn ($q) => $q->where('u.unit_kerja_id', $unitId))
            ->groupBy('u.id', 'u.nama_lengkap', 'u.sub_unit_id', 'uk.nama', 'su.nama')
            ->havingRaw("{$hariLogbook} > 0")
            ->get([
                'u.id',
                'u.id AS pegawai_id',
                'u.nama_lengkap',
                'u.sub_unit_id',
                'uk.nama AS unit_nama',
                'su.nama AS sub_nama',
                DB::raw('COALESCE(su.nama, uk.nama) AS unit'),
                DB::raw('COUNT(*) AS hari_tercatat'),
                DB::raw("ROUND(COALESCE(SUM({$bintangHarian}), 0), 2) AS total_bintang"),
                DB::raw("ROUND(COALESCE(AVG({$bintangHarian}), 0), 2) AS rata_bintang_hadir"),
                DB::raw("{$tepatWaktuMasuk} AS tepat_waktu_masuk"),
                DB::raw("{$totalMenitKerja} AS total_menit_kerja"),
                DB::raw("{$menitKerjaEfektif} AS menit_kerja_efektif"),
                DB::raw("{$hariLogbook} AS hari_logbook"),
                DB::raw('SUM(CASE WHEN k.menit_telat > 0 THEN 1 ELSE 0 END) AS jumlah_telat'),
                DB::raw('COALESCE(SUM(k.menit_telat), 0) AS total_menit_telat'),
                DB::raw('SUM(CASE WHEN k.menit_awal_pulang > 0 THEN 1 ELSE 0 END) AS jumlah_pulang_awal'),
                DB::raw('SUM(CASE WHEN k.bintang_masuk = 5 OR k.bintang_pulang = 5 THEN 1 ELSE 0 END) AS hari_bintang_lima'),
            ]);

        if ($rows->isEmpty()) {
            return collect();
        }

        // Ambil peta jadwal efektif, hari libur, izin/cuti/sakit disetujui, dan durasi shift secara batch.
        $petaJadwal = [];
        $liburMap = [];
        $izinNonHadirMap = [];
        $durasiShiftMenit = [];

        if ($akhirJadwal !== null) {
            pastikan_libur_tetap($tahun);

            $userIds = $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
            $userModels = $rows->map(function ($r) {
                $u = new User;
                $u->id = (int) $r->id;
                $u->sub_unit_id = $r->sub_unit_id !== null ? (int) $r->sub_unit_id : null;

                return $u;
            });

            $petaJadwal = $this->jadwalEfektifService->petaUntukBanyakPegawai($userModels, $awal, $akhirJadwal);

            foreach (HariLibur::whereBetween('tanggal', [$awal, $akhirJadwal])->pluck('tanggal') as $tglLibur) {
                $liburMap[Carbon::parse($tglLibur)->toDateString()] = true;
            }

            $izinRows = Izin::whereIn('user_id', $userIds)
                ->where('status', 'Disetujui')
                ->whereIn('jenis', ['Izin', 'Sakit', 'Cuti'])
                ->where('tanggal_mulai', '<=', $akhirJadwal)
                ->where('tanggal_selesai', '>=', $awal)
                ->get(['user_id', 'tanggal_mulai', 'tanggal_selesai']);

            $tsAwal = strtotime($awal);
            $tsAkhir = strtotime($akhirJadwal);
            foreach ($izinRows as $iz) {
                $mulai = max($iz->tanggal_mulai->timestamp, $tsAwal);
                $selesai = min($iz->tanggal_selesai->timestamp, $tsAkhir);
                for ($d = $mulai; $d <= $selesai; $d += 86400) {
                    $izinNonHadirMap[(int) $iz->user_id][date('Y-m-d', $d)] = true;
                }
            }

            $shiftIds = [];
            foreach ($petaJadwal as $jadwalUser) {
                foreach ($jadwalUser as $shiftId) {
                    $shiftIds[(int) $shiftId] = true;
                }
            }

            if ($shiftIds !== []) {
                $shifts = Shift::whereIn('id', array_keys($shiftIds))->get(['id', 'jam_masuk', 'jam_pulang', 'lintas_hari']);
                foreach ($shifts as $s) {
                    $durasiShiftMenit[(int) $s->id] = $this->hitungDurasiShiftMenit($s);
                }
            }
        }

        $hasil = $rows->map(function ($r) use ($petaJadwal, $liburMap, $izinNonHadirMap, $durasiShiftMenit) {
            $uid = (int) $r->id;
            $hariHadir = (int) $r->hari_tercatat;
            $totalBintang = (float) $r->total_bintang;
            $hariLogbook = (int) $r->hari_logbook;
            $menitEfektif = (int) $r->menit_kerja_efektif;
            $totalMenitKerja = (int) $r->total_menit_kerja;

            $hariJadwal = 0;
            $targetMenitJadwal = 0;
            foreach ($petaJadwal[$uid] ?? [] as $tgl => $shiftId) {
                if (isset($liburMap[$tgl]) || isset($izinNonHadirMap[$uid][$tgl])) {
                    continue;
                }
                $hariJadwal++;
                $targetMenitJadwal += $durasiShiftMenit[(int) $shiftId] ?? 480;
            }

            // Pembagi hari sesuai jadwal: D = max(H, J)
            $pembagiHari = max($hariHadir, $hariJadwal);
            $targetMenit = $hariJadwal > 0 && $targetMenitJadwal > 0
                ? $targetMenitJadwal
                : ($pembagiHari * 480);

            // Pilar Ketepatan (maks. 50): B_jadwal = min(5, SUM(b_i) / D), Ketepatan = 10 * B_jadwal
            $rataBintangJadwal = $pembagiHari > 0
                ? min(5.0, $totalBintang / $pembagiHari)
                : 0.0;
            $skorKetepatan = round($rataBintangJadwal * 10.0, 2);

            // Pilar Kinerja (maks. 50): Logbook (L/D * 25) + Jam Kerja Berlogbook (min(1, M_efektif/M_target) * 25)
            $skorLogbook = $pembagiHari > 0
                ? min(1.0, $hariLogbook / $pembagiHari) * 25.0
                : 0.0;
            $skorJamKerja = $targetMenit > 0
                ? min(1.0, $menitEfektif / $targetMenit) * 25.0
                : 0.0;
            $skorKinerja = round($skorLogbook + $skorJamKerja, 2);

            $skorTotal = round(min(100.0, $skorKetepatan + $skorKinerja), 2);

            $r->hari_jadwal = $hariJadwal;
            $r->hari_pembagi = $pembagiHari;
            $r->total_bintang = round($totalBintang, 1);
            $r->rata_bintang = round($rataBintangJadwal, 2);
            $r->rata_bintang_hadir = round((float) $r->rata_bintang_hadir, 2);
            $r->total_menit_kerja = $totalMenitKerja;
            $r->total_jam_kerja = round($totalMenitKerja / 60, 1);
            $r->menit_kerja_efektif = $menitEfektif;
            $r->jam_kerja_efektif = round($menitEfektif / 60, 1);
            $r->target_menit_jadwal = $targetMenit;
            $r->target_jam_jadwal = round($targetMenit / 60, 1);
            $r->hari_logbook = $hariLogbook;
            $r->logbook_lengkap = ($pembagiHari > 0 && $hariLogbook >= $pembagiHari) ? 1 : 0;
            $r->skor_ketepatan = $skorKetepatan;
            $r->skor_logbook = round($skorLogbook, 2);
            $r->skor_jam_kerja = round($skorJamKerja, 2);
            $r->skor_kinerja = $skorKinerja;
            $r->skor_total = $skorTotal;

            return $r;
        })
            ->sort(function ($a, $b) {
                if ($a->skor_total !== $b->skor_total) {
                    return $b->skor_total <=> $a->skor_total;
                }
                if ($a->menit_kerja_efektif !== $b->menit_kerja_efektif) {
                    return $b->menit_kerja_efektif <=> $a->menit_kerja_efektif;
                }
                if ((int) $a->tepat_waktu_masuk !== (int) $b->tepat_waktu_masuk) {
                    return (int) $b->tepat_waktu_masuk <=> (int) $a->tepat_waktu_masuk;
                }
                if ($a->rata_bintang !== $b->rata_bintang) {
                    return $b->rata_bintang <=> $a->rata_bintang;
                }

                return strcmp((string) $a->nama_lengkap, (string) $b->nama_lengkap);
            })
            ->values();

        return $limit !== null ? $hasil->take($limit)->values() : $hasil;
    }

    private function hitungDurasiShiftMenit(Shift $shift): int
    {
        $masuk = $shift->jam_masuk ? Carbon::parse($shift->jam_masuk)->format('H:i:s') : null;
        $pulang = $shift->jam_pulang ? Carbon::parse($shift->jam_pulang)->format('H:i:s') : null;
        if (! $masuk || ! $pulang) {
            return 480;
        }

        [$mH, $mM] = array_map('intval', explode(':', $masuk));
        [$pH, $pM] = array_map('intval', explode(':', $pulang));
        $menit = ($pH * 60 + $pM) - ($mH * 60 + $mM);
        if ($menit <= 0 || $shift->lintas_hari) {
            if ($menit <= 0) {
                $menit += 24 * 60;
            }
        }

        return $menit > 0 ? $menit : 480;
    }
}
