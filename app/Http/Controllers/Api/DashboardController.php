<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Pengaturan;
use App\Services\AtasanLangsungService;
use App\Services\JadwalEfektifService;
use App\Services\LupaAbsenService;
use App\Services\RekapService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /**
     * GET /api/mobile/dashboard
     *
     * Endpoint agregat untuk halaman utama aplikasi mobile/web agar browser
     * cukup melakukan 1 HTTP round-trip menggantikan 9–13 request paralel
     * (/status, /jadwal, /riwayat, /izin/today, /lupa-absen/cek, /statistik,
     * serta badge persetujuan atasan).
     */
    public function ringkasan(
        Request $req,
        AbsenController $absenController,
        JadwalController $jadwalController,
        IzinController $izinController,
        LupaAbsenController $lupaAbsenController,
        LemburController $lemburController,
        PerubahanJadwalController $perubahanJadwalController,
        RekapController $rekapController,
        RekapService $rekapService,
        LupaAbsenService $lupaAbsenService,
        AtasanLangsungService $atasanService,
        JadwalEfektifService $jadwalEfektifService
    ): JsonResponse {
        $user = $req->get('user');
        $user->loadMissing('profesi');
        $isDokter = is_profesi_dokter($user->profesi?->nama);

        $status = $isDokter
            ? null
            : $absenController->status($req)->getData(true);
        $jadwal = $jadwalController->jadwal($req)->getData(true);
        $besok = now()->addDay()->toDateString();
        $shiftBesok = $isDokter
            ? null
            : $jadwalEfektifService->shiftUntukTanggal($user, $besok);
        $jadwalBesok = $isDokter
            ? null
            : [
                'sukses' => true,
                'tanggal' => $besok,
                'shift' => $shiftBesok ? [
                    'id' => $shiftBesok->id,
                    'kategori' => $shiftBesok->kategori,
                    'jam_masuk' => Carbon::parse($shiftBesok->jam_masuk)->format('H:i'),
                    'jam_pulang' => Carbon::parse($shiftBesok->jam_pulang)->format('H:i'),
                ] : null,
            ];
        $riwayat = $absenController->riwayatAbsensi($req)->getData(true);
        $izinToday = $izinController->getTodayIzin($req)->getData(true);
        $lupaAbsen = $lupaAbsenController->cek($req, $lupaAbsenService)->getData(true);
        $statistik = $rekapController->statistik($req, $rekapService)->getData(true);

        $isAdmin = $user->role === 'admin';
        $punyaBawahanLain = $isAdmin
            || collect($atasanService->daftarBawahan($user))
                ->contains(fn ($b) => (int) ($b['id'] ?? 0) !== (int) $user->id);

        $hakAkses = $punyaBawahanLain && ! $isAdmin
            ? $atasanService->hakAkses($user)
            : [];

        $lemburAktif = trim((string) pengaturan('aktifkan_lembur', '1')) === '1';

        $canApproveIzin = $isAdmin || ($punyaBawahanLain && (bool) ($hakAkses['verifikasi_ijin'] ?? false));
        $canApproveLembur = $lemburAktif && ($isAdmin || ($punyaBawahanLain && (bool) ($hakAkses['verifikasi_lembur'] ?? false)));
        $canApproveJadwal = $isAdmin || ($punyaBawahanLain && (bool) ($hakAkses['verifikasi_perubahan_jadwal'] ?? false));
        $canApproveLupaAbsen = $isAdmin || ($punyaBawahanLain && (bool) ($hakAkses['verifikasi_lupa_absen'] ?? $hakAkses['verifikasi_ijin'] ?? false));

        $approvalTotals = [
            'izin' => $canApproveIzin
                ? (int) ($izinController->getIzinMenungguTotal($req)->getData(true)['total'] ?? 0)
                : 0,
            'lembur' => $canApproveLembur
                ? (int) ($lemburController->menungguTotal($req)->getData(true)['total'] ?? 0)
                : 0,
            'perubahan_jadwal' => $canApproveJadwal
                ? (int) ($perubahanJadwalController->menungguTotal($req)->getData(true)['total'] ?? 0)
                : 0,
            'lupa_absen' => $canApproveLupaAbsen
                ? (int) ($lupaAbsenController->menungguTotal($req, $lupaAbsenService)->getData(true)['total'] ?? 0)
                : 0,
        ];

        return response()->json([
            'sukses' => true,
            'tema_aplikasi' => Pengaturan::temaAplikasiAktif(),
            'status' => $status,
            'jadwal' => $jadwal,
            'jadwal_besok' => $jadwalBesok,
            'riwayat' => $riwayat,
            'izin_today' => $izinToday,
            'lupa_absen' => $lupaAbsen,
            'statistik' => $statistik,
            'approval_totals' => $approvalTotals,
        ]);
    }
}
