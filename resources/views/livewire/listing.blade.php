{{-- Satu komponen Alpine untuk root .lv (gabungan card #14 + #23): x-data satu-satunya di
     elemen ini. listingRoot($urlMap) (lihat makeListingRoot di listing-feed.js) = listingUrl
     (kartu #23: pengamat filter → paling banyak SATU history.replaceState per perubahan,
     nol saat muat) + listingFeed (kartu #14: boot, muat-otomatis, restore). Satu penulis
     history per peristiwa. --}}
<div class="lv" x-data="listingRoot({{ \Illuminate\Support\Js::from($urlMap) }})"
  data-feed-root data-page="{{ $p['pager']['page'] }}" data-pageserver="{{ $p['lastPage'] }}" data-total="{{ $p['total'] }}" data-noun="{{ $p['catNoun'] }}" data-last="{{ $p['lastPage'] }}" data-shown="{{ $p['shown'] }}"
  x-effect="document.documentElement.classList.toggle('sheet-open', $wire.sheet); document.documentElement.classList.toggle('pick-open', $wire.pick !== '')"
  @keydown.escape.window="if ($wire.pick !== '') $wire.closePick(); else if ($wire.sheet) $wire.closeSheet()">
  <x-crumb :items="$p['crumb']" />
  @if ($p['banner'])
    @include('partials.category-banner', ['slides' => $p['banner']['slides'], 'interval' => $p['banner']['interval']])
  @endif
  <h1 class="sr">{{ $p['h1'] }}</h1>

  @php
    // Kotak cari (kartu #15): form GET biasa ke alamat kan ini (jalan tanpa JS; Enter mengirim q
    // sebagai satu-satunya parameter, filter hilang — sama seperti form cari hero di halaman jenis
    // acara). Dengan JS: wire:model.live.debounce.300ms ke properti $searchQ, yang meneruskan ke
    // $q (bukan filter: tidak masuk draf sheet / chip filter) sehingga q ikut di URL tanpa pindah
    // halaman. Placeholder & label: "Cari {noun} {type}", mis. "Cari venue wedding".
    $searchPh = 'Cari '.$p['catNoun'].' '.mb_strtolower($p['typeNoun']);
    $searchAction = '/'.$p['type'].'/'.($p['all'] ? 'vendor' : $p['cat'].($p['landing'] ? '/'.$p['landing'] : ''));
    $searchVal = $searchQ;
    // Daftar multi-area (beberapa area / di semua vendor): area & urutan memakai tautan / form
    // navigasi server (Present::path: area dulu, urut, q terakhir) alih-alih Livewire #[Url].
    $multiArea = $p['multiArea'];
  @endphp

  <div class="list-layout">
    {{-- sisi kiri desktop (≥1024px): filter lengkap, menempel, scroll di dalam dirinya --}}
    <aside class="lside" aria-label="Filter">
      {{-- form tanpa tombol kirim: tiap centang langsung berlaku (Livewire) --}}
      <form class="fbar" onsubmit="return false" aria-label="Filter">
        {{-- kepala sidebar menempel di luar area gulir supaya "Filter / Hapus semua" selalu terlihat --}}
        <div class="lside-head">
          <span class="lside-title">Filter</span>
          @if ($p['activeCount'])
            <a class="freset" href="{{ $p['resetHref'] }}" wire:navigate>Hapus semua</a>
          @endif
        </div>
        <div class="lside-scroll" tabindex="0" aria-label="Daftar filter, gulir untuk melihat semua">
          @if ($p['all'])
            <div class="fg">
              <span class="fg-t"><span>Kategori</span></span>
              <div class="fg-opts">
                <span class="fsel">
                  <select aria-label="Kategori" x-data wire:ignore @change="Livewire.navigate($event.target.selectedOptions[0].dataset.href)">
                    @foreach ($p['catOptions'] as $c)<option value="{{ $c['value'] }}" data-href="{{ $c['href'] }}" @selected(($p['cat'] ?? '') === $c['value'])>{{ $c['label'] }} ({{ $c['count'] }})</option>@endforeach
                  </select>
                </span>
              </div>
            </div>
          @endif
          <div class="fg">
            <span class="fg-t"><span>Area</span></span>
            <div class="fg-opts">
              {{-- Daftar multi-area / semua vendor: area aktif dilepas lewat tautan yang sama dengan
                   tautan server (Present::path: area, filter, urut, q terakhir); area lain
                   mengganti pilihan (pindah ke pendarat area itu). --}}
              @foreach ($p['areaGroup']['options'] as $a)
                @php($dis = $a['count'] === 0 && ! $a['on'])
                @if ($dis)
                  {{-- Opsi 0 hasil (tidak tercentang): bukan tautan/tombol sama sekali — tanpa href
                       dan tanpa wire:click, jadi benar-benar tidak bisa diklik. --}}
                  @if ($multiArea)
                    <span class="fopt is-disabled" aria-disabled="true" tabindex="-1"><span>{{ $a['label'] }}</span><small>{{ $a['count'] }}</small></span>
                  @else
                    <button type="button" class="fopt is-disabled" disabled aria-disabled="true" tabindex="-1"><span>{{ $a['label'] }}</span><small>{{ $a['count'] }}</small></button>
                  @endif
                @elseif ($multiArea)
                  @php($ahref = $a['on'] ? $a['href_off'] : $a['href_on'])
                  <a class="fopt{{ $a['on'] ? ' on' : '' }}" href="{{ $ahref }}" wire:navigate><span>{{ $a['label'] }}</span><small>{{ $a['count'] }}</small></a>
                @else
                  <button type="button" class="fopt{{ $a['on'] ? ' on' : '' }}" wire:click="toggleArea('{{ $a['id'] }}')"><span>{{ $a['label'] }}</span><small>{{ $a['count'] }}</small></button>
                @endif
              @endforeach
            </div>
          </div>
          @foreach ($p['groups'] as $g)
            <div class="fg">
              <span class="fg-t">{{ $g['title'] ?? ($g['label'] ?? '') }}</span>
              <div class="fg-opts{{ ! empty($g['plain']) ? ' grid2' : '' }}">
                @foreach ($g['options'] as $o)
                  @php($dis = $o['count'] === 0 && ! $o['on'])
                  @if ($dis)
                    <button type="button" class="fopt is-disabled" disabled aria-disabled="true" tabindex="-1"><span>{{ $o['label'] }}</span><small class="fc" aria-hidden="true">{{ $o['count'] }}</small></button>
                  @elseif (($g['kind'] ?? '') === 'flags')
                    <button type="button" class="fopt{{ $o['on'] ? ' on' : '' }}" wire:click="sheetBand('{{ $o['key'] }}', '{{ $o['on'] ? '' : '1' }}')"><span>{{ $o['label'] }}</span><small class="fc" aria-hidden="true">{{ $o['count'] }}</small></button>
                  @else
                    <button type="button" class="fopt{{ $o['on'] ? ' on' : '' }}" wire:click="sheetBand('{{ $g['key'] }}', '{{ $o['on'] ? '' : $o['id'] }}')"><span>{{ $o['label'] }}</span><small class="fc" aria-hidden="true">{{ $o['count'] }}</small></button>
                  @endif
                @endforeach
              </div>
            </div>
          @endforeach
        </div>
      </form>
    </aside>

    <div class="lmain">
      {{-- bar menempel di atas grid: [slot pencarian] jumlah hasil, chip filter aktif, urutan --}}
      <div class="dbar">
        <div class="sbar-row">
          <div class="sslot sbox">
            <form class="lsearch" role="search" method="GET" action="{{ $searchAction }}" wire:submit.prevent="submitSearch">
              <label class="sr" for="d-search">Cari {{ $p['catNoun'] }} {{ mb_strtolower($p['typeNoun']) }}</label>
              <input id="d-search" type="search" name="q" value="{{ $searchVal }}" placeholder="{{ $searchPh }}" autocomplete="off" enterkeyhint="search"
                wire:model.live.debounce.300ms="searchQ">
              <button type="button" class="sx sx-clear" @if ($searchVal === '') hidden @endif wire:click="clearSearch" aria-label="Hapus pencarian">✕</button>
              <button type="submit" class="sr">Cari</button>
            </form>
          </div>
          <div class="dbar-count"><b>{{ $p['total'] }}</b> {{ $p['catNoun'] }}</div>
          <label class="sortwrap"><span>Urutkan</span>
            @if ($multiArea)
              {{-- Multi-area / semua vendor: urutan mengganti query string (bentuk alamat bisa
                   berubah); tiap opsi membawa href server yang lengkap dengan q terakhir. --}}
              <select aria-label="Urutkan" x-data wire:ignore @change="Livewire.navigate($event.target.selectedOptions[0].dataset.href)">
                @foreach ($p['sorts'] as $s)<option value="{{ $s['value'] === 'editor' ? '' : $s['value'] }}" data-href="{{ $p['sortHrefs'][$s['value'] === 'editor' ? 'editor' : $s['value']] ?? $p['resetHref'] }}" @selected(($p['sort'] ?? 'editor') === $s['value'] || (($p['sort'] ?? 'editor') === '' && $s['value'] === 'editor'))>{{ $s['label'] }}</option>@endforeach
              </select>
            @else
              <select wire:model.live="urut" aria-label="Urutkan">
                @foreach ($p['sorts'] as $s)<option value="{{ $s['value'] === 'editor' ? '' : $s['value'] }}">{{ $s['label'] }}</option>@endforeach
              </select>
            @endif
          </label>
        </div>
        @if ($p['chips'])
          <div class="achips" aria-label="Filter aktif">
            @foreach ($p['chips'] as $c)
              @if ($c['key'] === 'area')
                {{-- Satu chip per area: href = daftar tanpa area ini (area lain, filter, urutan, q tetap). --}}
                <a class="achip chip-x" href="{{ $c['href'] }}" wire:navigate>{{ $c['label'] }} <i aria-hidden="true">✕</i><span class="sr">hapus</span></a>
              @else
                <button type="button" class="achip chip-x" wire:click="remove('{{ $c['key'] }}')">{{ $c['label'] }} <i aria-hidden="true">✕</i><span class="sr">hapus</span></button>
              @endif
            @endforeach
          </div>
        @endif
      </div>

      {{-- bar HP (<1024px): [slot pencarian], Filter · N, chip cepat per kategori --}}
      <div class="mbar2">
        <div class="mbar2-top">
          <div class="sslot sbox">
            <form class="lsearch" role="search" method="GET" action="{{ $searchAction }}" wire:submit.prevent="submitSearch">
              <label class="sr" for="m-search">Cari {{ $p['catNoun'] }} {{ mb_strtolower($p['typeNoun']) }}</label>
              <input id="m-search" type="search" name="q" value="{{ $searchVal }}" placeholder="{{ $searchPh }}" autocomplete="off" enterkeyhint="search"
                wire:model.live.debounce.300ms="searchQ">
              <button type="button" class="sx sx-clear" @if ($searchVal === '') hidden @endif wire:click="clearSearch" aria-label="Hapus pencarian">✕</button>
              <button type="submit" class="sr">Cari</button>
            </form>
          </div>
          <button type="button" class="mfilter" wire:click="openSheet" aria-haspopup="dialog">Filter{{ $p['activeCount'] ? ' · '.$p['activeCount'] : '' }}</button>
        </div>
        <div class="qbar">
          <div class="qchips" role="group" aria-label="Filter cepat">
            @foreach ($p['quick'] as $qchip)
              <button type="button" class="qchip{{ $qchip['active'] ? ' on' : '' }}" wire:click="openPick('{{ $qchip['key'] }}')" aria-expanded="{{ $pick === $qchip['key'] ? 'true' : 'false' }}" aria-controls="qp-{{ $qchip['key'] }}">
                <span>{{ $qchip['active'] && $qchip['activeLabel'] ? $qchip['activeLabel'] : $qchip['short'] }}</span>
                <i aria-hidden="true">{{ $qchip['active'] ? '✓' : '▾' }}</i>
              </button>
            @endforeach
          </div>
          @php($openQuick = collect($p['quick'])->firstWhere('key', $pick))
          @if ($openQuick)
            <div class="qpick" id="qp-{{ $openQuick['key'] }}" wire:key="qp-{{ $openQuick['key'] }}">
              <div class="qpick-in">
                <span class="qpick-t">{{ $openQuick['label'] }}</span>
                @foreach ($openQuick['options'] as $o)
                  @php($dis = $o['count'] === 0 && ! $o['on'])
                  <button type="button" class="chip{{ $o['on'] ? ' on' : '' }}{{ $dis ? ' is-disabled' : '' }}" @if ($dis) disabled aria-disabled="true" tabindex="-1" @else wire:click="pickOpt('{{ $openQuick['key'] }}', '{{ $o['id'] }}')" @endif>
                    {{ $o['label'] }}<small>{{ $o['count'] }}</small>
                  </button>
                @endforeach
              </div>
            </div>
          @endif
        </div>
        <div class="mline rline">
          <span class="rcount"><b>{{ $p['total'] }}</b> {{ $p['catNoun'] }}</span>
          <label class="sortwrap"><span class="sr">Urutkan</span>
            <select wire:model.live="urut" aria-label="Urutkan">
              @foreach ($p['sorts'] as $s)<option value="{{ $s['value'] === 'editor' ? '' : $s['value'] }}">{{ $s['label'] }}</option>@endforeach
            </select>
          </label>
        </div>
      </div>
      @if ($pick !== '')
        <div class="pick-scrim" wire:click="closePick"></div>
      @endif

      @if ($p['zero'])
        @if (! empty($p['emptySearch']))
          @php($es = $p['emptySearch'])
          {{-- Keadaan kosong pencarian (card P3c-2): ?q= dengan 0 hasil. Tanpa q (filter saja)
               tetap keadaan kosong lama di bawah (zeroMessage + relaxations tidak berubah).
               Semua teks memakai {{ }} (q di-escape), tautan <a href> biasa (jalan tanpa JS;
               wire:navigate hanya mempercepat). --}}
          <div class="zero zero-search" data-empty-search data-q="{{ $es['q'] }}">
            <p class="eyebrow">Belum ada hasil</p>
            <h2 class="display msg-title">Belum ada {{ $es['noun'] }} {{ mb_strtolower($p['typeNoun']) }} untuk <b>“{{ $es['q'] }}”</b></h2>
            @if ($es['filterLine'])
              <p class="muted" style="margin:8px 0 0">{{ $es['filterLine'] }}</p>
            @endif
            @if (! empty($es['suggestion']))
              {{-- Saran salah ketik (card P3c-3): halaman ini, filter tetap, q diganti. --}}
              <p class="didyou" data-empty-suggest style="margin:10px 0 0">Maksud kamu: <b><a data-empty-suggest-link href="{{ $es['suggestion']['href'] }}" wire:navigate>{{ $es['suggestion']['q'] }}</a></b>?</p>
            @endif
            @if ($es['ways'])
              <ul class="exit" aria-label="Cara lain">
                @foreach ($es['ways'] as $w)
                  <li><a class="sugg" data-way="{{ $w['key'] }}" href="{{ $w['href'] }}" wire:navigate><span>{{ $w['label'] }} <span class="n">({{ $w['n'] }})</span></span><span class="n" aria-hidden="true">→ {{ $w['n'] }} hasil</span></a></li>
                @endforeach
              </ul>
            @endif
            @if ($es['popular'])
              <div class="pop">
                <p class="eyebrow">Coba cari</p>
                <div class="chips" role="group" aria-label="Kata populer">
                  @foreach ($es['popular'] as $term)
                    <a class="chip" href="{{ $term['href'] }}" wire:navigate>{{ $term['label'] }}</a>
                  @endforeach
                </div>
              </div>
            @endif
            @if ($es['relaxations'])
              {{-- pelonggaran satu langkah yang sudah ada (Pages::relaxations), tetap di bawah --}}
              <div class="relax">
                @foreach ($es['relaxations'] as $r)
                  <a class="sugg" href="{{ $r['href'] }}" wire:navigate><span>{{ $r['pre'] }}<b>{{ $r['strong'] }}</b></span><span class="n">→ {{ $r['n'] }} hasil</span></a>
                @endforeach
              </div>
            @endif
          </div>
        @else
        {{-- Keadaan kosong tanpa pencarian (filter saja): tidak berubah. --}}
        <div class="zero">
          <p class="eyebrow">Belum ada hasil</p>
          <h2 class="display msg-title">Belum ada {{ $p['zeroMessage']['noun'] }}@if ($p['zeroMessage']['summary']) untuk <b>{{ $p['zeroMessage']['summary'] }}</b>@endif di {{ $p['zeroMessage']['where'] }}.</h2>
          <p style="margin:0">Gabungan ini belum ada di katalog kami. Coba longgarkan satu filter:</p>
          @if ($p['relaxations'])
            <div class="relax">
              @foreach ($p['relaxations'] as $r)
                <a class="sugg" href="{{ $r['href'] }}" wire:navigate><span>{{ $r['pre'] }}<b>{{ $r['strong'] }}</b></span><span class="n">→ {{ $r['n'] }} hasil</span></a>
              @endforeach
            </div>
          @else
            <p class="muted" style="margin:14px 0 0">Tidak ada pelonggaran satu langkah yang memberi hasil.</p>
          @endif
        </div>
        @endif
      @else
        {{-- Daftar + muat-otomatis (card #14). Tanpa JS: kartu 1..N×12 dirender server untuk
             ?halaman=N, dan navigasi halaman memakai tautan "Halaman berikutnya/sebelumnya"
             (?halaman=N) di bawah daftar. Dengan JS: tautan itu diganti muat-otomatis saat kartu
             terakhir mendekati viewport (IntersectionObserver), dengan skeleton + pengumuman. --}}
        <div class="lresults" data-feed>
          <x-row :items="$p['results']" save :cat="$p['all']" />
        </div>
        <div class="feed-more" data-feed-more data-sisa="{{ max(0, $p['total'] - $p['shown']) }}" data-next="{{ max(0, min($p['batch'], $p['total'] - $p['shown'])) }}">
          {{-- penanda untuk IntersectionObserver: mendekati viewport → muat batch berikutnya --}}
          <div class="feed-sentinel" data-feed-sentinel aria-hidden="true"></div>
          {{-- status muat-otomatis (live region): "Memuat … berikutnya…" saat memuat --}}
          <p class="feed-status" data-feed-status role="status" aria-live="polite"></p>
          {{-- skeleton kartu abu-abu: 1 kartu di HP, satu baris 3 kartu di desktop (hanya saat memuat) --}}
          <div class="feed-skel row" data-feed-skel hidden>
            @for ($i = 0; $i < 3; $i++)
              <div class="card skel" aria-hidden="true">
                <div class="skel-thumb"></div>
                <div class="body"><span class="skel-line w40"></span><span class="skel-line w80"></span><span class="skel-line w60"></span><span class="skel-line w30"></span></div>
                <span class="skel-pill"></span>
              </div>
            @endfor
          </div>
        </div>
        {{-- Navigasi halaman crawlable (tanpa JS): ?halaman=N memuat halaman itu utuh di server.
             Dengan JS (html.feed-js) tautan ini disembunyikan; muat-otomatis menggantikannya. --}}
        <nav class="pager" data-pager aria-label="Halaman daftar" data-next-page="{{ $p['pager']['hasMore'] ? $p['pager']['page'] + 1 : 0 }}">
          @if ($p['pager']['prev'])
            <a class="btn btn-line pager-prev" href="{{ $p['pager']['prev'] }}" rel="prev">← Halaman sebelumnya</a>
          @endif
          @if ($p['pager']['next'])
            <a class="btn btn-line pager-next" href="{{ $p['pager']['next'] }}" rel="next">Halaman berikutnya →</a>
          @endif
        </nav>
        {{-- akhir daftar (muat-otomatis, tampil setelah JS): "Sudah semua N {noun}. Belum ketemu?
             Biar kami carikan" → formulir permintaan yang sudah ada (bandHref). --}}
        <div class="feed-end" data-feed-end hidden>
          <p class="feed-end-t">Sudah semua <b data-feed-total>{{ $p['total'] }}</b> {{ $p['catNoun'] }}. <span>Belum ketemu? <a href="{{ $p['bandHref'] }}">Biar kami carikan</a></span></p>
          <a class="btn btn-orange feed-end-cta" href="{{ $p['bandHref'] }}" wire:navigate>Biar kami carikan →</a>
        </div>
        <button type="button" class="to-top" data-to-top aria-label="Kembali ke atas daftar">↑ Ke atas</button>
        @if ($p['thin'])
          <div class="zero thin">
            <p class="eyebrow">Hasilnya tipis</p>
            <h2 class="display msg-title">Coba longgarkan satu filter</h2>
            @if ($p['relaxations'])
              <div class="relax">
                @foreach ($p['relaxations'] as $r)
                  <a class="sugg" href="{{ $r['href'] }}" wire:navigate><span>{{ $r['pre'] }}<b>{{ $r['strong'] }}</b></span><span class="n">→ {{ $r['n'] }} hasil</span></a>
                @endforeach
              </div>
            @endif
          </div>
        @endif
      @endif

      @if ($p['zero'] || $p['thin'])
        <div class="nemu open" style="margin-top:24px">
          <div>
            <h2 class="display">Atau biar kami yang carikan.</h2>
            <p style="margin:8px 0 0;max-width:52ch">Isian di bawah sudah terisi dari filtermu. Tambahkan tanggal dan nomor WhatsApp, kami kabari dalam 2 hari kerja.</p>
          </div>
          <x-demand-form :pre="$p['prefill']" id="zf" :asal="$p['asal']" :options="$p['formOptions']" />
        </div>
      @endif

      @if ($p['sideLinks'])
        <nav class="side" aria-label="Halaman terkait">
          @foreach ($p['sideLinks'] as $col)
            <div>
              <p class="eyebrow">{{ $col['title'] }}</p>
              <div class="chips">
                @foreach ($col['links'] as $l)
                  <a class="chip" href="{{ $l['href'] }}" wire:navigate>{{ $l['label'] }}@if ($l['count'] !== null)<small>{{ $l['count'] }}</small>@endif</a>
                @endforeach
              </div>
            </div>
          @endforeach
        </nav>
      @endif

      @if (! $p['zero'] && ! $p['thin'])
        <div style="margin-top:clamp(40px,6vw,72px)"><x-nemu :href="$p['bandHref']" /></div>
      @endif
    </div>
  </div>

  {{-- sheet "Filter" HP: filter lengkap (selain chip cepat), berlaku saat Terapkan --}}
  @if ($sheet)
    <div class="sheet-wrap">
      <div class="scrim" wire:click="closeSheet"></div>
      <div class="sheet" role="dialog" aria-modal="true" aria-label="Filter">
        <div class="grab"></div>
        <div class="sheet-head"><h2>Filter</h2><button type="button" class="linkish" wire:click="sheetReset">Reset</button></div>
        <div class="sheet-body">
          @php($draftAreas = \App\Catalog\Filters::areas($draftArea))
          @if ($p['all'])
            <div class="grp"><div class="k">Kategori</div><div class="chips">
              @foreach ($p['catOptions'] as $c)
                @php($curCat = ($p['sheetPicked'] ?? '') !== '' ? $p['sheetPicked'] : ($p['cat'] ?? ''))
                @php($cdis = $c['count'] === 0 && $curCat !== $c['value'])
                <button type="button" class="chip{{ $curCat === $c['value'] ? ' on' : '' }}{{ $cdis ? ' is-disabled' : '' }}" @if ($cdis) disabled aria-disabled="true" tabindex="-1" @else wire:click="sheetCat('{{ $c['value'] }}')" @endif>{{ $c['label'] }} <small>{{ $c['count'] }}</small></button>
              @endforeach
            </div></div>
          @endif
          <div class="grp"><div class="k">Area</div><div class="chips">
            @foreach ($p['areaGroup']['options'] as $a)
              @php($dis = $a['count'] === 0 && ! in_array($a['id'], $draftAreas, true))
              <button type="button" class="chip{{ in_array($a['id'], $draftAreas, true) ? ' on' : '' }}{{ $dis ? ' is-disabled' : '' }}" @if ($dis) disabled aria-disabled="true" tabindex="-1" @else wire:click="sheetArea('{{ $a['id'] }}')" @endif>{{ $a['short'] }} <small>{{ $a['count'] }}</small></button>
            @endforeach
          </div></div>
          @foreach ($p['groups'] as $g)
            <div class="grp"><div class="k">{{ $g['title'] ?? ($g['label'] ?? '') }}</div><div class="chips">
              @foreach ($g['options'] as $o)
                @if (($g['kind'] ?? '') === 'flags')
                  @php($on = ($draft[$o['key']] ?? null) === '1')
                  @php($dis = $o['count'] === 0 && ! $on)
                  <button type="button" class="chip{{ $on ? ' on' : '' }}{{ $dis ? ' is-disabled' : '' }}" @if ($dis) disabled aria-disabled="true" tabindex="-1" @else wire:click="sheetFlag('{{ $o['key'] }}')" @endif>{{ $o['label'] }} <small>{{ $o['count'] }}</small></button>
                @else
                  @php($on = ($draft[$g['key']] ?? null) === $o['id'])
                  @php($dis = $o['count'] === 0 && ! $on)
                  <button type="button" class="chip{{ $on ? ' on' : '' }}{{ $dis ? ' is-disabled' : '' }}" @if ($dis) disabled aria-disabled="true" tabindex="-1" @else wire:click="draftBand('{{ $g['key'] }}', '{{ $o['id'] }}')" @endif>{{ $o['label'] }} <small>{{ $o['count'] }}</small></button>
                @endif
              @endforeach
            </div></div>
          @endforeach
        </div>
        <button type="button" class="btn btn-navy btn-block sheet-apply" wire:click="applySheet">{{ $sheetCount ? 'Tampilkan '.$sheetCount.' hasil' : '0 hasil — tetap tampilkan' }}</button>
      </div>
    </div>
  @endif
</div>
