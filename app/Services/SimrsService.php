<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use PDO;
use Throwable;

class SimrsService
{
    private ?PDO $pdo = null;

    public function terhubung(): bool
    {
        try {
            $this->pdo();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Cek apakah simrs_user_id dari tabel mapping cocok dengan NIK
     * pegawai pada database SIMRS. Jika cocok, kembalikan nik dan nama.
     *
     * @return array{sukses: bool, pesan?: string, data?: ?array}
     */
    public function cekMapping(?string $simrsUserId): array
    {
        $simrsUserId = trim((string) $simrsUserId);
        if ($simrsUserId === '') {
            return ['sukses' => true, 'data' => null];
        }

        try {
            $stmt = $this->pdo()->prepare(
                'SELECT nik, nama
                 FROM pegawai
                 WHERE nik = :nik
                 LIMIT 1'
            );

            $stmt->bindValue(':nik', $simrsUserId);
            $stmt->execute();

            return [
                'sukses' => true,
                'data' => $stmt->fetch(PDO::FETCH_ASSOC) ?: null,
            ];
        } catch (Throwable $e) {
            Log::warning('Cek SIMRS gagal: '.$e->getMessage());

            return ['sukses' => false, 'pesan' => 'Gagal terhubung ke database SIMRS. Periksa konfigurasi koneksi.'];
        }
    }

    /**
     * Ambil daftar pegawai (nik dan nama) dari database SIMRS.
     * Dapat dicari berdasarkan nik/nama dan dipagination.
     *
     * @return array{sukses: bool, pesan?: string, data?: array, total?: int, halaman?: int, totalHal?: int}
     */
    public function cariPegawai(string $kataKunci = '', int $halaman = 1, int $per = 10): array
    {
        $kataKunci = trim($kataKunci);
        $halaman = max(1, $halaman);
        $offset = ($halaman - 1) * $per;

        try {
            if ($kataKunci === '') {
                $where = '';
            } else {
                $where = 'WHERE nik LIKE :kata1 OR nama LIKE :kata2';
            }

            $hitung = $this->pdo()->prepare("SELECT COUNT(*) FROM pegawai {$where}");
            $ambil = $this->pdo()->prepare(
                "SELECT nik, nama
                 FROM pegawai
                 {$where}
                 ORDER BY nama
                 LIMIT {$per} OFFSET {$offset}"
            );

            if ($kataKunci !== '') {
                $like = '%'.$kataKunci.'%';
                $hitung->bindValue(':kata1', $like);
                $hitung->bindValue(':kata2', $like);
                $ambil->bindValue(':kata1', $like);
                $ambil->bindValue(':kata2', $like);
            }

            $hitung->execute();
            $total = (int) $hitung->fetchColumn();

            $ambil->execute();

            return [
                'sukses' => true,
                'data' => $ambil->fetchAll(PDO::FETCH_ASSOC),
                'total' => $total,
                'halaman' => $halaman,
                'totalHal' => max(1, (int) ceil($total / $per)),
            ];
        } catch (Throwable $e) {
            Log::warning('Cek SIMRS gagal: '.$e->getMessage());

            return ['sukses' => false, 'pesan' => 'Gagal terhubung ke database SIMRS. Periksa konfigurasi koneksi.'];
        }
    }

    /**
     * Cek koneksi ke database SIMRS beserta kecepatannya.
     *
     * @return array{sukses: bool, pesan?: string, host: string, port: string, database: string,
     *              ms_total: int, ms_koneksi?: int, ms_query?: int,
     *              versi_server?: string, waktu_server?: string}
     */
    public function cekKoneksi(): array
    {
        $this->pdo = null;

        $hasil = [
            'sukses' => false,
            'host' => (string) config('simrs.host'),
            'port' => (string) config('simrs.port'),
            'database' => (string) config('simrs.database'),
            'ms_total' => 0,
        ];

        $mulai = microtime(true);

        try {
            $mulaiKoneksi = microtime(true);
            $pdo = $this->pdo();
            $msKoneksi = (int) round((microtime(true) - $mulaiKoneksi) * 1000);

            $mulaiQuery = microtime(true);
            $stmt = $pdo->query('SELECT VERSION(), NOW()');
            $baris = $stmt->fetch(PDO::FETCH_NUM);
            $msQuery = (int) round((microtime(true) - $mulaiQuery) * 1000);

            return array_merge($hasil, [
                'sukses' => true,
                'ms_koneksi' => $msKoneksi,
                'ms_query' => $msQuery,
                'ms_total' => $msKoneksi + $msQuery,
                'versi_server' => (string) $baris[0],
                'waktu_server' => (string) $baris[1],
            ]);
        } catch (Throwable $e) {
            Log::warning('Cek koneksi SIMRS gagal: '.$e->getMessage());

            return array_merge($hasil, [
                'pesan' => $e->getMessage(),
                'ms_total' => (int) round((microtime(true) - $mulai) * 1000),
            ]);
        }
    }

    /**
     * Cari data tindakan pegawai yang dimapping pada rawat jalan dan
     * rawat inap SIMRS berdasarkan daftar ID dan rentang tanggal.
     *
     * @param  array<int, string>  $daftarId  simrs_user_id dari tabel mapping_simrs_accounts
     * @return array{sukses: bool, pesan?: string, total?: int, data?: array}
     */
    public function cariTindakan(array $daftarId, string $dari, string $sampai): array
    {
        $daftarId = array_values(array_unique(array_filter(array_map('trim', $daftarId))));
        if ($daftarId === []) {
            return ['sukses' => false, 'pesan' => 'Belum ada pegawai yang dimapping ke SIMRS.'];
        }

        $ph = implode(',', array_fill(0, count($daftarId), '?'));

        try {
            $pdo = $this->pdo();

            $jl = $pdo->prepare(
                "SELECT r.nip, r.kd_dokter, r.no_rawat, r.tgl_perawatan, r.jam_rawat, j.nm_perawatan
                 FROM rawat_jl_drpr r
                 JOIN jns_perawatan j ON j.kd_jenis_prw = r.kd_jenis_prw
                 WHERE (r.nip IN ($ph) OR r.kd_dokter IN ($ph))
                   AND r.tgl_perawatan BETWEEN ? AND ?"
            );
            $jl->execute(array_merge($daftarId, $daftarId, [$dari, $sampai]));

            $inap = $pdo->prepare(
                "SELECT r.nip, r.kd_dokter, r.no_rawat, r.tgl_perawatan, r.jam_rawat, j.nm_perawatan
                 FROM rawat_inap_drpr r
                 JOIN jns_perawatan_inap j ON j.kd_jenis_prw = r.kd_jenis_prw
                 WHERE (r.nip IN ($ph) OR r.kd_dokter IN ($ph))
                   AND r.tgl_perawatan BETWEEN ? AND ?"
            );
            $inap->execute(array_merge($daftarId, $daftarId, [$dari, $sampai]));

            $hasil = [];
            foreach (['Rawat Jalan' => $jl, 'Rawat Inap' => $inap] as $sumber => $stmt) {
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
                    $jam = substr((string) $b['jam_rawat'], 0, 5);
                    $tanggal = (string) $b['tgl_perawatan'];
                    $nmPerawatan = (string) $b['nm_perawatan'];
                    $hasil[] = [
                        'tanggal' => $tanggal,
                        'jam' => $jam,
                        'isi' => "Melakukan tindakan {$nmPerawatan}",
                        'pesan' => "Pada jam {$jam} melakukan tindakan {$nmPerawatan}",
                        '_urut' => [$tanggal, $jam],
                    ];
                }
            }

            usort($hasil, fn ($a, $b) => $a['_urut'] <=> $b['_urut']);

            return [
                'sukses' => true,
                'total' => count($hasil),
                'data' => array_map(fn ($r) => array_diff_key($r, ['_urut' => null]), $hasil),
            ];
        } catch (Throwable $e) {
            Log::warning('Cari tindakan SIMRS gagal: '.$e->getMessage());

            return ['sukses' => false, 'pesan' => 'Gagal terhubung ke database SIMRS. Periksa konfigurasi koneksi.'];
        }
    }

    /**
     * Cari data pemeriksaan laboratorium pegawai yang dimapping pada
     * tabel periksa_lab SIMRS berdasarkan daftar ID dan rentang tanggal.
     *
     * @param  array<int, string>  $daftarId  simrs_user_id dari tabel mapping_simrs_accounts
     * @return array{sukses: bool, pesan?: string, total?: int, data?: array}
     */
    public function cariLab(array $daftarId, string $dari, string $sampai): array
    {
        $daftarId = array_values(array_unique(array_filter(array_map('trim', $daftarId))));
        if ($daftarId === []) {
            return ['sukses' => false, 'pesan' => 'Belum ada pegawai yang dimapping ke SIMRS.'];
        }

        $ph = implode(',', array_fill(0, count($daftarId), '?'));

        try {
            $pdo = $this->pdo();

            $lab = $pdo->prepare(
                "SELECT r.nip, r.kd_dokter, r.no_rawat, r.tgl_periksa, r.jam, j.nm_perawatan, j.kategori
                 FROM periksa_lab r
                 JOIN jns_perawatan_lab j ON j.kd_jenis_prw = r.kd_jenis_prw
                 WHERE (r.nip IN ($ph) OR r.kd_dokter IN ($ph))
                   AND r.tgl_periksa BETWEEN ? AND ?"
            );
            $lab->execute(array_merge($daftarId, $daftarId, [$dari, $sampai]));

            $hasil = [];
            foreach ($lab->fetchAll(PDO::FETCH_ASSOC) as $b) {
                $jam = substr((string) $b['jam'], 0, 5);
                $tanggal = (string) $b['tgl_periksa'];
                $nmPerawatan = (string) $b['nm_perawatan'];
                $kategori = (string) $b['kategori'];
                $hasil[] = [
                    'tanggal' => $tanggal,
                    'jam' => $jam,
                    'isi' => "Melakukan Pemeriksaan lab {$kategori} - {$nmPerawatan} ",
                    'pesan' => "Pada jam {$jam} melakukan Pemeriksaan lab {$kategori} -  {$nmPerawatan} ",
                    '_urut' => [$tanggal, $jam],
                ];
            }

            usort($hasil, fn ($a, $b) => $a['_urut'] <=> $b['_urut']);

            return [
                'sukses' => true,
                'total' => count($hasil),
                'data' => array_map(fn ($r) => array_diff_key($r, ['_urut' => null]), $hasil),
            ];
        } catch (Throwable $e) {
            Log::warning('Cari lab SIMRS gagal: '.$e->getMessage());

            return ['sukses' => false, 'pesan' => 'Gagal terhubung ke database SIMRS. Periksa konfigurasi koneksi.'];
        }
    }

    /**
     * Ambil daftar pasien poliklinik hari ini (atau tanggal tertentu) dari tabel
     * reg_periksa untuk dokter sesuai kd_dokter hasil mapping SIMRS.
     *
     * @return array{sukses: bool, pesan?: string, tanggal?: string, total?: int, total_belum?: int, total_sudah?: int, data?: array}
     */
    public function poliHariIni(string $kdDokter, ?string $tanggal = null): array
    {
        $kdDokter = trim($kdDokter);
        if ($kdDokter === '') {
            return ['sukses' => false, 'pesan' => 'Akun Anda belum terMapping ke SIMRS.'];
        }

        $tanggal = $tanggal && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)
            ? $tanggal
            : now()->toDateString();

        try {
            $stmt = $this->pdo()->prepare(
                'SELECT
                    r.no_reg,
                    r.no_rawat,
                    r.no_rkm_medis AS no_rm,
                    p.nm_pasien,
                    p.jk,
                    r.tgl_registrasi,
                    r.jam_reg,
                    r.kd_poli,
                    pk.nm_poli,
                    r.stts,
                    r.status_lanjut,
                    r.umurdaftar,
                    r.sttsumur
                 FROM reg_periksa r
                 INNER JOIN pasien p ON p.no_rkm_medis = r.no_rkm_medis
                 LEFT JOIN poliklinik pk ON pk.kd_poli = r.kd_poli
                 WHERE r.tgl_registrasi = :tanggal
                   AND r.kd_dokter = :kd_dokter
                 ORDER BY r.no_reg ASC, r.jam_reg ASC'
            );

            $stmt->bindValue(':tanggal', $tanggal);
            $stmt->bindValue(':kd_dokter', $kdDokter);
            $stmt->execute();

            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $totalBelum = 0;
            $totalSudah = 0;
            $data = [];

            foreach ($rows as $row) {
                $stts = trim((string) ($row['stts'] ?? 'Belum'));
                if (strcasecmp($stts, 'Sudah') === 0) {
                    $totalSudah++;
                } elseif (strcasecmp($stts, 'Belum') === 0) {
                    $totalBelum++;
                }

                $umur = '';
                if ($row['umurdaftar'] !== null && $row['umurdaftar'] !== '') {
                    $umur = trim((string) $row['umurdaftar'].' '.(string) ($row['sttsumur'] ?? ''));
                }

                $data[] = [
                    'no_reg' => (string) ($row['no_reg'] ?? ''),
                    'no_rawat' => (string) ($row['no_rawat'] ?? ''),
                    'no_rm' => (string) ($row['no_rm'] ?? ''),
                    'nm_pasien' => (string) ($row['nm_pasien'] ?? ''),
                    'jk' => (string) ($row['jk'] ?? ''),
                    'tgl_registrasi' => (string) ($row['tgl_registrasi'] ?? $tanggal),
                    'jam_reg' => substr((string) ($row['jam_reg'] ?? ''), 0, 5),
                    'nm_poli' => (string) ($row['nm_poli'] ?? ''),
                    'stts' => $stts,
                    'status_lanjut' => (string) ($row['status_lanjut'] ?? ''),
                    'umur' => $umur,
                ];
            }

            return [
                'sukses' => true,
                'tanggal' => $tanggal,
                'total' => count($data),
                'total_belum' => $totalBelum,
                'total_sudah' => $totalSudah,
                'data' => $data,
            ];
        } catch (Throwable $e) {
            Log::warning('Ambil poli hari ini SIMRS gagal: '.$e->getMessage());

            return ['sukses' => false, 'pesan' => 'Gagal terhubung ke database SIMRS. Periksa konfigurasi koneksi.'];
        }
    }

