<?php

namespace App\Services;

use App\Models\LogLokasi;
use Carbon\Carbon;

class AnomaliService
{
    public const LABEL_BERAT = '[ANOMALI BERAT]';

    /** Batas lompatan jarak antar sampel GPS beruntun (meter). */
    public const MAKS_LOMPATAN_SAMPEL_M = 150.0;

    /** Batas akurasi GPS yang dianggap rendah (peringatan ringan). */
    public const AKURASI_RENDAH_M = 150.0;

    /** Batas akurasi GPS sangat rendah (anomali berat). */
    public const AKURASI_EKSTREM_M = 500.0;

    /** Usia maksimal timestamp sampel GPS terhadap waktu server (detik). */
    public const MAKS_USIA_SAMPEL_DETIK = 300;

    /** Toleransi jam perangkat lebih cepat dari server (detik). */
    public const TOLERANSI_MASA_DEPAN_DETIK = 120;

    /**
     * Analisa anomali lokasi absensi secara non-blocking.
     *
     * Mengembalikan [bool $flagAnomali, array<int, string> $alasan, bool $anomaliBerat].
     *
     * @param  array<int, string>  $anomaliKlien
     * @param  array<int, array<string, mixed>>  $gpsSamples
     * @return array{0: bool, 1: array<int, string>, 2: bool}
     */
    public function periksa(
        int $userId,
        float $lat,
        float $lng,
        ?float $akurasi,
        array $anomaliKlien = [],
        array $gpsSamples = [],
        ?bool $nonceValid = null
    ): array {
        $alasan = [];
        $anomaliBerat = false;

        // 1. Validasi token sesi (nonce) sekali pakai
        if ($nonceValid === false) {
            $alasan[] = 'Token sesi absen tidak valid, kedaluwarsa, atau digunakan ulang (indikasi replay request).';
            $anomaliBerat = true;
        }

        // 2. Temuan tampering / kecurigaan dari klien
        foreach (array_slice($anomaliKlien, 0, 5) as $catatan) {
            $teks = trim((string) $catatan);
            if ($teks !== '') {
                $alasan[] = mb_substr($teks, 0, 200);
                $anomaliBerat = true;
            }
        }

        // 3. Validasi akurasi GPS
        if ($akurasi !== null) {
            if ($akurasi <= 0) {
                $alasan[] = 'Akurasi GPS bernilai 0 atau tidak valid (indikasi lokasi tiruan).';
                $anomaliBerat = true;
            } elseif ($akurasi < 3) {
                $alasan[] = 'Akurasi GPS dilaporkan ±'.round($akurasi, 1)
                    .' m — terlalu presisi untuk ponsel umum (indikasi lokasi tiruan).';
                $anomaliBerat = true;
            } elseif ($akurasi > self::AKURASI_EKSTREM_M) {
                $alasan[] = 'Akurasi GPS sangat rendah (±'.round($akurasi)
                    .' m) — posisi sebenarnya bisa jauh dari titik yang tercatat.';
                $anomaliBerat = true;
            } elseif ($akurasi > self::AKURASI_RENDAH_M) {
                $alasan[] = 'Akurasi GPS rendah (±'.round($akurasi)
                    .' m, di atas batas ideal '.(int) self::AKURASI_RENDAH_M.' m).';
            }
        }

        // 4. Analisis multi-sampel GPS di sisi server
        $sampelValid = $this->normalisasiSampel($gpsSamples);
        if ($sampelValid !== []) {
            [$alasanSampel, $beratSampel] = $this->periksaSampel($sampelValid);
            foreach ($alasanSampel as $a) {
                $alasan[] = $a;
            }
            if ($beratSampel) {
                $anomaliBerat = true;
            }
        }

        // 5. Koordinat historis identik persis (7 desimal) milik user sendiri
        $latFormatted = number_format($lat, 7, '.', '');
        $lngFormatted = number_format($lng, 7, '.', '');
        $identik = LogLokasi::where('user_id', $userId)
            ->where('latitude', $latFormatted)
            ->where('longitude', $lngFormatted)
            ->count();

        if ($identik >= 3) {
            $alasan[] = 'Koordinat identik persis dengan '.$identik
                .' aksi absensi sebelumnya (GPS asli selalu sedikit bergeser).';
            $anomaliBerat = true;
        }

        // 6. Koordinat identik persis (7 desimal) dengan pegawai lain dalam 15 menit terakhir
        $kembarLain = LogLokasi::where('user_id', '!=', $userId)
            ->where('ditolak', 0)
            ->where('latitude', $latFormatted)
            ->where('longitude', $lngFormatted)
            ->where('waktu', '>=', now()->subMinutes(15)->format('Y-m-d H:i:s'))
            ->exists();

        if ($kembarLain) {
            $alasan[] = 'Koordinat identik persis (7 desimal) dengan pegawai lain dalam 15 menit terakhir (indikasi titik lokasi palsu bersama / titip absen).';
            $anomaliBerat = true;
        }

        // 7. Teleportasi / impossible travel dari log lokasi terakhir user
        $terakhir = LogLokasi::where('user_id', $userId)
            ->where('ditolak', 0)
            ->orderBy('id', 'desc')
            ->first();

        if ($terakhir) {
            $jarak = hitung_jarak($lat, $lng, (float) $terakhir->latitude, (float) $terakhir->longitude);
            $detik = max(1, (int) abs(now()->diffInSeconds(Carbon::parse($terakhir->waktu))));
            $kmJam = $jarak / $detik * 3.6;
            if ($jarak > 500 && $kmJam > 150) {
                $alasan[] = 'Berpindah '.number_format($jarak / 1000, 1, ',', '.')
                    .' km dalam '.$this->teksDurasi($detik)
                    .' (≈'.number_format($kmJam, 0, ',', '.')
                    .' km/jam) sejak aksi lokasi terakhir.';
                $anomaliBerat = true;
            }
        }

        $alasan = array_values(array_unique($alasan));

        return [$alasan !== [], $alasan, $anomaliBerat];
    }

