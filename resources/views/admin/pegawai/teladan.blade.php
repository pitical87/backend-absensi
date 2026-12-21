@extends('layouts.admin')

@php
  $podium = $baris->take(3);
  $gridPodiumClass = match (count($podium)) {
    1 => 'grid-cols-1 max-w-md',
    2 => 'grid-cols-1 md:grid-cols-2',
    default => 'grid-cols-1 md:grid-cols-2 xl:grid-cols-3',
  };
  $medali = [
    [
      'bar' => 'from-amber-400 via-yellow-400 to-amber-500',
      'kartu' => 'border-amber-200/90 bg-gradient-to-b from-amber-50/70 via-white to-white dark:border-amber-500/30 dark:from-amber-950/30 dark:via-slate-800 dark:to-slate-800',
      'lingkar' => 'bg-gradient-to-br from-amber-400 to-amber-600 text-white shadow-amber-500/20',
      'pill' => 'bg-amber-100 text-amber-800 border-amber-200 dark:bg-amber-500/20 dark:text-amber-200 dark:border-amber-500/30',
      'skorKotak' => 'bg-amber-50/80 border-amber-100 dark:bg-amber-950/30 dark:border-amber-500/20',
      'label' => 'Juara 1',
      'ikon' => '🥇',
    ],
    [
      'bar' => 'from-slate-300 via-slate-400 to-slate-500',
      'kartu' => 'border-slate-200 bg-gradient-to-b from-slate-50/80 via-white to-white dark:border-slate-600/50 dark:from-slate-800/80 dark:via-slate-800 dark:to-slate-800',
      'lingkar' => 'bg-gradient-to-br from-slate-400 to-slate-600 text-white shadow-slate-500/20',
      'pill' => 'bg-slate-100 text-slate-700 border-slate-200 dark:bg-slate-700 dark:text-slate-200 dark:border-slate-600',
      'skorKotak' => 'bg-slate-50 border-slate-200/70 dark:bg-slate-900/40 dark:border-slate-700',
      'label' => 'Juara 2',
      'ikon' => '🥈',
    ],
    [
      'bar' => 'from-orange-300 via-amber-500 to-orange-600',
      'kartu' => 'border-orange-200/80 bg-gradient-to-b from-orange-50/60 via-white to-white dark:border-orange-500/30 dark:from-orange-950/25 dark:via-slate-800 dark:to-slate-800',
      'lingkar' => 'bg-gradient-to-br from-orange-400 to-amber-700 text-white shadow-orange-500/20',
      'pill' => 'bg-orange-100 text-orange-800 border-orange-200 dark:bg-orange-500/20 dark:text-orange-200 dark:border-orange-500/30',
      'skorKotak' => 'bg-orange-50/70 border-orange-100 dark:bg-orange-950/25 dark:border-orange-500/20',
      'label' => 'Juara 3',
      'ikon' => '🥉',
    ],
  ];
  $inisial = function ($nama) {
    $kata = preg_split('/\s+/', trim($nama));
    return strtoupper(substr($kata[0], 0, 1) . (isset($kata[1]) ? substr($kata[1], 0, 1) : ''));
  };
  $formatJamKantor = function ($menit) {
    $m = max(0, (int) $menit);
    $jam = intdiv($m, 60);
    $sisa = $m % 60;
    return $sisa > 0 ? "{$jam}j {$sisa}m" : "{$jam} jam";
  };
  $maks = 5.0;
@endphp

@section('content')

<section class="kartu">
  <div class="kartu-kepala">
    <h2>{!! ikon('bintang') !!} Pegawai Teladan — {{ BULAN_ID[$bulan] . ' ' . $tahun }}</h2>
    <span class="badge badge-biru">{{ count($baris) }} pegawai terdata</span>
  </div>

  <form method="get" action="{{ url('admin/pegawai_teladan') }}" class="bilah-alat">
    <select name="bulan">
      @foreach(BULAN_ID as $i => $nb)
        <option value="{{ $i }}" {{ $i === $bulan ? 'selected' : '' }}>{{ $nb }}</option>
      @endforeach
    </select>
    <select name="tahun">
      @for($t = (int) date('Y') + 1; $t >= 2024; $t--)
        <option {{ $t === $tahun ? 'selected' : '' }}>{{ $t }}</option>
      @endfor
    </select>
    <select name="unit">
      <option value="">Semua Unit Kerja</option>
      @foreach($unitList as $uk)
        <option value="{{ (int) $uk->id }}" {{ $fUnit === (int) $uk->id ? 'selected' : '' }}>
          {{ $uk->nama }}</option>
      @endforeach
    </select>
    <button type="submit" class="btn btn-navy btn-kecil">Tampilkan</button>
  </form>

  <div class="petunjuk"><strong>Syarat wajib:</strong> pegawai harus mengisi logbook harian (pegawai tanpa logbook otomatis tersingkir).
    Urutan peringkat: <strong>1) Rata-rata bintang tertinggi</strong> (maks. 5/hari) &rarr;
    <strong>2) Ketepatan waktu masuk terbanyak</strong> &rarr;
    <strong>3) Jumlah jam kerja terbanyak</strong> &rarr;
    <strong>4) Kelengkapan logbook harian</strong> (minimal 1 logbook tiap hari hadir).</div>
