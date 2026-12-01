<?php

namespace App\Services;

use App\Models\Absensi;
use App\Models\AtasanLangsung;
use App\Models\Izin;
use App\Models\LogLokasi;
use App\Models\User;
use DateTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\JsonResponse;

class AbsenService
{
    public function absenDatang(
        array $u,
        float $lat,
        float $lng,
        ?float $akurasi,
        DateTime $now,
        ?string $foto,
        bool $flagAnomali,
        array $alasanAnomali,
        bool $anomaliBerat = false
    ): JsonResponse {
        [$galat, $jarak] = $this->validasiKoordinat((int) $u['id'], 'datang', $lat, $lng, $akurasi, $now);
        if ($galat) {
            return $galat;
        }

        $isDokter = is_profesi_dokter($u['profesi_nama'] ?? null);

        $jadwalMasuk = null;
        $selisih = null;
        if ($u['shift_id'] && ! empty($u['shift_jam_masuk'])) {
            [$jadwalMasuk, $selisih] = $this->jadwalMasukPegawai($u, $now);

            if (! $isDokter) {
                $batasAwal = max(0, (int) pengaturan('batas_awal_absen_menit', 60));
                $lebihAwal = (int) ceil(-$selisih);
                if ($lebihAwal > $batasAwal) {
                    $this->catatLog((int) $u['id'], null, 'datang', $lat, $lng, $akurasi, $jarak, $now, true);

                    return response()->json([
                        'sukses' => false,
                        'pesan' => 'Absensi ditolak. Absen datang Anda belum sesuai jadwal shift, silakan tunggu hingga jam masuk atau ajukan pergantian jadwal.',
                        'keterangan' => 'Jam masuk Anda '.jam_singkat($u['shift_jam_masuk'])
                                      .', Anda datang pukul '.$now->format('H.i')
                                      .' ('.menit_ke_teks($lebihAwal).' lebih awal). '
                                      .($batasAwal > 0
                                          ? 'Absen hanya dapat dilakukan paling cepat '.menit_ke_teks($batasAwal)
                                            .' sebelum jam masuk.'
                                          : 'Absen hanya dapat dilakukan tepat pada jam masuk.'),
                    ]);
                }
            }
        }

        if (! $isDokter && ! $u['shift_id']) {
            $namaAtasan = '';
            try {
                $atasan = AtasanLangsung::where('user_id', $u['id'])
                    ->join('users as au', 'au.id', '=', 'atasan_langsung.atasan_id')
                    ->orderBy('atasan_langsung.id')
                    ->pluck('au.nama_lengkap')
                    ->first();
                if ($atasan) {
                    $namaAtasan = ' ('.$atasan.')';
                }
            } catch (\Throwable) {
                $namaAtasan = '';
            }

            return response()->json(['sukses' => false,
                'pesan' => 'Shift kerja Anda belum diatur. Silakan menghubungi atasan langsung Anda'.$namaAtasan.' untuk mengatur jadwal shift Anda.']);
        }

        $izin = Izin::where('user_id', $u['id'])->where('status', 'Disetujui')
            ->where('jenis', '!=', 'Dinas Luar')
            ->whereDate('tanggal_mulai', '<=', $now->format('Y-m-d'))
            ->whereDate('tanggal_selesai', '>=', $now->format('Y-m-d'))
            ->first();
        if ($izin) {
            return response()->json(['sukses' => false,
                'pesan' => 'Anda tercatat '.$izin->jenis.' hari ini ('
                         .tgl_id($izin->tanggal_mulai, false).' s.d. '
                         .tgl_id($izin->tanggal_selesai, false)
                         .'). Bila tetap masuk kerja, hubungi atasan langsung untuk membatalkan izin tersebut.']);
        }

        if ($isDokter) {
            $tanggalShift = $now->format('Y-m-d');
        } else {
            $jadwalMasuk ??= $this->jadwalMasukPegawai($u, $now)[0];
            $tanggalShift = $jadwalMasuk->format('Y-m-d');
        }

        return DB::transaction(function () use (
            $u,
            $lat,
            $lng,
            $akurasi,
            $jarak,
            $now,
            $foto,
            $flagAnomali,
            $alasanAnomali,
            $anomaliBerat,
            $isDokter,
            $tanggalShift,
            $jadwalMasuk,
            $selisih
        ) {
            // Kunci baris user untuk mencegah race condition saat double-tap / retry
            User::where('id', $u['id'])->lockForUpdate()->first();

            // Cek absensi hari ini SEBELUM melakukan auto-close agar double-tap/retry
            // tidak pernah menutup absensi yang baru dibuat hari ini.
            if (! $isDokter) {
                $sudah = Absensi::where('user_id', $u['id'])
                    ->whereDate('tanggal', $tanggalShift)
                    ->exists();
                if ($sudah) {
                    return response()->json([
                        'sukses' => false,
                        'pesan' => 'Anda sudah melakukan absen datang untuk tanggal ini.',
                    ]);
                }
            } else {
                $sesiAktifHariIni = Absensi::where('user_id', $u['id'])
                    ->whereDate('tanggal', $tanggalShift)
                    ->whereNull('waktu_pulang')
                    ->exists();
                if ($sesiAktifHariIni) {
                    return response()->json([
                        'sukses' => false,
                        'pesan' => 'Anda masih memiliki sesi absensi aktif hari ini. Silakan absen pulang terlebih dahulu.',
                    ]);
                }
            }

            // Hanya tutup otomatis absensi yang belum pulang dari TANGGAL SEBELUMNYA (< $tanggalShift)
            $pesanAutoClose = null;
            $belumPulangLama = Absensi::where('user_id', $u['id'])
                ->whereDate('tanggal', '<', $tanggalShift)
                ->whereNull('waktu_pulang')
                ->orderBy('tanggal')
                ->get();
            foreach ($belumPulangLama as $recLama) {
                $this->tutupOtomatisAbsensi($recLama, $u, $now);
                $pesanAutoClose = 'Anda belum absen pulang pada '.tgl_id($recLama->tanggal, false)
                    .', sehingga dicatat otomatis mengikuti jadwal shift dan mendapat bintang 1.';
            }

            if ($isDokter) {
                $status = null;
                $menit = 0;
                $jenis = 'sukses';
                $pesan = 'Terima kasih sudah hadir hari ini';
                $bintangMasuk = $selisih !== null
                    ? app(BintangService::class)->bintangMasuk((int) ceil($selisih))
                    : 1;
                $sesi = (Absensi::where('user_id', $u['id'])
                    ->whereDate('tanggal', $tanggalShift)->max('sesi') ?? 0) + 1;
            } else {
                $toleransi = (int) pengaturan('toleransi_menit', 5);
                $jadwalMasuk ??= $this->jadwalMasukPegawai($u, $now)[0];
                $selisih ??= ($now->getTimestamp() - $jadwalMasuk->getTimestamp()) / 60;

                if ($selisih <= $toleransi) {
                    $status = 'Tepat Waktu';
                    $menit = 0;
                    $jenis = 'sukses';
                    $pesan = 'Terima kasih sudah datang Tepat Waktu';
                } else {
                    $status = 'Terlambat';
                    $menit = (int) ceil($selisih);
                    $jenis = 'telat';
                    $pesan = 'Anda terlambat datang sebanyak '.$menit.' menit';
                }

                $bintang = app(BintangService::class);
                $bintangMasuk = $bintang->bintangMasuk((int) ceil($selisih));
            }

            $absensiId = Absensi::insertGetId([
                'user_id' => $u['id'],
                'sesi' => $isDokter ? $sesi : 1,
                'tanggal' => $tanggalShift,
                'waktu_masuk' => $now->format('Y-m-d H:i:s'),
                'lat_masuk' => round($lat, 7),
                'lng_masuk' => round($lng, 7),
                'foto_masuk' => $foto,
                'status_masuk' => $status,
                'menit_terlambat' => $menit,
                'bintang_masuk' => $bintangMasuk,
                'bintang_harian' => $bintangMasuk,
                'flag_anomali' => $flagAnomali ? 1 : 0,
                'catatan_anomali' => AnomaliService::formatCatatan(null, $alasanAnomali, $anomaliBerat),
            ]);
            $this->catatLog($u['id'], $absensiId, 'datang', $lat, $lng, $akurasi, $jarak, $now);
            $ket = $isDokter ? null : app(KeterlambatanService::class)->catatDatang($absensiId, (int) ceil($selisih));

            if ($flagAnomali) {
                $this->notifikasiAnomaliLokasi((int) $u['id'], 'datang', $now, $anomaliBerat, $alasanAnomali);
            }

            return response()->json([
                'sukses' => true,
                'jenis' => $jenis,
                'pesan' => $pesanAutoClose
                    ? $pesan.' '.$pesanAutoClose
                    : $pesan,
                'keterangan' => 'Absen datang tercatat pukul '.$now->format('H.i')
                              .' · jarak '.number_format($jarak, 0, ',', '.').' m dari titik RSUD.',
                'status' => $status,
                'menit' => $menit,
                'bintang' => $bintangMasuk,
                'total_bintang' => $bintangMasuk,
                'anomali' => $flagAnomali,
                'anomali_berat' => $anomaliBerat,
                'keterlambatan' => $isDokter ? null : [
                    'menit_telat' => $ket->menit_telat,
                    'bintang_masuk' => $ket->bintang_masuk,
                    'total_bintang' => $ket->bintang_masuk,
                ],
                'jam' => $now->format('H.i'),
            ]);
        });
    }

