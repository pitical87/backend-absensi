<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Absensi;
use App\Services\AbsenService;
use App\Services\AnomaliService;
use DateTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class AbsenController extends Controller
{
    private const NONCE_TTL_DETIK = 300;

    private const IDEM_TTL_DETIK = 300;

    public function __construct(
        private AbsenService $absenService
    ) {}

    /**
     * Terbitkan nonce sesi absensi sekali pakai (TTL 3 menit) untuk verifikasi
     * anti-replay tanpa memblokir browser versi cache lama.
     */
    public function sesi(Request $req): JsonResponse
    {
        $user = $req->get('user');
        $nonce = bin2hex(random_bytes(16));

        Cache::put(
            $this->kunciNonce((int) $user->id, $nonce),
            now()->getTimestamp(),
            now()->addSeconds(self::NONCE_TTL_DETIK)
        );

        return response()->json([
            'sukses' => true,
            'nonce' => $nonce,
            'expires_in' => self::NONCE_TTL_DETIK,
            'server_time' => now()->getTimestampMs(),
        ]);
    }

    private function kunciNonce(int $userId, string $nonce): string
    {
        return 'absen_sesi:'.$userId.':'.$nonce;
    }

    private function kunciIdempotensi(int $userId, string $tipe, string $clientRequestId): string
    {
        return 'absen_idem:'.$userId.':'.$tipe.':'.$clientRequestId;
    }

    public function absen(Request $req): JsonResponse
    {
        $user = $req->get('user');
        $tipe = $req->input('tipe');
        $lat = (float) $req->input('lat');
        $lng = (float) $req->input('lng');
        $akurasi = $req->has('akurasi') ? round((float) $req->input(
            'akurasi'
        ), 2) : null;
        $foto = $req->input('foto');
        if (! in_array($tipe, ['datang', 'pulang']) || ! $lat || ! $lng) {
            return response()->json([
                'sukses' => false,
                'pesan' => 'data tidak lengkap!!!',
            ], 422);
        }

        // Idempotensi per-(user, tipe, client_request_id): jika percobaan pertama
        // sebenarnya sudah tersimpan di server namun respons HTTP putus/timeout di
        // jaringan lambat, retry klien langsung menerima hasil sukses sebelumnya
        // tanpa duplikasi sesi dan tanpa memicu Anomali Berat palsu.
        $clientRequestId = trim((string) $req->input('client_request_id', ''));
        $idempotencyKey = null;
        if ($clientRequestId !== '' && preg_match('/^[a-zA-Z0-9_-]{16,64}$/', $clientRequestId)) {
            $idempotencyKey = $this->kunciIdempotensi((int) $user->id, $tipe, $clientRequestId);
            $cachedPayload = Cache::get($idempotencyKey);
            if (is_array($cachedPayload)) {
                return response()->json($cachedPayload);
            }
        }

        $shift = $user->shift;

        $u = [
            'id' => $user->id,
            'shift_id' => $shift?->id,
            'shift_kategori' => $shift?->kategori ?? null,
            'shift_jam_masuk' => $shift?->jam_masuk?->format('H:i'),
            'shift_jam_pulang' => $shift?->jam_pulang?->format('H:i'),
            'shift_lintas_hari' => (bool) ($shift?->lintas_hari ?? false),
            'role' => $user->role,
            'profesi_nama' => $user->profesi?->nama,
        ];

        $wajibSelfie = pengaturan('wajib_selfie', '1') === '1';
        $fileFoto = null;
        if ($foto) {
            $fileFoto = $this->absenService->simpanSelfie($user->id, $tipe, $foto);
            if ($fileFoto === null && $wajibSelfie) {
                return response()->json([
                    'sukses' => false,
                    'pesan' => 'Foto selfie tidak valid!!!',
                ]);
            }
        } elseif ($wajibSelfie) {
            return response()->json([
                'sukses' => false,
                'pesan' => 'Foto selfie wajib disertakan',
            ]);
        }

        $now = new DateTime;

        $gpsAnomali = $req->input('gps_anomali');
        $anomaliKlien = is_array($gpsAnomali)
            ? array_values(array_filter($gpsAnomali, 'is_string'))
            : [];

        $gpsSamplesRaw = $req->input('gps_samples');
        $gpsSamples = is_array($gpsSamplesRaw) ? array_values($gpsSamplesRaw) : [];

        // Verifikasi nonce sekali pakai bila dikirim klien (mode non-blocking:
        // nonce tidak valid/dipakai ulang ditandai sebagai Anomali Berat, bukan diblokir).
        $nonceValid = null;
        if ($req->has('nonce')) {
            $nonce = trim((string) $req->input('nonce', ''));
            if ($nonce === '' || ! preg_match('/^[a-f0-9]{16,64}$/i', $nonce)) {
                $nonceValid = false;
            } else {
                $tercatat = Cache::pull($this->kunciNonce((int) $user->id, $nonce));
                $nonceValid = $tercatat !== null;
            }
        }

        [$flagAnomali, $alasanAnomali, $anomaliBerat] = app(AnomaliService::class)->periksa(
            $user->id,
            $lat,
            $lng,
            $akurasi,
            $anomaliKlien,
            $gpsSamples,
            $nonceValid
        );

        $response = $tipe === 'datang' ?
            $this->absenService->absenDatang($u, $lat, $lng, $akurasi, $now, $fileFoto, $flagAnomali, $alasanAnomali, $anomaliBerat)
            : $this->absenService->absenPulang($u, $lat, $lng, $akurasi, $now, $fileFoto, $flagAnomali, $alasanAnomali, $anomaliBerat);

        if ($idempotencyKey !== null && $response instanceof JsonResponse) {
            $payload = $response->getData(true);
            if (is_array($payload) && ($payload['sukses'] ?? false) === true) {
                Cache::put($idempotencyKey, $payload, now()->addSeconds(self::IDEM_TTL_DETIK));
            }
        }

        return $response;
    }

    public function status(Request $req): JsonResponse
    {
        $user = $req->get('user');
        $absen = Absensi::where('user_id', $user->id)
            ->where('tanggal', now()->toDateString())
            ->orderByDesc('sesi')
            ->orderByDesc('id')
            ->first();

        return response()->json([
            'sukses' => true,
            'absen_masuk' => $absen ? [
                'waktu' => substr($absen->waktu_masuk, 11, 5),
                'status' => $absen->status_masuk,
                'menit_terlambat' => (int) $absen->menit_terlambat,
                'bintang' => $absen->bintang_masuk,
            ] : null,
            'absen_pulang' => $absen?->waktu_pulang ? [
                'waktu' => substr($absen->waktu_pulang, 11, 5),
                'status' => $absen->status_pulang,
                'menit_awal' => (int) $absen->menit_awal_pulang,
                'bintang' => $absen->bintang_pulang,
            ] : null,
            'bintang_harian' => $absen?->bintang_harian,
        ]);
    }

    public function riwayatAbsensi(Request $req): JsonResponse
    {
        $user = $req->get('user');
        $records = Absensi::where('user_id', $user->id)
            ->orderByDesc('tanggal')->limit(7)->get()
            ->map(fn ($a) => [
                'tanggal' => $a->tanggal->format('Y-m-d'),
                'hari' => $a->tanggal->locale('id')->translatedFormat('l'),
                'tanggal_label' => $a->tanggal->format('j M Y'),
                'jam_masuk' => substr($a->waktu_masuk, 11, 5),  // "08:05"
                'jam_pulang' => $a->waktu_pulang ? substr($a->waktu_pulang, 11, 5) : null,
                'status' => $a->status_masuk,                 // "Tepat Waktu" / "Terlambat"
                'status_pulang' => $a->status_pulang,
                'menit_terlambat' => (int) $a->menit_terlambat,
                'menit_awal_pulang' => (int) $a->menit_awal_pulang,
                'bintang_masuk' => $a->bintang_masuk,
                'bintang_pulang' => $a->bintang_pulang,
                'bintang_harian' => $a->bintang_harian,
            ]);

        return response()->json([
            'sukses' => true,
            'riwayat' => $records,
        ]);
    }
}
