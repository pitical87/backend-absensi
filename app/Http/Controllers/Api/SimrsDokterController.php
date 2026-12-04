<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MappingSIMRSAccount;
use App\Models\User;
use App\Services\SimrsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SimrsDokterController extends Controller
{
    /**
     * GET /api/mobile/simrs/ringkasan
     * Ringkasan badge: pasien poli belum hari ini, jumlah pasien ranap aktif,
     * dan konsultasi medik belum dijawab dalam 1 minggu terakhir.
     */
    public function ringkasan(Request $req, SimrsService $simrs): JsonResponse
    {
        [$error, $kdDokter] = $this->validasiDokterDanMapping($req);
        if ($error !== null) {
            return $error;
        }

        return response()->json($simrs->ringkasanDokter($kdDokter));
    }

    /**
     * GET /api/mobile/simrs/poli-hari-ini
     * Daftar pasien poliklinik hari ini dari tabel reg_periksa untuk dokter termapping.
     */
    public function poliHariIni(Request $req, SimrsService $simrs): JsonResponse
    {
        [$error, $kdDokter] = $this->validasiDokterDanMapping($req);
        if ($error !== null) {
            return $error;
        }

        $tanggal = trim((string) $req->query('tanggal', ''));
        if ($tanggal !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return response()->json([
                'sukses' => false,
                'pesan' => 'Parameter tanggal harus berformat YYYY-MM-DD.',
            ], 422);
        }

        return response()->json(
            $simrs->poliHariIni($kdDokter, $tanggal !== '' ? $tanggal : null)
        );
    }

    /**
     * GET /api/mobile/simrs/pasien-ranap
     * Daftar pasien rawat inap aktif (kamar_inap + dpjp_ranap) untuk dokter termapping.
     */
    public function pasienRanap(Request $req, SimrsService $simrs): JsonResponse
    {
        [$error, $kdDokter] = $this->validasiDokterDanMapping($req);
        if ($error !== null) {
            return $error;
        }

        return response()->json($simrs->pasienRanap($kdDokter));
    }

    /**
     * GET /api/mobile/simrs/konsultasi-medik
     * Daftar konsultasi medik masuk (kd_dokter_dikonsuli = mapping SIMRS).
     */
    public function konsultasiMedik(Request $req, SimrsService $simrs): JsonResponse
    {
        [$error, $kdDokter] = $this->validasiDokterDanMapping($req);
        if ($error !== null) {
            return $error;
        }

        return response()->json($simrs->konsultasiMedik($kdDokter));
    }

    /**
     * POST /api/mobile/simrs/konsultasi-medik/jawab
     * Simpan atau perbarui jawaban konsultasi medik di SIMRS.
     */
    public function jawabKonsultasiMedik(Request $req, SimrsService $simrs): JsonResponse
    {
        [$error, $kdDokter, $user] = $this->validasiDokterDanMapping($req);
        if ($error !== null) {
            return $error;
        }

        $noPermintaan = trim((string) $req->input('no_permintaan', ''));
        $diagnosaKerja = trim((string) $req->input('diagnosa_kerja', ''));
        $uraianJawaban = trim((string) $req->input('uraian_jawaban', ''));

        if ($noPermintaan === '') {
            return response()->json([
                'sukses' => false,
                'pesan' => 'Nomor permintaan konsultasi wajib diisi.',
            ], 422);
        }
        if (mb_strlen($noPermintaan) > 20) {
            return response()->json([
                'sukses' => false,
                'pesan' => 'Nomor permintaan konsultasi tidak valid.',
            ], 422);
        }
        if ($diagnosaKerja === '') {
            return response()->json([
                'sukses' => false,
                'pesan' => 'Diagnosa kerja wajib diisi.',
            ], 422);
        }
        if (mb_strlen($diagnosaKerja) > 200) {
            return response()->json([
                'sukses' => false,
                'pesan' => 'Diagnosa kerja maksimal 200 karakter.',
            ], 422);
        }
        if ($uraianJawaban === '') {
            return response()->json([
                'sukses' => false,
                'pesan' => 'Uraian jawaban konsultasi wajib diisi.',
            ], 422);
        }
        if (mb_strlen($uraianJawaban) > 5000) {
            return response()->json([
                'sukses' => false,
                'pesan' => 'Uraian jawaban maksimal 5000 karakter.',
            ], 422);
        }

        $hasil = $simrs->jawabKonsultasiMedik(
            $kdDokter,
            $noPermintaan,
            $diagnosaKerja,
            $uraianJawaban
        );

        if ($hasil['sukses'] ?? false) {
            catat_aktivitas(
                'Jawab Konsultasi SIMRS',
                $user->nama_lengkap.' menjawab '.$noPermintaan,
                (int) $user->id
            );
        }

        $statusHttp = (int) ($hasil['status_http'] ?? 200);
        unset($hasil['status_http']);

        return response()->json($hasil, $statusHttp);
    }

    /**
     * Pastikan pengguna berprofesi Dokter / Dokter Spesialis dan sudah termapping ke SIMRS.
     *
     * @return array{0: ?JsonResponse, 1: ?string, 2: ?User}
     */
    private function validasiDokterDanMapping(Request $req): array
    {
        /** @var User $user */
        $user = $req->get('user');
        $user->loadMissing('profesi');

        if (! is_profesi_dokter($user->profesi?->nama)) {
            return [
                response()->json([
                    'sukses' => false,
                    'pesan' => 'Fitur Data SIMRS hanya tersedia untuk Dokter / Dokter Spesialis.',
                ], 403),
                null,
                $user,
            ];
        }

        $mapping = MappingSIMRSAccount::where('user_id', (int) $user->id)->first();
        if (! $mapping || trim((string) $mapping->simrs_user_id) === '') {
            return [
                response()->json([
                    'sukses' => false,
                    'belum_mapping' => true,
                    'pesan' => 'Akun Anda belum terMapping ke SIMRS. Lakukan mapping akun SIMRS terlebih dahulu.',
                ]),
                null,
                $user,
            ];
        }

        return [null, trim((string) $mapping->simrs_user_id), $user];
    }
}