    /**
     * Mengembalikan [waktuJadwalMasuk, selisihMenit(now - jadwal)].
     * Selisih negatif berarti datang lebih awal dari jadwal.
     * Shift lintas hari (pulang keesokan hari) yang absennya setelah tengah malam
     * digeser ke tanggal sebelumnya.
     */
    private function jadwalMasukPegawai(array $u, DateTime $now): array
    {
        $jadwal = new DateTime($now->format('Y-m-d').' '.($u['shift_jam_masuk'] ?? '00:00:00'));
        $isLintasHari = (bool) ($u['shift_lintas_hari'] ?? false);
        if (! $isLintasHari && isset($u['shift_jam_pulang'], $u['shift_jam_masuk'])) {
            $isLintasHari = ($u['shift_jam_pulang'] <= $u['shift_jam_masuk']);
        }
        if (! $isLintasHari) {
            $isLintasHari = (($u['shift_kategori'] ?? '') === 'Malam');
        }
        if ($isLintasHari && (int) $now->format('G') < 12) {
            $jadwal->modify('-1 day');
        }

        return [$jadwal, ($now->getTimestamp() - $jadwal->getTimestamp()) / 60];
    }

    private function tutupOtomatisAbsensi(Absensi $rec, array $u, DateTime $now): void
    {
        $tglRec = $rec->tanggal->format('Y-m-d');
        $userModel = User::find((int) $rec->user_id);
        $shiftRec = $userModel
            ? app(JadwalEfektifService::class)->shiftUntukTanggal($userModel, $tglRec)
            : null;

        $jamMasuk = $shiftRec?->jam_masuk?->format('H:i:s') ?? ($u['shift_jam_masuk'] ?? null);
        $jamPulang = $shiftRec?->jam_pulang?->format('H:i:s') ?? ($u['shift_jam_pulang'] ?? null);
        $isLintasHari = (bool) ($shiftRec?->lintas_hari ?? ($u['shift_lintas_hari'] ?? false));

        if ($jamPulang) {
            $waktuPulang = new DateTime($tglRec.' '.$jamPulang);
            if (! $isLintasHari && $jamMasuk !== null) {
                $isLintasHari = ($jamPulang <= $jamMasuk);
            }
            if ($isLintasHari) {
                $waktuPulang->modify('+1 day');
            }
        } else {
            $waktuPulang = (clone $rec->waktu_masuk)->modify('+8 hours');
        }

        if ($waktuPulang->getTimestamp() < $rec->waktu_masuk->getTimestamp()) {
            $waktuPulang = clone $rec->waktu_masuk;
        }

        $totalMenit = max(0, (int) floor(
            ($waktuPulang->getTimestamp() - $rec->waktu_masuk->getTimestamp()) / 60
        ));

        Absensi::where('id', $rec->id)->update([
            'waktu_pulang' => $waktuPulang->format('Y-m-d H:i:s'),
            'total_menit_kerja' => $totalMenit,
            'bintang_pulang' => 1,
            'status_pulang' => 'Tepat Waktu',
            'catatan_anomali' => trim(
                ($rec->catatan_anomali ? $rec->catatan_anomali.' | ' : '')
                .'Lupa absen pulang – ditutup otomatis'
            ),
        ]);

        $this->catatLog($rec->user_id, $rec->id, 'pulang', 0, 0, null, 0, $now);
    }