</section>

@if(count($podium) === 0)
<section class="kartu">
  <div class="tengah py-10 teks-redup">
    {!! ikon('bintang') !!}
    <p class="font-medium">Belum ada data bintang pada periode ini.</p>
    <p class="text-sm mt-1">Pilih bulan lain atau tunggu absensi terisi.</p>
  </div>
</section>
@else

<section class="grid {{ $gridPodiumClass }} gap-4 mb-5">
  @foreach($podium as $i => $p)
    @php($m = $medali[$i])
    <article class="flex flex-col justify-between overflow-hidden rounded-2xl border {{ $m['kartu'] }} shadow-sm transition-all duration-200 hover:-translate-y-0.5 hover:shadow-md">
      <div class="h-1.5 w-full bg-gradient-to-r {{ $m['bar'] }}"></div>

      <div class="flex flex-1 flex-col justify-between p-5">
        {{-- Kepala kartu: avatar, nama & badge peringkat (tanpa tumpuk) --}}
        <div class="flex items-start justify-between gap-3">
          <div class="flex min-w-0 items-center gap-3">
            <div class="{{ $m['lingkar'] }} flex h-12 w-12 shrink-0 items-center justify-center rounded-2xl text-base font-bold shadow-sm">
              {{ $inisial($p->nama_lengkap) }}
            </div>
            <div class="min-w-0">
              <div class="font-bold text-slate-900 dark:text-slate-100 leading-snug line-clamp-2" title="{{ $p->nama_lengkap }}">
                {{ $p->nama_lengkap }}
              </div>
              <div class="mt-0.5 text-xs text-slate-500 dark:text-slate-400 truncate">
                @if($p->unit_nama || $p->sub_nama)
                  {{ trim(($p->unit_nama ?? '').($p->unit_nama && $p->sub_nama ? ' / ' : '').($p->sub_nama ?? '')) }}
                @else
                  &mdash;
                @endif
              </div>
            </div>
          </div>

          <span class="inline-flex shrink-0 items-center gap-1 rounded-full border px-2.5 py-1 text-xs font-bold whitespace-nowrap {{ $m['pill'] }}">
            <span>{{ $m['ikon'] }}</span>
            <span>#{{ $i + 1 }}</span>
          </span>
        </div>

        {{-- Kotak skor utama: rata-rata bintang & total jam di kantor --}}
        <div class="mt-4 grid grid-cols-2 gap-3 rounded-xl border p-3.5 {{ $m['skorKotak'] }}">
          <div class="min-w-0">
            <div class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Rata-rata Bintang</div>
            <div class="mt-1 flex items-baseline gap-1">
              <span class="text-2xl font-extrabold tracking-tight text-slate-900 dark:text-white tabular-nums">
                {{ number_format((float) $p->rata_bintang, 2) }}
              </span>
              <span class="text-xs font-semibold text-slate-400">/ 5</span>
            </div>
          </div>

          <div class="min-w-0 border-l border-slate-200/70 dark:border-slate-700 pl-3">
            <div class="text-[11px] font-medium text-slate-500 dark:text-slate-400">Jam di Kantor</div>
            <div class="mt-1 text-xl font-extrabold tracking-tight text-blue-700 dark:text-blue-300 tabular-nums leading-tight">
              {{ $formatJamKantor($p->total_menit_kerja ?? 0) }}
            </div>
          </div>
        </div>

        {{-- Meta ringkas di bawah --}}
        <div class="mt-3.5 flex flex-wrap items-center gap-1.5">
          <span class="badge badge-hijau">{{ (int) ($p->tepat_waktu_masuk ?? 0) }}× tepat masuk</span>
          <span class="badge {{ !empty($p->logbook_lengkap) ? 'badge-hijau' : 'badge-abu' }}">Logbook {{ (int) ($p->hari_logbook ?? 0) }}/{{ (int) $p->hari_tercatat }} hr</span>
          <span class="badge badge-biru">{{ (int) $p->hari_tercatat }} hari hadir</span>
          <span class="badge {{ (int) $p->jumlah_telat > 0 ? 'badge-amber' : 'badge-abu' }}">{{ (int) $p->jumlah_telat }}× telat</span>
          <span class="badge badge-abu">Total {{ number_format((float) $p->total_bintang, 1) }} ★</span>
        </div>
      </div>
    </article>
  @endforeach
