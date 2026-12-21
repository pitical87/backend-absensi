<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Perhitungan peringkat Pegawai Teladan bulanan.
 *
 * Syarat wajib:
 * - Pegawai wajib mengisi logbook harian (minimal 1 hari berlogbook pada hari hadir;
 *   pegawai yang tidak mengisi logbook sama sekali otomatis tersingkir).
 *
 * Aturan peringkat:
 * 1. Rata-rata bintang harian tertinggi (dibatasi maksimal 5.0 bintang/hari).
 * 2. Jika rata-rata bintang sama, diurutkan dari jumlah ketepatan waktu masuk terbanyak.
 * 3. Jika masih sama, diurutkan dari total jam kerja terbanyak di kantor
 *    (SUM absensi.total_menit_kerja).
 * 4. Jika masih sama, diurutkan dari kelengkapan logbook harian (minimal 1 logbook
 *    per hari hadir: yang terisi setiap hari menang, lalu jumlah hari berlogbook terbanyak).
 */
class PegawaiTeladanService
{
    public function peringkat(int $tahun, int $bulan, ?int $unitId = null, ?int $limit = null): Collection
    {
        $awal = sprintf('%04d-%02d-01', $tahun, $bulan);
        $akhir = sprintf(
            '%04d-%02d-%02d',
            $tahun,
            $bulan,
            Carbon::createFromDate($tahun, $bulan, 1)->daysInMonth
        );

        // Gunakan total_bintang harian (fallback bintang_masuk bila sesi hari ini belum pulang),
        // dan pastikan nilainya tidak pernah melebihi batas maksimum 5 bintang.
        $bintangHarian = 'CASE '
            .'WHEN COALESCE(k.total_bintang, k.bintang_masuk, 0) > 5 THEN 5 '
            .'WHEN COALESCE(k.total_bintang, k.bintang_masuk, 0) < 0 THEN 0 '
            .'ELSE COALESCE(k.total_bintang, k.bintang_masuk, 0) END';

        $rataBintangBulat = "ROUND(COALESCE(AVG({$bintangHarian}), 0), 2)";
        $tepatWaktuMasuk = 'SUM(CASE WHEN COALESCE(k.menit_telat, 0) = 0 AND COALESCE(k.bintang_masuk, 5) >= 4 THEN 1 ELSE 0 END)';
        $totalMenitKerja = 'COALESCE(SUM(COALESCE(a.total_menit_kerja, 0)), 0)';
        $hariLogbook = 'SUM(CASE WHEN lb.tgl IS NOT NULL THEN 1 ELSE 0 END)';
        $logbookLengkap = "CASE WHEN {$hariLogbook} >= COUNT(*) AND COUNT(*) > 0 THEN 1 ELSE 0 END";

        // Deduplikasi 1 baris per (user_id, tanggal) agar menulis banyak logbook di 1 hari
        // tetap dihitung sebagai 1 hari berlogbook dan tidak menggandakan agregasi absensi.
        $subLogbook = DB::table('logbooks')
            ->selectRaw('user_id, DATE(tanggal) AS tgl')
            ->whereNotNull('user_id')
            ->whereBetween('tanggal', [$awal, $akhir.' 23:59:59'])
            ->groupBy('user_id', DB::raw('DATE(tanggal)'));

        $query = DB::table('keterlambatan as k')
            ->join('absensi as a', 'a.id', '=', 'k.absensi_id')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('unit_kerja as uk', 'uk.id', '=', 'u.unit_kerja_id')
            ->leftJoin('sub_unit as su', 'su.id', '=', 'u.sub_unit_id')
            ->leftJoinSub($subLogbook, 'lb', function ($join) {
                $join->on('lb.user_id', '=', 'a.user_id')
                    ->whereRaw('lb.tgl = DATE(a.tanggal)');
            })
            ->whereBetween('a.tanggal', [$awal, $akhir])
            ->where('u.role', '!=', 'admin')
            ->whereRaw('COALESCE(k.total_bintang, k.bintang_masuk) IS NOT NULL')
            ->when($unitId, fn ($q) => $q->where('u.unit_kerja_id', $unitId))
            ->groupBy('u.id', 'u.nama_lengkap', 'uk.nama', 'su.nama')
            ->havingRaw("{$hariLogbook} > 0")
            ->orderByDesc(DB::raw($rataBintangBulat))
            ->orderByDesc(DB::raw($tepatWaktuMasuk))
            ->orderByDesc(DB::raw($totalMenitKerja))
            ->orderByDesc(DB::raw($logbookLengkap))
            ->orderByDesc(DB::raw($hariLogbook))
            ->orderBy('u.nama_lengkap');

        if ($limit !== null) {
            $query->limit($limit);
        }

        return $query->get([
            'u.id',
            'u.id AS pegawai_id',
            'u.nama_lengkap',
            'uk.nama AS unit_nama',
            'su.nama AS sub_nama',
            DB::raw('COALESCE(su.nama, uk.nama) AS unit'),
            DB::raw('COUNT(*) AS hari_tercatat'),
            DB::raw("ROUND(COALESCE(SUM({$bintangHarian}), 0), 1) AS total_bintang"),
            DB::raw("{$rataBintangBulat} AS rata_bintang"),
            DB::raw("{$tepatWaktuMasuk} AS tepat_waktu_masuk"),
            DB::raw("{$totalMenitKerja} AS total_menit_kerja"),
            DB::raw("ROUND({$totalMenitKerja} / 60.0, 1) AS total_jam_kerja"),
            DB::raw("{$hariLogbook} AS hari_logbook"),
            DB::raw("{$logbookLengkap} AS logbook_lengkap"),
            DB::raw('SUM(CASE WHEN k.menit_telat > 0 THEN 1 ELSE 0 END) AS jumlah_telat'),
            DB::raw('COALESCE(SUM(k.menit_telat), 0) AS total_menit_telat'),
            DB::raw('SUM(CASE WHEN k.menit_awal_pulang > 0 THEN 1 ELSE 0 END) AS jumlah_pulang_awal'),
            DB::raw('SUM(CASE WHEN k.bintang_masuk = 5 OR k.bintang_pulang = 5 THEN 1 ELSE 0 END) AS hari_bintang_lima'),
        ]);
    }
}