    public function absenPulang(array $u, float $lat, float $lng, ?float $akurasi, DateTime $now, ?string $foto, bool $flagAnomali, array $alasanAnomali, bool $anomaliBerat = false): JsonResponse
    {
        [$galat, $jarak] = $this->validasiKoordinat((int) $u['id'], 'pulang', $lat, $lng, $akurasi, $now);
        if ($galat) {
            return $galat;
        }

        $isDokter = is_profesi_dokter($u['profesi_nama'] ?? null);

        $rec = Absensi::where('user_id', $u['id'])->whereNull('waktu_pulang')
            ->orderBy('waktu_masuk', 'DESC')->first();

        $masukOtomatis = false;

        if (! $rec) {
            if ($isDokter) {
                return response()->json(['sukses' => false,
                    'pesan' => 'Belum absen masuk hari ini. Silakan absen datang terlebih dahulu.']);
            }

            $lengkap = Absensi::where('user_id', $u['id'])->where('tanggal', $now->format('Y-m-d'))
                ->whereNotNull('waktu_pulang')->count() > 0;

            if ($lengkap) {
                return response()->json(['sukses' => false,
                    'pesan' => 'Absensi Anda hari ini sudah lengkap. Terima kasih!']);
            }

            if (! $u['shift_id'] || empty($u['shift_jam_masuk'])) {
                return response()->json(['sukses' => false,
                    'pesan' => 'Anda belum melakukan absen datang hari dan shift kerja Anda belum diatur, '
                             .'sehingga absen masuk otomatis tidak dapat dibuat.']);
            }

            $jadwalMasuk = new DateTime($now->format('Y-m-d').' '.$u['shift_jam_masuk']);
            $tanggalShift = $jadwalMasuk->format('Y-m-d');
            $isLintasHari = (bool) ($u['shift_lintas_hari'] ?? false);
            if (! $isLintasHari && isset($u['shift_jam_pulang'], $u['shift_jam_masuk'])) {
                $isLintasHari = ($u['shift_jam_pulang'] <= $u['shift_jam_masuk']);
            }
            if (! $isLintasHari) {
                $isLintasHari = (($u['shift_kategori'] ?? '') === 'Malam');
            }
            if ($isLintasHari && (int) $now->format('G') < 12) {
                $jadwalMasuk->modify('-1 day');
                $tanggalShift = $jadwalMasuk->format('Y-m-d');
            }

            $sudahLengkapShift = Absensi::where('user_id', $u['id'])
                ->whereDate('tanggal', $tanggalShift)
                ->whereNotNull('waktu_pulang')->count() > 0;
            if ($sudahLengkapShift) {
                return response()->json(['sukses' => false,
                    'pesan' => 'Absensi Anda untuk shift ini sudah lengkap. Terima kasih!']);
            }

            $absensiIdBaru = (int) Absensi::insertGetId([
                'user_id' => $u['id'],
                'sesi' => 1,
                'tanggal' => $tanggalShift,
                'waktu_masuk' => $jadwalMasuk->format('Y-m-d H:i:s'),
                'status_masuk' => 'Tepat Waktu',
                'menit_terlambat' => 0,
                'bintang_masuk' => 1,
                'bintang_harian' => 1,
            ]);
            app(KeterlambatanService::class)->catatDatang($absensiIdBaru, 0)
                ->update(['bintang_masuk' => 1]);

            $rec = Absensi::find($absensiIdBaru);
            $masukOtomatis = true;
        }

        $totalMenit = max(0, (int) floor(($now->getTimestamp() - strtotime($rec->waktu_masuk)) / 60));

        $menitAwal = 0;
        $statusPulang = null;
        $bintangPulang = null;
        $bintangHarian = null;

        $bintang = app(BintangService::class);
        $jamMasuk = $u['shift_jam_masuk'] ?? null;
        $jamPulang = $u['shift_jam_pulang'] ?? null;
        $adaJadwal = $jamPulang && $jamMasuk;

        if ($isDokter) {
            $totalMenit = null;
            $bintangPulang = 1;
            $bintangHarian = 1;

            if ($adaJadwal) {
                $menitAwal = $bintang->selisihMenitPulang(
                    $jamMasuk, $jamPulang, $rec->tanggal->format('Y-m-d'), $now
                );
                $bintangPulang = $bintang->bintangPulang($menitAwal);
                $bintangHarian = $rec->bintang_masuk !== null
                    ? $bintang->bintangHarian((int) $rec->bintang_masuk, $bintangPulang)
                    : (float) $bintangPulang;
            }
        } elseif ($adaJadwal) {
            $menitAwal = $bintang->selisihMenitPulang(
                $jamMasuk, $jamPulang, $rec->tanggal->format('Y-m-d'), $now
            );
            $bintangPulang = $bintang->bintangPulang($menitAwal);
            $statusPulang = $menitAwal > 0 ? 'Lebih Awal' : 'Tepat Waktu';

            if ($rec->bintang_masuk !== null) {
                $bintangHarian = $bintang->bintangHarian((int) $rec->bintang_masuk, $bintangPulang);
            }
        }

        Absensi::where('id', $rec->id)->update([
            'waktu_pulang' => $now->format('Y-m-d H:i:s'),
            'lat_pulang' => round($lat, 7),
            'lng_pulang' => round($lng, 7),
            'foto_pulang' => $foto,
            'total_menit_kerja' => $totalMenit,
            'status_pulang' => $statusPulang,
            'menit_awal_pulang' => $menitAwal,
            'bintang_pulang' => $bintangPulang,
            'bintang_harian' => $bintangHarian,
            'flag_anomali' => ($rec->flag_anomali || $flagAnomali) ? 1 : 0,
            'catatan_anomali' => AnomaliService::formatCatatan($rec->catatan_anomali, $alasanAnomali, $anomaliBerat),
        ]);
        $this->catatLog($u['id'], (int) $rec->id, 'pulang', $lat, $lng, $akurasi, $jarak, $now);
        $ket = null;
        if (! $isDokter) {
            $ket = app(KeterlambatanService::class)->catatPulang((int) $rec->id, (int) $menitAwal);
        }

        if ($flagAnomali) {
            $this->notifikasiAnomaliLokasi((int) $u['id'], 'pulang', $now, $anomaliBerat, $alasanAnomali);
        }

        $jenis = 'sukses';
        $pesan = $isDokter
            ? 'Absen pulang tercatat. Terima kasih!'
            : 'Terima kasih atas dedikasi Anda hari ini';
        if (! $isDokter && $menitAwal > 0) {
            $jenis = 'awal';
            $pesan = 'Anda pulang lebih awal sebanyak '.$menitAwal.' menit';
        }
        if ($masukOtomatis) {
            $pesan = 'Anda belum absen datang, sehingga absen masuk dicatat otomatis '
                   .'Tepat Waktu sesuai jadwal (1 bintang). Terima kasih atas dedikasi Anda hari ini';
        }

        return response()->json([
            'sukses' => true,
            'jenis' => $jenis,
            'pesan' => $pesan,
            'keterangan' => 'Absen pulang tercatat pukul '.$now->format('H.i')
                          .($isDokter ? '.' : ' · total jam kerja '.menit_ke_teks($totalMenit).'.'),
            'status' => $statusPulang,
            'menit' => $menitAwal,
            'bintang' => $bintangHarian,
            'anomali' => $flagAnomali,
            'anomali_berat' => $anomaliBerat,
            'keterlambatan' => $isDokter ? null : [
                'menit_pulang_awal' => $ket->menit_awal_pulang,
                'bintang_pulang' => $ket->bintang_pulang,
                'total_bintang' => $ket->total_bintang,
            ],
            'jam' => $now->format('H.i'),
        ]);
    }