    /**
     * Ambil daftar pasien rawat inap aktif (tgl_keluar = 0000-00-00, jam_keluar = 00:00:00,
     * stts_pulang = '-') yang menjadi tanggung jawab dokter pada tabel dpjp_ranap.
     *
     * @return array{sukses: bool, pesan?: string, total?: int, data?: array}
     */
    public function pasienRanap(string $kdDokter): array
    {
        $kdDokter = trim($kdDokter);
        if ($kdDokter === '') {
            return ['sukses' => false, 'pesan' => 'Akun Anda belum terMapping ke SIMRS.'];
        }

        try {
            $stmt = $this->pdo()->prepare(
                "SELECT
                    ki.no_rawat,
                    r.no_rkm_medis AS no_rm,
                    p.nm_pasien,
                    p.jk,
                    ki.kd_kamar,
                    b.nm_bangsal,
                    k.kelas,
                    ki.tgl_masuk,
                    ki.jam_masuk,
                    ki.diagnosa_awal,
                    ki.stts_pulang
                 FROM kamar_inap ki
                 INNER JOIN dpjp_ranap dr ON dr.no_rawat = ki.no_rawat
                 INNER JOIN reg_periksa r ON r.no_rawat = ki.no_rawat
                 INNER JOIN pasien p ON p.no_rkm_medis = r.no_rkm_medis
                 LEFT JOIN kamar k ON k.kd_kamar = ki.kd_kamar
                 LEFT JOIN bangsal b ON b.kd_bangsal = k.kd_bangsal
                 WHERE ki.tgl_keluar = '0000-00-00'
                   AND ki.jam_keluar = '00:00:00'
                   AND ki.stts_pulang = '-'
                   AND dr.kd_dokter = :kd_dokter
                 ORDER BY ki.tgl_masuk DESC, ki.jam_masuk DESC"
            );

            $stmt->bindValue(':kd_dokter', $kdDokter);
            $stmt->execute();

            $data = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $data[] = [
                    'no_rawat' => (string) ($row['no_rawat'] ?? ''),
                    'no_rm' => (string) ($row['no_rm'] ?? ''),
                    'nm_pasien' => (string) ($row['nm_pasien'] ?? ''),
                    'jk' => (string) ($row['jk'] ?? ''),
                    'kd_kamar' => (string) ($row['kd_kamar'] ?? ''),
                    'nm_bangsal' => (string) ($row['nm_bangsal'] ?? ''),
                    'kelas' => (string) ($row['kelas'] ?? ''),
                    'tgl_masuk' => (string) ($row['tgl_masuk'] ?? ''),
                    'jam_masuk' => substr((string) ($row['jam_masuk'] ?? ''), 0, 5),
                    'diagnosa_awal' => (string) ($row['diagnosa_awal'] ?? ''),
                    'stts_pulang' => (string) ($row['stts_pulang'] ?? '-'),
                ];
            }

            return [
                'sukses' => true,
                'total' => count($data),
                'data' => $data,
            ];
        } catch (Throwable $e) {
            Log::warning('Ambil pasien ranap SIMRS gagal: '.$e->getMessage());

            return ['sukses' => false, 'pesan' => 'Gagal terhubung ke database SIMRS. Periksa konfigurasi koneksi.'];
        }
    }

    /**
     * Ambil daftar permintaan konsultasi medik yang ditujukan ke dokter
     * (kd_dokter_dikonsuli = mapping SIMRS) beserta status & isi jawabannya.
     *
     * @return array{sukses: bool, pesan?: string, total?: int, total_belum?: int, total_sudah?: int, data?: array}
     */
    public function konsultasiMedik(string $kdDokter, int $limit = 100): array
    {
        $kdDokter = trim($kdDokter);
        if ($kdDokter === '') {
            return ['sukses' => false, 'pesan' => 'Akun Anda belum terMapping ke SIMRS.'];
        }

        $limit = max(1, min(300, $limit));

        try {
            $stmt = $this->pdo()->prepare(
                "SELECT
                    km.no_permintaan,
                    km.no_rawat,
                    km.tanggal,
                    km.jenis_permintaan,
                    km.kd_dokter,
                    dp.nm_dokter AS nm_dokter_pengonsul,
                    km.kd_dokter_dikonsuli,
                    km.diagnosa_kerja,
                    km.uraian_konsultasi,
                    r.no_rkm_medis AS no_rm,
                    p.nm_pasien,
                    p.jk,
                    r.status_lanjut,
                    pk.nm_poli,
                    jkm.tanggal AS tgl_jawaban,
                    jkm.diagnosa_kerja AS diagnosa_jawaban,
                    jkm.uraian_jawaban
                 FROM konsultasi_medik km
                 LEFT JOIN jawaban_konsultasi_medik jkm ON jkm.no_permintaan = km.no_permintaan
                 LEFT JOIN reg_periksa r ON r.no_rawat = km.no_rawat
                 LEFT JOIN pasien p ON p.no_rkm_medis = r.no_rkm_medis
                 LEFT JOIN poliklinik pk ON pk.kd_poli = r.kd_poli
                 LEFT JOIN dokter dp ON dp.kd_dokter = km.kd_dokter
                 WHERE km.kd_dokter_dikonsuli = :kd_dokter
                 ORDER BY (jkm.no_permintaan IS NOT NULL) ASC, km.tanggal DESC
                 LIMIT {$limit}"
            );

            $stmt->bindValue(':kd_dokter', $kdDokter);
            $stmt->execute();

            $totalBelum = 0;
            $totalSudah = 0;
            $data = [];

            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $sudahDijawab = $row['tgl_jawaban'] !== null && trim((string) $row['tgl_jawaban']) !== '';
                if ($sudahDijawab) {
                    $totalSudah++;
                } else {
                    $totalBelum++;
                }

                $data[] = [
                    'no_permintaan' => (string) ($row['no_permintaan'] ?? ''),
                    'no_rawat' => (string) ($row['no_rawat'] ?? ''),
                    'no_rm' => (string) ($row['no_rm'] ?? ''),
                    'nm_pasien' => (string) ($row['nm_pasien'] ?? ''),
                    'jk' => (string) ($row['jk'] ?? ''),
                    'status_lanjut' => (string) ($row['status_lanjut'] ?? ''),
                    'nm_poli' => (string) ($row['nm_poli'] ?? ''),
                    'tanggal' => (string) ($row['tanggal'] ?? ''),
                    'jenis_permintaan' => (string) ($row['jenis_permintaan'] ?? ''),
                    'kd_dokter_pengonsul' => (string) ($row['kd_dokter'] ?? ''),
                    'nm_dokter_pengonsul' => (string) ($row['nm_dokter_pengonsul'] ?? ''),
                    'diagnosa_kerja' => (string) ($row['diagnosa_kerja'] ?? ''),
                    'uraian_konsultasi' => (string) ($row['uraian_konsultasi'] ?? ''),
                    'sudah_dijawab' => $sudahDijawab,
                    'tgl_jawaban' => $sudahDijawab ? (string) $row['tgl_jawaban'] : null,
                    'diagnosa_jawaban' => $sudahDijawab ? (string) ($row['diagnosa_jawaban'] ?? '') : null,
                    'uraian_jawaban' => $sudahDijawab ? (string) ($row['uraian_jawaban'] ?? '') : null,
                ];
            }

            return [
                'sukses' => true,
                'total' => count($data),
                'total_belum' => $totalBelum,
                'total_sudah' => $totalSudah,
                'data' => $data,
            ];
        } catch (Throwable $e) {
            Log::warning('Ambil konsultasi medik SIMRS gagal: '.$e->getMessage());

            return ['sukses' => false, 'pesan' => 'Gagal terhubung ke database SIMRS. Periksa konfigurasi koneksi.'];
        }
    }

    /**
     * Simpan atau perbarui jawaban konsultasi medik pada tabel jawaban_konsultasi_medik.
     * Memastikan no_permintaan benar-benar ditujukan kepada kd_dokter yang bersangkutan.
     *
     * @return array{sukses: bool, pesan: string, status_http?: int, data?: array}
     */
    public function jawabKonsultasiMedik(
        string $kdDokter,
        string $noPermintaan,
        string $diagnosaKerja,
        string $uraianJawaban
    ): array {
        $kdDokter = trim($kdDokter);
        $noPermintaan = trim($noPermintaan);
        $diagnosaKerja = trim($diagnosaKerja);
        $uraianJawaban = trim($uraianJawaban);

        if ($kdDokter === '') {
            return ['sukses' => false, 'pesan' => 'Akun Anda belum terMapping ke SIMRS.'];
        }

        try {
            $pdo = $this->pdo();

            $cek = $pdo->prepare(
                'SELECT no_permintaan, kd_dokter_dikonsuli
                 FROM konsultasi_medik
                 WHERE no_permintaan = :no_permintaan
                 LIMIT 1'
            );
            $cek->bindValue(':no_permintaan', $noPermintaan);
            $cek->execute();
            $baris = $cek->fetch(PDO::FETCH_ASSOC);

            if (! $baris) {
                return [
                    'sukses' => false,
                    'status_http' => 404,
                    'pesan' => 'Data permintaan konsultasi medik tidak ditemukan.',
                ];
            }

            if (strcasecmp(trim((string) $baris['kd_dokter_dikonsuli']), $kdDokter) !== 0) {
                return [
                    'sukses' => false,
                    'status_http' => 403,
                    'pesan' => 'Anda tidak berwenang menjawab permintaan konsultasi ini.',
                ];
            }

            $waktu = now()->format('Y-m-d H:i:s');

            $simpan = $pdo->prepare(
                'INSERT INTO jawaban_konsultasi_medik (no_permintaan, tanggal, diagnosa_kerja, uraian_jawaban)
                 VALUES (:no_permintaan, :tanggal, :diagnosa_kerja, :uraian_jawaban)
                 ON DUPLICATE KEY UPDATE
                    tanggal = VALUES(tanggal),
                    diagnosa_kerja = VALUES(diagnosa_kerja),
                    uraian_jawaban = VALUES(uraian_jawaban)'
            );
            $simpan->bindValue(':no_permintaan', $noPermintaan);
            $simpan->bindValue(':tanggal', $waktu);
            $simpan->bindValue(':diagnosa_kerja', $diagnosaKerja);
            $simpan->bindValue(':uraian_jawaban', $uraianJawaban);
            $simpan->execute();

            return [
                'sukses' => true,
                'pesan' => 'Jawaban konsultasi medik berhasil disimpan.',
                'data' => [
                    'no_permintaan' => $noPermintaan,
                    'tgl_jawaban' => $waktu,
                    'diagnosa_jawaban' => $diagnosaKerja,
                    'uraian_jawaban' => $uraianJawaban,
                    'sudah_dijawab' => true,
                ],
            ];
        } catch (Throwable $e) {
            Log::warning('Simpan jawaban konsultasi medik SIMRS gagal: '.$e->getMessage());

            return ['sukses' => false, 'pesan' => 'Gagal menyimpan jawaban konsultasi ke database SIMRS.'];
        }
    }

    /**
     * Ambil ringkasan angka badge untuk card Data SIMRS dokter:
     * - poli_belum: jumlah pasien reg_periksa hari ini dengan stts = 'Belum'
     * - pasien_ranap: jumlah pasien kamar_inap aktif sesuai dpjp_ranap dokter
     * - konsultasi_belum: jumlah konsultasi_medik yang belum dijawab dalam 1 minggu terakhir (7 hari)
     *
     * @return array{sukses: bool, pesan?: string, poli_belum?: int, pasien_ranap?: int, konsultasi_belum?: int}
     */
    public function ringkasanDokter(string $kdDokter, ?string $tanggal = null): array
    {
        $kdDokter = trim($kdDokter);
        if ($kdDokter === '') {
            return ['sukses' => false, 'pesan' => 'Akun Anda belum terMapping ke SIMRS.'];
        }

        $tanggal = $tanggal && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)
            ? $tanggal
            : now()->toDateString();

        $batasSeminggu = now()->subDays(7)->startOfDay()->format('Y-m-d H:i:s');

        try {
            $pdo = $this->pdo();

            $stmtPoli = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM reg_periksa
                 WHERE tgl_registrasi = :tanggal
                   AND kd_dokter = :kd_dokter
                   AND stts = 'Belum'"
            );
            $stmtPoli->bindValue(':tanggal', $tanggal);
            $stmtPoli->bindValue(':kd_dokter', $kdDokter);
            $stmtPoli->execute();
            $poliBelum = (int) $stmtPoli->fetchColumn();

            $stmtRanap = $pdo->prepare(
                "SELECT COUNT(*)
                 FROM kamar_inap ki
                 INNER JOIN dpjp_ranap dr ON dr.no_rawat = ki.no_rawat
                 WHERE ki.tgl_keluar = '0000-00-00'
                   AND ki.jam_keluar = '00:00:00'
                   AND ki.stts_pulang = '-'
                   AND dr.kd_dokter = :kd_dokter"
            );
            $stmtRanap->bindValue(':kd_dokter', $kdDokter);
            $stmtRanap->execute();
            $pasienRanap = (int) $stmtRanap->fetchColumn();

            $stmtKonsul = $pdo->prepare(
                'SELECT COUNT(*)
                 FROM konsultasi_medik km
                 LEFT JOIN jawaban_konsultasi_medik jkm ON jkm.no_permintaan = km.no_permintaan
                 WHERE km.kd_dokter_dikonsuli = :kd_dokter
                   AND jkm.no_permintaan IS NULL
                   AND km.tanggal >= :mulai'
            );
            $stmtKonsul->bindValue(':kd_dokter', $kdDokter);
            $stmtKonsul->bindValue(':mulai', $batasSeminggu);
            $stmtKonsul->execute();
            $konsultasiBelum = (int) $stmtKonsul->fetchColumn();

            return [
                'sukses' => true,
                'poli_belum' => $poliBelum,
                'pasien_ranap' => $pasienRanap,
                'konsultasi_belum' => $konsultasiBelum,
            ];
        } catch (Throwable $e) {
            Log::warning('Ambil ringkasan Data SIMRS dokter gagal: '.$e->getMessage());

            return ['sukses' => false, 'pesan' => 'Gagal terhubung ke database SIMRS. Periksa konfigurasi koneksi.'];
        }
    }

    private function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            config('simrs.host'),
            config('simrs.port'),
            config('simrs.database')
        );

        $this->pdo = new PDO($dsn, config('simrs.username'), config('simrs.password'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => (int) config('simrs.timeout', 5),
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        return $this->pdo;
    }
}
