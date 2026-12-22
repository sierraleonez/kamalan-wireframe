{{-- Pencarian global di header (card #16, P3b). Tanpa JS: form GET biasa ke /{type}/vendor?q=… --}}
{{-- Mode <noscript> (tanpa JS): tombol membuka form GET di tempat (data-gs="noscript" + onclick).
     Dengan JS: data-gs jadi "on" (onclick no-op) dan @click Alpine memanggil openPhone($event). --}}
<div class="nsearch" {{ !empty($noscript) ? 'data-gs="noscript"' : 'data-gs' }} data-cfg="{{ json_encode($search) }}" x-data="globalSearch()" @keydown.escape="onEsc($event)" @focusin="onFocusIn($event)">
  {{-- <1024px: tombol kaca pembesar → layar penuh dengan panah kembali. --}}
  <button type="button" class="nsearch-btn" data-gs-open onclick="if(this.parentNode.dataset.gs==='noscript'){this.parentNode.querySelector('.nsearch-form input').focus()}" @click="openPhone($event)" aria-label="Cari vendor, kategori, atau area" aria-haspopup="dialog">
    <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.6-3.6"/></svg>
  </button>
  {{-- Tanpa JS (JS diblokir / belum jalan): tombol membuka form GET di tempat (lihat <noscript> di layout dan onclick). --}}
  {{-- ≥1024px: kolom cari di nav. Fokus = panel turun di bawahnya. --}}
  <form class="nsearch-form" data-gs-form method="GET" action="{{ $search['action'] }}" role="search" @submit="onSubmit($event)">
    <label class="sr" for="gs-q">Cari vendor, kategori, atau area</label>
    <svg class="nsearch-ic" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.6-3.6"/></svg>
    @include('partials.nav-search-input', ['id' => 'gs-q'])
    <button type="button" class="nsearch-x" data-gs-clear data-gs-clear-desktop @click="clearInput()" aria-label="Hapus pencarian" hidden>
      <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="m6 6 12 12M18 6 6 18"/></svg>
    </button>
    <kbd class="nsearch-kbd" aria-hidden="true">/</kbd>
  </form>

  <div class="gs-pop" data-gs-pop x-show="open" x-cloak>
    <div class="gs-head" data-gs-head>
      <button type="button" class="gs-back" data-gs-back @click="closePhone()" aria-label="Kembali">
        <svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 5 8 12l7 7"/></svg>
      </button>
      <form class="gs-form-phone" method="GET" action="{{ $search['action'] }}" role="search" @submit="onSubmit($event)">
        <span class="gs-ic" aria-hidden="true">
          <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.6-3.6"/></svg>
        </span>
        @include('partials.nav-search-input', ['id' => 'gs-qp'])
        <button type="button" class="gs-clear" data-gs-clear data-gs-clear-phone @click="clearInput()" aria-label="Hapus pencarian" hidden>
          <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="m6 6 12 12M18 6 6 18"/></svg>
        </button>
      </form>
    </div>

    @if (count($search['types']) > 1)
    <div class="gs-chips" role="radiogroup" aria-label="Saring jenis acara" data-gs-chips>
      <button type="button" class="gs-chip" role="radio" data-type="" :aria-checked="(type === '').toString()" :class="{ on: type === '' }" @click="setType('')" @focus="openPopFromChip()">Semua</button>
      @foreach ($search['types'] as $t)
      <button type="button" class="gs-chip" role="radio" data-type="{{ $t['slug'] }}" :aria-checked="(type === @js($t['slug'])).toString()" :class="{ on: type === @js($t['slug']) }" @click="setType(@js($t['slug']))" @focus="openPopFromChip()">{{ $t['name'] }}</button>
      @endforeach
    </div>
    @endif

    <div class="gs-scroll" data-gs-scroll>
      {{-- Sebelum mengetik: pencarian terakhir (perangkat ini) dan kata populer. --}}
      <div class="gs-before" data-gs-before x-show="trimmed === ''">
        <div class="gs-recent" data-gs-recent x-show="recent.length > 0" x-cloak>
          <div class="gs-k"><span>Pencarian terakhir</span><button type="button" class="gs-link" data-gs-recent-clear @click="clearRecent()" x-show="recent.length > 0">Hapus</button></div>
          <ul class="gs-rows" id="gs-recent">
            <template x-for="(r, i) in recent" :key="r">
              <li :id="'gs-r' + i" :data-recent="r" role="option" :aria-selected="(activeId === 'gs-r' + i).toString()" :class="{ on: activeId === 'gs-r' + i }" @click="pickRecent(r)" @mousemove="active = i">
                <span class="gs-ic gs-ic--recent" aria-hidden="true"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/></svg></span>
                <span class="gs-main"><span class="gs-t" x-text="r"></span></span>
                <span class="gs-arrow" aria-hidden="true">↗</span>
              </li>
            </template>
          </ul>
        </div>
        @if ($search['popular'])
        <div class="gs-popular" data-gs-popular>
          <div class="gs-k"><span>Populer</span></div>
          <div class="gs-terms">
            @foreach ($search['popular'] as $i => $term)
            <button type="button" class="gs-term" id="gs-p{{ $i }}" :aria-selected="(activeId === 'gs-p{{ $i }}').toString()" :class="{ on: activeId === 'gs-p{{ $i }}' }" @click="pickRecent(@js($term))" @mousemove="active = recent.length + {{ $i }}" @focus="active = recent.length + {{ $i }}">{{ $term }}</button>
            @endforeach
          </div>
        </div>
        @endif
      </div>

      {{-- Hasil (berkelompok) dari GET /cari: label lewat x-text (tidak pernah HTML dari server). --}}
      <div class="gs-results" data-gs-results x-show="trimmed !== ''">
        {{-- Saran ejaan (card P3c-3): di atas hasil, dari server (kueri tanpa hasil). Klik = cari kueri koreksi. --}}
        <p class="gs-suggest" data-gs-suggest x-show="suggestion !== ''" x-cloak>
          Maksud kamu: <b><button type="button" class="gs-link gs-suggest-link" data-gs-suggest-link @click="applySuggestion()" x-text="suggestion"></button></b>?
        </p>
        {{-- "Ada N hasil di {Type} →": jenis acara lain yang punya hasil. Klik = pindah chip + cari ulang. --}}
        <a class="gs-elsewhere" data-gs-elsewhere x-show="elsewhere !== null" x-cloak :href="elsewhereHref" @click="onElsewhere($event)" x-text="elsewhereText"></a>
        <div class="gs-list" role="listbox" id="gs-list" aria-label="Hasil pencarian" x-show="hasResults" :hidden="!hasResults">
          <template x-for="g in blocks" :key="g.key">
            <div class="gs-grp" role="group" :data-grp="g.kind" :aria-labelledby="'gs-h-' + g.key">
              <div class="gs-k" :id="'gs-h-' + g.key"><span x-text="g.title"></span></div>
              <ul class="gs-rows">
                <template x-for="row in g.rows" :key="row.id">
                  <li role="option" :id="row.id" :data-index="row.index" :aria-selected="(activeId === row.id).toString()" :class="{ on: activeId === row.id }"
                    @click="pickRow(row)" @mousemove="active = row.index">
                    <span class="gs-ic" :class="'gs-ic--' + g.kind + (row.color ? ' gs-tint-' + row.color : '')" aria-hidden="true" x-html="icons[g.kind] || ''"></span>
                    <span class="gs-main">
                      <span class="gs-t" x-text="row.label"></span>
                      <span class="gs-m" x-text="row.meta ?? ''"></span>
                    </span>
                    <template x-if="row.count !== undefined && row.count !== null"><span class="gs-n" x-text="row.count"></span></template>
                  </li>
                </template>
              </ul>
              {{-- Tautan (bukan baris pilihan): tidak masuk `flat` / indeks keyboard; klik biasa = navigasi ke daftar semua hasil. --}}
              <a class="gs-more" x-show="(g.more || 0) > 0 && g.moreText !== '' && g.href" :href="g.href" data-gs-more
                @click="if (g.href && !$event.metaKey && !$event.ctrlKey && !$event.shiftKey && !$event.altKey && $event.button === 0) { $event.preventDefault(); go(g.href); }"
                x-text="g.moreText + ' · Lihat semua'"></a>
            </div>
          </template>
          <template x-if="hasResults && seeAll">
            <a class="gs-all" id="gs-all" role="option" :href="seeAll.href" :data-see-all="seeAll.type" :aria-selected="(activeId === 'gs-all').toString()" :class="{ on: activeId === 'gs-all' }"
              @mousemove="active = flat.length" @click="onSeeAll($event)">
              <span class="gs-t" x-text="'Lihat semua hasil &quot;' + trimmed + '&quot;'"></span>
              <span class="gs-arrow" aria-hidden="true">→</span>
            </a>
          </template>
        </div>
        {{-- Status kosong (card P3c-3): tanpa hasil di chip ini. q selalu lewat x-text (bukan x-html). --}}
        <div class="gs-empty-wrap" data-gs-empty x-show="failed === false && hidden === false && loading === false && !hasResults && trimmed !== ''" x-cloak>
          <p class="gs-empty-h" data-gs-empty-h x-text="'Tidak ada hasil untuk &quot;' + trimmed + '&quot;'"></p>
          <button type="button" class="gs-link" data-gs-alltypes x-show="type !== ''" @click="setType('')" x-cloak>Cari di semua jenis acara</button>
          <ul class="cari-tips gs-tips" data-gs-tips>
            <li>Periksa ejaan kata kuncinya.</li>
            <li>Coba kata yang lebih sedikit.</li>
            <li>Gunakan nama kategori atau area.</li>
          </ul>
          <p class="cari-grid-title">Atau pilih kategori di bawah ini</p>
          <div class="gs-cats" data-gs-cats>
            {{-- Grid dirender di klien dari cfg.grids[gridType] (data sama dengan halaman kategori;
                 tidak diduplikasi sebagai markup per jenis acara di template). Tanpa JS tidak ada panel. --}}
            <ul class="gs-grid" data-gs-grid x-bind:data-gs-grid="gridType">
              <template x-for="c in gridItems" :key="gridType + c.href">
                <li><a class="gs-cat" :href="c.href" wire:navigate>
                  <div class="ic" :class="c.tone + (c.image ? ' has-img' : '')">
                    <template x-if="c.image">
                      <img :src="c.image.url" :alt="c.image.alt" loading="lazy" decoding="async">
                    </template>
                    <template x-if="c.image">
                      <span class="on"><svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="#022A5B" stroke-width="2" aria-hidden="true"><path :d="c.d"></path></svg><span x-text="c.name"></span></span>
                    </template>
                    <template x-if="!c.image">
                      <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="#022A5B" stroke-width="2" aria-hidden="true"><path :d="c.d"></path></svg>
                    </template>
                  </div>
                  <template x-if="!c.image"><div class="nm" x-text="c.name"></div></template>
                </a></li>
              </template>
            </ul>
          </div>
          <div class="cari-demand gs-demand">
            <a class="btn btn-orange" data-gs-demand :href="demandHref" @click="onDemand($event)">Biar kami carikan →</a>
          </div>
        </div>
        <p class="gs-empty" data-gs-soon x-show="hidden" x-cloak>Situs belum dibuka untuk umum. Pencarian aktif lagi setelah diluncurkan.</p>
        <p class="gs-empty" data-gs-error x-show="failed" x-cloak>Pencarian sedang tidak bisa dihubungi. Coba lagi sebentar lagi.</p>
      </div>
    </div>
    <p class="sr" role="status" aria-live="polite" data-gs-live></p>
  </div>
</div>