    /**
     * Kirim notifikasi ke pegawai saat lokasi absen terindikasi anomali / anomali berat.
     *
     * @param  array<int, string>  $alasanAnomali
     */
    private function notifikasiAnomaliLokasi(
        int $userId,
        string $tipe,
        DateTime $now,
        bool $anomaliBerat,
        array $alasanAnomali
    ): void {
        $labelTipe = $tipe === 'datang' ? 'masuk' : 'pulang';
        $tglTeks = tgl_id($now->format('Y-m-d'), false);
        $jamTeks = $now->format('H.i');

        if ($anomaliBerat) {
            $isi = 'Lokasi absen '.$labelTipe.' Anda pada '.$tglTeks.' pukul '.$jamTeks
                .' terindikasi anomali berat. Pastikan aplikasi lokasi tiruan (Fake GPS) tidak aktif dan gunakan sinyal GPS asli perangkat.';
            buat_notifikasi($userId, $isi, 'warning', null, 'keamanan');
            catat_aktivitas(
                'Anomali Berat Lokasi Absen',
                'User #'.$userId.' (absen '.$labelTipe.' '.$tglTeks.' '.$jamTeks.') — '.implode(' | ', $alasanAnomali),
                $userId
            );

            return;
        }

        $isi = 'Lokasi absen '.$labelTipe.' Anda pada '.$tglTeks.' pukul '.$jamTeks
            .' terindikasi anomali lokasi. Pastikan GPS perangkat dalam mode akurasi tinggi.';
        buat_notifikasi($userId, $isi, 'warning', null, 'keamanan');
    }