    /**
     * Format catatan anomali untuk disimpan di kolom absensi.catatan_anomali.
     *
     * @param  array<int, string>  $alasan
     */
    public static function formatCatatan(?string $catatanLama, array $alasan, bool $anomaliBerat): ?string
    {
        $gabung = trim(implode(' | ', array_filter([
            $catatanLama ? trim($catatanLama) : null,
            $alasan ? implode(' | ', $alasan) : null,
        ])), ' |');

        if ($gabung === '') {
            return null;
        }

        if ($anomaliBerat && ! str_contains($gabung, self::LABEL_BERAT)) {
            return self::LABEL_BERAT.' '.$gabung;
        }

        return $gabung;
    }

    /**
     * @param  array<int, mixed>  $raw
     * @return array<int, array{lat: float, lng: float, accuracy: ?float, altitude: ?float, speed: ?float, timestamp: ?int}>
     */
    private function normalisasiSampel(array $raw): array
    {
        $hasil = [];
        foreach (array_slice($raw, 0, 10) as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (! isset($item['lat'], $item['lng']) || ! is_numeric($item['lat']) || ! is_numeric($item['lng'])) {
                continue;
            }
            $lat = (float) $item['lat'];
            $lng = (float) $item['lng'];
            if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
                continue;
            }
            $hasil[] = [
                'lat' => $lat,
                'lng' => $lng,
                'accuracy' => isset($item['accuracy']) && is_numeric($item['accuracy']) ? (float) $item['accuracy'] : null,
                'altitude' => isset($item['altitude']) && is_numeric($item['altitude']) ? (float) $item['altitude'] : null,
                'speed' => isset($item['speed']) && is_numeric($item['speed']) ? (float) $item['speed'] : null,
                'timestamp' => isset($item['timestamp']) && is_numeric($item['timestamp']) ? (int) $item['timestamp'] : null,
            ];
        }

