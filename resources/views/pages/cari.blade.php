@extends('layouts.site')
@section('content')
<div class="shell cari-page">
  <p class="eyebrow">Pencarian</p>
  @if ($p['q'] === '')
    <h1 class="display">Cari vendor, kategori, atau area</h1>
    <p class="lead" style="max-width:52ch">Ketik di kolom pencarian di atas, atau pilih kategori di bawah.</p>
  @else
    <h1 class="display cari-h1">Hasil untuk <span class="cari-q">"{{ $p['q'] }}"</span></h1>
  @endif

  @if ($p['hidden'])
    {{-- Mode Segera hadir untuk pengunjung tidak sampai ke halaman ini (404); untuk admin yang
         memakai ?segera-hadir: pratinjau tetap menampilkan pesan yang sama dengan panel header. --}}
    <p class="gs-empty cari-soon" data-cari-soon>Situs belum dibuka untuk umum. Pencarian aktif lagi setelah diluncurkan.</p>
  @elseif ($p['q'] !== '')
    @if (count($p['types']) > 1)
    <nav class="gs-chips cari-chips" aria-label="Saring jenis acara">
      <a class="gs-chip{{ $p['type'] === null ? ' on' : '' }}" href="/cari?q={{ rawurlencode($p['q']) }}">Semua</a>
      @foreach ($p['types'] as $t)
      <a class="gs-chip{{ $p['type'] === $t['slug'] ? ' on' : '' }}" href="{{ $t['href'] }}">{{ $t['name'] }}</a>
      @endforeach
    </nav>
    @endif

    @if ($p['hasResults'])
      @if ($p['suggestion'] !== null)
      <div class="gs-suggest" data-cari-suggest>
        <label class="gs-suggest-check"><input type="checkbox" data-cari-suggest-toggle hidden>{{ $p['suggestion'] }}</label>
        <p class="gs-suggest-line" data-cari-suggest-line hidden>Maksud kamu: <b><a data-cari-suggest-link href="{{ $p['suggestionHref'] }}">{{ $p['suggestion'] }}</a></b>?</p>
      </div>
      @endif
      @if ($p['total'] > 0)
      <p class="gs-empty cari-count" data-cari-count>{{ $p['type'] ? 'Di '.$p['typeName'] : 'Di semua jenis acara' }}: {{ $p['total'] }} vendor cocok.</p>
      @endif
      <div class="gs-list cari-groups" data-cari-results>
        @foreach ($p['groups'] as $g)
        <section class="gs-grp cari-grp" data-grp="cari">
          <h2 class="gs-k"><span>{{ $g['title'] }}</span></h2>
          <ul class="gs-rows">
            @foreach ($g['rows'] as $r)
            <li data-cari-row>
              <a class="gs-main" href="{{ $r['href'] }}">
                <span class="gs-t">{{ $r['label'] }}</span>
                <span class="gs-m">{{ $r['meta'] }}</span>
              </a>
              <span class="gs-arrow" aria-hidden="true">→</span>
            </li>
            @endforeach
          </ul>
          @if ($g['more'] && $g['more']['href'])
          <a class="gs-more" href="{{ $g['more']['href'] }}">{{ $g['more']['label'] }}</a>
          @elseif ($g['more'])
          <span class="gs-more">{{ $g['more']['label'] }}</span>
          @endif
        </section>
        @endforeach
      </div>
      <div class="cari-more">
        {{-- Tanpa jenis acara dipilih (Semua): tanpa tautan — /cari?q=… = halaman ini sendiri (card #36). --}}
        @if ($p['seeAll'] && $p['seeAll']['href'] && $p['seeAll']['type'] !== null)
        <a class="gs-all cari-all" href="{{ $p['seeAll']['href'] }}"><span class="gs-t">Lihat semua hasil "{{ $p['q'] }}"</span><span class="gs-arrow" aria-hidden="true">→</span></a>
        @endif
      </div>
    @else
      <div class="cari-empty" data-cari-empty>
        @if ($p['suggestion'] !== null)
        <div class="gs-suggest" data-cari-suggest>
          <label class="gs-suggest-check"><input type="checkbox" data-cari-suggest-toggle hidden>{{ $p['suggestion'] }}</label>
          <p class="gs-suggest-line cari-empty-suggest" data-cari-suggest-line>Maksud kamu: <b><a data-cari-suggest-link href="{{ $p['suggestionHref'] }}">{{ $p['suggestion'] }}</a></b>?</p>
        </div>
        @endif
        <h2 class="cari-empty-h">Tidak ada hasil untuk &quot;{{ $p['q'] }}&quot;</h2>
        @if ($p['type'])
        <p class="cari-empty-type">Mencari di <b>{{ $p['typeName'] }}</b> saja lebih sedikit hasilnya.</p>
        @endif
        @if ($p['elsewhere'])
        <a class="cari-elsewhere" data-cari-elsewhere href="{{ $p['elsewhere']['href'] }}">Ada {{ $p['elsewhere']['count'] }} hasil di {{ $p['elsewhere']['name'] }} →</a>
        @endif
        <ul class="cari-tips">
          <li>Periksa ejaan kata kuncinya.</li>
          <li>Coba kata yang lebih sedikit.</li>
          <li>Gunakan nama kategori atau area.</li>
        </ul>
        <p class="cari-grid-title">Atau pilih kategori di bawah ini</p>
        @if ($p['cats'])
        <x-cats :items="$p['cats']" />
        @endif
        <div class="cari-demand">
          <a class="btn btn-orange" data-cari-demand href="{{ $p['demandHref'] }}">Biar kami carikan →</a>
        </div>
      </div>
    @endif
  @endif
</div>
@endsection