    private function validasiKoordinat(
        int $userId,
        string $tipe,
        float $lat,
        float $lng,
        ?float $akurasi,
        DateTime $now
    ): array {
        $rsLat = (float) pengaturan('lokasi_lat', 0);
        $rsLng = (float) pengaturan('lokasi_lng', 0);

        if ($rsLat === 0.0 && $rsLng === 0.0) {
            return [response()->json(['sukses' => false,
                'pesan' => 'Titik lokasi belum diatur oleh admin. Hubungi administrator.']), 0.0];
        }

        $jarak = hitung_jarak($lat, $lng, $rsLat, $rsLng);
        $radius = (float) pengaturan('radius_meter', 100);

        if ($jarak > $radius) {
            $this->catatLog($userId, null, $tipe, $lat, $lng, $akurasi, $jarak, $now, true);

            return [response()->json([
                'sukses' => false,
                'pesan' => 'Absensi ditolak. Anda berada di luar area RSUD Merauke.',
                'keterangan' => 'Jarak Anda '.number_format($jarak, 0, ',', '.')
                              .' m dari titik RSUD (radius maksimal '
                              .number_format($radius, 0, ',', '.').' m).',
            ]), $jarak];
        }

        return [null, $jarak];
    }

    public function catatLog(
        int $userId,
        ?int $absensiId,
        string $tipe,
        float $lat,
        float $lng,
        ?float $akurasi,
        float $jarak,
        DateTime $now,
        bool $ditolak = false
    ): void {
        LogLokasi::insert([
            'user_id' => $userId,
            'absensi_id' => $absensiId,
            'tipe' => $tipe,
            'latitude' => round($lat, 7),
            'longitude' => round($lng, 7),
            'akurasi' => $akurasi,
            'jarak_meter' => round($jarak, 2),
            'ditolak' => $ditolak ? 1 : 0,
            'waktu' => $now->format('Y-m-d H:i:s'),
        ]);
    }

    public function simpanSelfie(
        int $userId,
        string $tipe,
        string $dataUrl
    ): ?string {
        if (! preg_match('#^data:image/(jpeg|png);base64,#', $dataUrl, $m)) {
            return null;
        }
        $bin = base64_decode(substr($dataUrl, strpos($dataUrl, ',') + 1), true);
        if ($bin === false || strlen($bin) < 1024 || strlen($bin) > 3 * 1024 * 1024) {
            return null;
        }
        $jpeg = str_starts_with($bin, "\xFF\xD8\xFF");
        $png = str_starts_with($bin, "\x89PNG");
        if (! $jpeg && ! $png) {
            return null;
        }

        $relatif = 'selfie/'.now()->format('Ym');
        $nama = $userId.'_'.$tipe.'_'.now()->format('Ymd_His').'_'.bin2hex(random_bytes(3))
              .($jpeg ? '.jpg' : '.png');

        return Storage::disk('public')->put($relatif.'/'.$nama, $bin)
            ? $relatif.'/'.$nama
            : null;
    }
}