        return $hasil;
    }

    /**
     * @param  array<int, array{lat: float, lng: float, accuracy: ?float, altitude: ?float, speed: ?float, timestamp: ?int}>  $sampel
     * @return array{0: array<int, string>, 1: bool}
     */
    private function periksaSampel(array $sampel): array
    {
        $alasan = [];
        $berat = false;

        // A. Cek lompatan jarak antar sampel beruntun
        $maksLompatan = 0.0;
        for ($i = 1, $n = count($sampel); $i < $n; $i++) {
            $d = hitung_jarak(
                $sampel[$i - 1]['lat'],
                $sampel[$i - 1]['lng'],
                $sampel[$i]['lat'],
                $sampel[$i]['lng']
            );
            if ($d > $maksLompatan) {
                $maksLompatan = $d;
            }
        }
        if ($maksLompatan > self::MAKS_LOMPATAN_SAMPEL_M) {
            $alasan[] = 'Lompatan koordinat antar sampel GPS sebesar '.round($maksLompatan)
                .' m saat verifikasi lokasi (indikasi peralihan lokasi tiruan).';
            $berat = true;
        }

        // B. Cek kesegaran timestamp sampel (ms -> detik)
        $nowDetik = now()->getTimestamp();
        foreach ($sampel as $s) {
            if ($s['timestamp'] === null || $s['timestamp'] <= 0) {
                continue;
            }
            $tsDetik = $s['timestamp'] > 10_000_000_000
                ? (int) floor($s['timestamp'] / 1000)
                : $s['timestamp'];
            $selisih = $nowDetik - $tsDetik;
            if ($selisih > self::MAKS_USIA_SAMPEL_DETIK) {
                $alasan[] = 'Timestamp sampel GPS kedaluwarsa ('.$this->teksDurasi($selisih).' lalu, indikasi koordinat lama/cache).';
                $berat = true;
                break;
            }
            if ($selisih < -self::TOLERANSI_MASA_DEPAN_DETIK) {
                $alasan[] = 'Timestamp sampel GPS berada di masa depan (indikasi manipulasi waktu/lokasi).';
                $berat = true;
                break;
            }
        }

        // C. Cek apakah ada sampel yang keluar jauh dari radius RSUD (indikasi Fake GPS dinyalakan di tengah jalan)
        $rsLat = (float) pengaturan('lokasi_lat', 0);
        $rsLng = (float) pengaturan('lokasi_lng', 0);
        $radius = (float) pengaturan('radius_meter', 100);
        if ($rsLat !== 0.0 || $rsLng !== 0.0) {
            foreach ($sampel as $s) {
                $jarak = hitung_jarak($s['lat'], $s['lng'], $rsLat, $rsLng);
                $toleransi = max(50.0, (float) ($s['accuracy'] ?? 0));
                if ($jarak > ($radius + $toleransi)) {
                    $alasan[] = 'Salah satu sampel GPS tercatat jauh di luar radius RSUD ('
                        .number_format($jarak, 0, ',', '.').' m).';
                    $berat = true;
                    break;
                }
            }
        }

        // D. Cek sampel statis identik (≥ 3 sampel identik 7 desimal dgn akurasi <= 5m)
        if (count($sampel) >= 3) {
            $lat0 = number_format($sampel[0]['lat'], 7, '.', '');
            $lng0 = number_format($sampel[0]['lng'], 7, '.', '');
            $semuaIdentik = true;
            $akurasiMaks = 0.0;
            foreach ($sampel as $s) {
                if (number_format($s['lat'], 7, '.', '') !== $lat0
                    || number_format($s['lng'], 7, '.', '') !== $lng0) {
                    $semuaIdentik = false;
                    break;
                }
                $akurasiMaks = max($akurasiMaks, (float) ($s['accuracy'] ?? 999));
            }
            if ($semuaIdentik && $akurasiMaks <= 5.0) {
                $alasan[] = 'Seluruh '.count($sampel).' sampel GPS identik statis dengan akurasi sangat kecil (indikasi Mock GPS).';
                $berat = true;
            }
        }

        // E. Pola khas Mock Location Android: >= 2 sampel dengan altitude === 0 konstan & accuracy bilangan bulat persis
        if (count($sampel) >= 2) {
            $semuaAltNol = true;
            $semuaAccBulat = true;
            foreach ($sampel as $s) {
                if ($s['altitude'] === null || abs($s['altitude']) > 0.0001) {
                    $semuaAltNol = false;
                }
                if ($s['accuracy'] === null || $s['accuracy'] <= 0 || fmod($s['accuracy'], 1.0) !== 0.0) {
                    $semuaAccBulat = false;
                }
            }
            if ($semuaAltNol && $semuaAccBulat) {
                $alasan[] = 'Pola telemetri GPS menyerupai Mock Location (altitude 0 konstan & akurasi bilangan bulat persis).';
                $berat = true;
            }
        }

        return [$alasan, $berat];
    }

    private function teksDurasi(int $detik): string
    {
        if ($detik < 90) {
            return $detik.' detik';
        }
        if ($detik < 5400) {
            return round($detik / 60).' menit';
        }

        return round($detik / 3600, 1).' jam';
    }
}
