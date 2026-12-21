<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Pengaturan extends Model
{
    protected $table = 'pengaturan';

    public $incrementing = false;
    protected $primaryKey = 'kunci';
    protected $keyType = 'string';

    public $timestamps = false;

    protected $fillable = ['kunci', 'nilai'];

    /**
     * Daftar tema kartu sambutan aplikasi mobile (kunci => metadata tampilan).
     * Kunci 'default' mempertahankan tampilan standar biru polos seperti semula.
     *
     * @return array<string, array{label: string, kategori: string, deskripsi: string, gradien: string}>
     */
    public static function daftarTemaAplikasi(): array
    {
        return [
            'default' => [
                'label' => 'Default (Semula)',
                'kategori' => 'Standar',
                'deskripsi' => 'Tampilan biru standar seperti semula tanpa dekorasi tambahan.',
                'gradien' => 'linear-gradient(135deg, #2563eb 0%, #2563eb 100%)',
            ],
            'natal' => [
                'label' => 'Hari Raya Natal',
                'kategori' => 'Hari Besar Keagamaan',
                'deskripsi' => 'Nuansa malam musim dingin dengan lampu Natal, pohon cemara, dan efek salju turun.',
                'gradien' => 'linear-gradient(135deg, #0f2b68 0%, #1d4ed8 55%, #1e3a8a 100%)',
            ],
            'idulfitri' => [
                'label' => 'Hari Raya Idul Fitri',
                'kategori' => 'Hari Besar Keagamaan',
                'deskripsi' => 'Nuansa hijau zamrud dengan bulan sabit, lentera, ketupat, siluet masjid, dan kilau emas.',
                'gradien' => 'linear-gradient(135deg, #064e3b 0%, #047857 55%, #065f46 100%)',
            ],
            'konghucu' => [
                'label' => 'Tahun Baru Imlek / Konghucu',
                'kategori' => 'Hari Besar Keagamaan',
                'deskripsi' => 'Nuansa merah emas dengan lampion, awan keberuntungan, dan kelopak bunga meihua turun.',
                'gradien' => 'linear-gradient(135deg, #991b1b 0%, #dc2626 55%, #7f1d1d 100%)',
            ],
            'kemerdekaan' => [
                'label' => 'Kemerdekaan Indonesia (17 Agustus)',
                'kategori' => 'Hari Besar Nasional',
                'deskripsi' => 'Nuansa merah putih patriotik dengan pita berkibar, siluet Monas, dan konfeti perayaan.',
                'gradien' => 'linear-gradient(135deg, #991b1b 0%, #dc2626 52%, #b91c1c 100%)',
            ],
            'iduladha' => [
                'label' => 'Hari Raya Idul Adha',
                'kategori' => 'Hari Besar Keagamaan',
                'deskripsi' => 'Nuansa hijau teduh dan emas dengan kubah masjid, bulan sabit, dan cahaya bintang lembut.',
                'gradien' => 'linear-gradient(135deg, #0f5132 0%, #157347 55%, #0c4a3e 100%)',
            ],
            'nyepi' => [
                'label' => 'Hari Raya Nyepi',
                'kategori' => 'Hari Besar Keagamaan',
                'deskripsi' => 'Nuansa langit malam tenang dengan siluet Candi Bentar, bulan purnama, dan kerlip bintang.',
                'gradien' => 'linear-gradient(135deg, #1e1b4b 0%, #312e81 55%, #1e3a5f 100%)',
            ],
            'waisak' => [
                'label' => 'Hari Raya Waisak',
                'kategori' => 'Hari Besar Keagamaan',
                'deskripsi' => 'Nuansa senja khidmat dengan bunga teratai bercahaya dan lampion Waisak mengapung lembut.',
                'gradien' => 'linear-gradient(135deg, #3b1d5e 0%, #5b21b6 55%, #92400e 100%)',
            ],
            'tahun_baru' => [
                'label' => 'Tahun Baru',
                'kategori' => 'Hari Besar Nasional',
                'deskripsi' => 'Nuansa malam perayaan dengan percikan kembang api dan kilau konfeti emas perak.',
                'gradien' => 'linear-gradient(135deg, #0f172a 0%, #1e3a8a 55%, #312e81 100%)',
            ],
            'pancasila' => [
                'label' => 'Hari Lahir Pancasila / Hari Nasional',
                'kategori' => 'Hari Besar Nasional',
                'deskripsi' => 'Nuansa merah marun dan biru kebangsaan dengan bintang emas dan kilau lembut.',
                'gradien' => 'linear-gradient(135deg, #7f1d1d 0%, #991b1b 48%, #1e3a8a 100%)',
            ],
            'hari_kesehatan' => [
                'label' => 'Hari Kesehatan Nasional',
                'kategori' => 'Hari Besar Nasional',
                'deskripsi' => 'Nuansa biru-toska RSUD dengan garis detak jantung (EKG) dan kilau cahaya segar.',
                'gradien' => 'linear-gradient(135deg, #0c4a6e 0%, #0284c7 55%, #0d9488 100%)',
            ],
        ];
    }

    public static function temaAplikasiAktif(): string
    {
        $tema = trim((string) static::ambil('tema_aplikasi', 'default'));

        return array_key_exists($tema, static::daftarTemaAplikasi())
            ? $tema
            : 'default';
    }

    public static function ambil(string $kunci, mixed $default = null): mixed
    {
        return Cache::remember("pengaturan_{$kunci}", 3600, function () use ($kunci, $default) {
            $row = static::where('kunci', $kunci)->first();
            return $row ? $row->nilai : $default;
        });
    }

    public static function simpan(string $kunci, mixed $nilai): void
    {
        static::updateOrCreate(['kunci' => $kunci], ['nilai' => $nilai]);
        Cache::forget("pengaturan_{$kunci}");
        Cache::forget('pengaturan_semua');
    }

    public static function semua(): array
    {
        return Cache::remember('pengaturan_semua', 3600, function () {
            return static::pluck('nilai', 'kunci')->toArray();
        });
    }
}
