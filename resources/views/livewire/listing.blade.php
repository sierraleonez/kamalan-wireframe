<div class="lv" x-data x-effect="document.documentElement.classList.toggle('sheet-open', $wire.sheet); document.documentElement.classList.toggle('pick-open', $wire.pick !== '')"
  @keydown.escape.window="if ($wire.pick !== '') $wire.closePick(); else if ($wire.sheet) $wire.closeSheet()">
  <x-crumb :items="$p['crumb']" />
  @if ($p['banner'])
    @include('partials.category-banner', ['slides' => $p['banner']['slides'], 'interval' => $p['banner']['interval']])
  @endif
  <div class="list-head">
    <p class="eyebrow">{{ $p['eyebrow'] }}</p>
    <h1 class="display">{{ $p['h1'] }}</h1>
    @if ($p['intro'])
      @foreach ($p['intro'] as $para)<p class="lead">{{ $para }}</p>@endforeach
    @endif
  </div>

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
              @foreach ($p['areaGroup']['options'] as $a)
                <button type="button" class="fopt{{ $a['on'] ? ' on' : '' }}" wire:click="toggleArea('{{ $a['id'] }}')"><span>{{ $a['label'] }}</span><small>{{ $a['count'] }}</small></button>
              @endforeach
            </div>
          </div>
          @foreach ($p['groups'] as $g)
            <div class="fg">
              <span class="fg-t">{{ $g['title'] ?? ($g['label'] ?? '') }}</span>
              <div class="fg-opts{{ ! empty($g['plain']) ? ' grid2' : '' }}">
                @foreach ($g['options'] as $o)
                  @if (($g['kind'] ?? '') === 'flags')
                    <button type="button" class="fopt{{ $o['on'] ? ' on' : '' }}" wire:click="sheetBand('{{ $o['key'] }}', '{{ $o['on'] ? '' : '1' }}')"><span>{{ $o['label'] }}</span></button><small class="fc" aria-hidden="true">{{ $o['count'] }}</small>
                  @else
                    <button type="button" class="fopt{{ $o['on'] ? ' on' : '' }}" wire:click="sheetBand('{{ $g['key'] }}', '{{ $o['on'] ? '' : $o['id'] }}')"><span>{{ $o['label'] }}</span></button><small class="fc" aria-hidden="true">{{ $o['count'] }}</small>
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
          {{-- SLOT PENCARIAN (kartu #15, agent wt-p3a): kotak cari dipasang di sini. Jangan menambah logika cari di sini. --}}
          <div class="sslot" data-search-slot hidden></div>
          <div class="dbar-count">{{ $p['total'] }} {{ $p['catNoun'] }}</div>
          <label class="sortwrap"><span>Urutkan</span>
            <select wire:model.live="urut" aria-label="Urutkan">
              @foreach ($p['sorts'] as $s)<option value="{{ $s['value'] === 'editor' ? '' : $s['value'] }}">{{ $s['label'] }}</option>@endforeach
            </select>
          </label>
        </div>
        @if ($p['chips'])
          <div class="achips" aria-label="Filter aktif">
            @foreach ($p['chips'] as $c)
              @if ($c['key'] === 'area')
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
          {{-- SLOT PENCARIAN (kartu #15, agent wt-p3a): kotak cari dipasang di sini. Jangan menambah logika cari di sini. --}}
          <div class="sslot" data-search-slot hidden></div>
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
                  <button type="button" class="chip{{ $o['on'] ? ' on' : '' }}" wire:click="pickOpt('{{ $openQuick['key'] }}', '{{ $o['id'] }}')">
                    {{ $o['label'] }}<small>{{ $o['count'] }}</small>
                  </button>
                @endforeach
              </div>
            </div>
          @endif
        </div>
        <div class="mline rline">
          <span><b>{{ $p['total'] }}</b> {{ $p['catNoun'] }}</span>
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
      @else
        <div class="lresults">
          <x-row :items="$p['results']" save :cat="$p['all']" />
        </div>
        @if ($p['total'] > $p['shown'])
          <button type="button" class="btn btn-line more-btn more" wire:click="more">Muat lebih banyak · {{ $p['shown'] }} dari {{ $p['total'] }}</button>
        @endif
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
                <button type="button" class="chip{{ (($p['sheetPicked'] ?? '') !== '' ? $p['sheetPicked'] : ($p['cat'] ?? '')) === $c['value'] ? ' on' : '' }}" wire:click="sheetCat('{{ $c['value'] }}')">{{ $c['label'] }} <small>{{ $c['count'] }}</small></button>
              @endforeach
            </div></div>
          @endif
          <div class="grp"><div class="k">Area</div><div class="chips">
            @foreach ($p['areaGroup']['options'] as $a)
              <button type="button" class="chip{{ in_array($a['id'], $draftAreas, true) ? ' on' : '' }}" wire:click="sheetArea('{{ $a['id'] }}')">{{ $a['short'] }} <small>{{ $a['count'] }}</small></button>
            @endforeach
          </div></div>
          @foreach ($p['groups'] as $g)
            <div class="grp"><div class="k">{{ $g['title'] ?? ($g['label'] ?? '') }}</div><div class="chips">
              @foreach ($g['options'] as $o)
                @if (($g['kind'] ?? '') === 'flags')
                  <button type="button" class="chip{{ ($draft[$o['key']] ?? null) === '1' ? ' on' : '' }}" wire:click="sheetFlag('{{ $o['key'] }}')">{{ $o['label'] }} <small>{{ $o['count'] }}</small></button>
                @else
                  <button type="button" class="chip{{ ($draft[$g['key']] ?? null) === $o['id'] ? ' on' : '' }}" wire:click="draftBand('{{ $g['key'] }}', '{{ $o['id'] }}')">{{ $o['label'] }} <small>{{ $o['count'] }}</small></button>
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