</section>
@endif

<section class="kartu">
  <div class="kartu-kepala">
    <h3>Daftar Peringkat Lengkap</h3>
    <span class="badge badge-abu">urut: rata-rata bintang &rarr; tepat masuk &rarr; jam kerja &rarr; logbook harian</span>
  </div>

  <div class="tabel-bungkus">
    <table class="tabel">
      <thead>
        <tr>
          <th>#</th>
          <th>Pegawai</th>
          <th>Unit / Sub Unit</th>
          <th>Rata-rata Bintang</th>
          <th>Tepat Masuk</th>
          <th>Jam Kerja</th>
          <th>Logbook Harian</th>
          <th>Hadir</th>
          <th>Total Bintang</th>
          <th>★5</th>
          <th>Telat</th>
          <th>Pulang Awal</th>
        </tr>
      </thead>
      <tbody>
        @forelse($baris as $i => $b)
          <tr class="{{ $i < 3 ? 'bg-amber-50/50' : '' }}">
            <td>
              @if($i < 3)
                <span class="{{ $medali[$i]['lingkar'] }} inline-flex items-center justify-center w-7 h-7 rounded-full text-white text-sm font-bold shadow">{{ $i + 1 }}</span>
              @else
                <span class="font-semibold teks-redup">{{ $i + 1 }}</span>
              @endif
            </td>
            <td>
              <div class="font-medium">{{ $b->nama_lengkap }}</div>
            </td>
            <td>
              @if($b->unit_nama || $b->sub_nama)
                {{ trim(($b->unit_nama ?? '').($b->unit_nama && $b->sub_nama ? ' / ' : '').($b->sub_nama ?? '')) }}
              @else
                <span class="teks-redup">&mdash;</span>
              @endif
            </td>
            <td class="w-48">
              <div class="flex items-center gap-2">
                <span class="font-bold whitespace-nowrap">{{ number_format((float) $b->rata_bintang, 2) }}/5</span>
                <div class="flex-1 h-1.5 bg-slate-100 rounded-full overflow-hidden">
                  <div class="h-full rounded-full bg-gradient-to-r from-[#F2C94C] to-[#F7DE86]" style="width: {{ min(100, round(((float) $b->rata_bintang / $maks) * 100)) }}%"></div>
                </div>
              </div>
            </td>
            <td class="angka whitespace-nowrap font-semibold text-emerald-700">{{ (int) ($b->tepat_waktu_masuk ?? 0) }}×</td>
            <td class="angka whitespace-nowrap font-semibold">{{ $formatJamKantor($b->total_menit_kerja ?? 0) }}</td>
            <td class="angka whitespace-nowrap">
              <span class="badge {{ !empty($b->logbook_lengkap) ? 'badge-hijau' : 'badge-abu' }}">
                {{ (int) ($b->hari_logbook ?? 0) }}/{{ (int) $b->hari_tercatat }} hr
              </span>
            </td>
            <td class="angka">{{ (int) $b->hari_tercatat }}</td>
            <td class="angka">{{ number_format((float) $b->total_bintang, 1) }}</td>
            <td class="angka">{{ (int) $b->hari_bintang_lima }}×</td>
            <td class="angka">{{ (int) $b->jumlah_telat }}× <span class="teks-redup">({{ (int) $b->total_menit_telat }}')</span></td>
            <td class="angka">{{ (int) $b->jumlah_pulang_awal }}×</td>
          </tr>
        @empty
          <tr><td colspan="12" class="tengah teks-redup py-6">Tidak ada data untuk ditampilkan.</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>
</section>

@endsection
