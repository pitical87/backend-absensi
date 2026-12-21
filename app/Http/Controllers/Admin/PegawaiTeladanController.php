<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\UnitKerja;
use App\Services\PegawaiTeladanService;
use Illuminate\Http\Request;

class PegawaiTeladanController extends Controller
{
    public function index(Request $request, PegawaiTeladanService $teladanService)
    {
        $bulan = (int) ($request->query('bulan') ?: now()->month);
        $tahun = (int) ($request->query('tahun') ?: now()->year);
        $fUnit = (int) $request->query('unit');

        if ($bulan < 1 || $bulan > 12 || $tahun < 2024 || $tahun > (int) date('Y') + 1) {
            $bulan = (int) now()->month;
            $tahun = (int) now()->year;
        }

        $baris = $teladanService->peringkat($tahun, $bulan, $fUnit ?: null);

        return view('admin.pegawai.teladan', [
            'judulHalaman' => 'Pegawai Teladan',
            'menuAktif' => 'pegawai_teladan',
            'bulan' => $bulan,
            'tahun' => $tahun,
            'fUnit' => $fUnit,
            'unitList' => UnitKerja::orderBy('id')->get()->all(),
            'baris' => $baris,
        ]);
    }
}
