@extends('layouts.site')
@section('content')
<div x-data="occasionPage(@js(['active' => $p['active'], 'occasions' => $p['occasions'], 'wa' => $p['cta']['wa'], 'phrase' => $p['cta']['phrase']]))">
<div class="shell">

  <nav class="crumb" aria-label="Breadcrumb">
    <a href="/" wire:navigate>Beranda</a><span aria-hidden="true">›</span>
    <a href="{{ $p['crumb'][1]['href'] }}" wire:navigate x-bind:href="cur ? cur.crumbHref : '{{ $p['crumb'][1]['href'] }}'" x-text="cur ? cur.name : '{{ $p['crumb'][1]['label'] }}'" id="crumb-occ">{{ $p['crumb'][1]['label'] }}</a><span aria-hidden="true">›</span>
    <a href="{{ $p['crumb'][2]['href'] }}" wire:navigate x-bind:href="cur ? cur.catHref : '{{ $p['crumb'][2]['href'] }}'">{{ $p['crumb'][2]['label'] }}</a><span aria-hidden="true">›</span>
    <a href="{{ $p['crumb'][3]['href'] }}" wire:navigate x-bind:href="cur ? cur.areaHref : '{{ $p['crumb'][3]['href'] }}'">{{ $p['crumb'][3]['label'] }}</a><span aria-hidden="true">›</span>
    <span class="here">{{ $p['name'] }}</span>
  </nav>

@if ($p['gallery'])
    @php($g = $p['gallery'])
    @php($side = array_slice($g, 1, 4))
    {{-- Foto vendor: sampul besar + sampai empat kecil; klik membuka penampil layar penuh. --}}
    <div x-data="gallery(@js(array_map(fn ($i) => ['src' => $i['full'], 'srcset' => $i['gallery'].' '.min($i['width'], 1280).'w, '.$i['full'].' '.min($i['width'], 2048).'w', 'caption' => $i['caption'], 'width' => $i['width'], 'height' => $i['height']], $g)))">
      <div class="gallery has-img side-{{ count($side) }}">
        <button type="button" class="shot shot-main" @click="show(0)" aria-label="Lihat foto 1 dari {{ count($g) }}">
          <img src="{{ $g[0]['gallery'] }}" srcset="{{ $g[0]['card'] }} {{ min($g[0]['width'], 640) }}w, {{ $g[0]['gallery'] }} {{ min($g[0]['width'], 1280) }}w, {{ $g[0]['full'] }} {{ min($g[0]['width'], 2048) }}w" sizes="(min-width:800px) 760px, 100vw" alt="{{ $g[0]['caption'] ?: 'Foto '.$p['name'] }}" decoding="async" fetchpriority="high">
        </button>
        @if ($side)
          <div class="gal-side">
            @foreach ($side as $i => $img)
              <button type="button" class="shot shot-s" @click="show({{ $i + 1 }})" aria-label="Lihat foto {{ $i + 2 }} dari {{ count($g) }}">
                <img src="{{ $img['card'] }}" alt="{{ $img['caption'] ?: 'Foto '.$p['name'] }}" loading="lazy" decoding="async">
                @if ($loop->last && count($g) > 5)<span class="more-shot">+{{ count($g) - 5 }} foto</span>@endif
              </button>
            @endforeach
          </div>
        @endif
      </div>
      <dialog class="viewer" x-ref="dlg" aria-label="Foto {{ $p['name'] }}" @close="open = false" @keydown.left.prevent="prev()" @keydown.right.prevent="next()"
        @touchstart.passive="tx = $event.touches[0].clientX" @touchend="swipe($event.changedTouches[0].clientX)" @click.self="close()">
        <div class="viewer-bar">
          <span class="viewer-count" x-text="(i + 1) + ' / ' + items.length"></span>
          <button type="button" class="viewer-x" @click="close()" aria-label="Tutup">×</button>
        </div>
        <figure class="viewer-fig" @click.self="close()">
          <template x-if="open"><img :src="photo.src" :srcset="photo.srcset" sizes="100vw" :alt="photo.caption || @js('Foto '.$p['name'])" :width="photo.width" :height="photo.height"></template>
          <figcaption x-show="photo.caption" x-text="photo.caption"></figcaption>
        </figure>
        <template x-if="items.length > 1">
          <div>
            <button type="button" class="viewer-nav prev" @click="prev()" aria-label="Foto sebelumnya">‹</button>
            <button type="button" class="viewer-nav next" @click="next()" aria-label="Foto berikutnya">›</button>
          </div>
        </template>
      </dialog>
    </div>
@else
  <div class="gallery">
    <div class="shot shot-main">foto utama</div>
    <div class="gal-side">
      <div class="shot shot-s s1">foto</div>
      <div class="shot shot-s s2">foto</div>
      <div class="shot shot-s s3">foto</div>
      <div class="shot shot-s s4">foto<div class="more-shot">+{{ $p['photos'] - 4 }} foto</div></div>
    </div>
  </div>
@endif

  <div class="split">
    <main>

      <section class="blk">
        <p class="eyebrow">{{ $p['eyebrow'] }}</p>
@if ($p['verifiedMonth'])
        @php($words = explode(' ', $p['name']))
        @php($last = array_pop($words))
        {{-- Kata terakhir + segel tidak dipisah ke baris berbeda. --}}
        <h1 class="display vtitle">{{ $words ? implode(' ', $words).' ' : '' }}<span style="white-space:nowrap">{{ $last }}<x-verified-tick :name="$p['name']" :month="$p['verifiedMonth']" /></span></h1>
        <p class="vline">Terverifikasi Kamalan · dicek {{ $p['verifiedMonth'] }} · <button type="button" class="linkish" x-data @click="$dispatch('verified-info', { name: @js($p['name']), month: @js($p['verifiedMonth']) })">Apa artinya?</button></p>
@else
        <h1 class="display">{{ $p['name'] }}</h1>
@endif
@php($rv = \App\Support\Reviews::forVendor($p['vendorRef'], auth()->user()))
@if ($rv['summary'])
        <p class="rline"><a href="#ulasan">@if ($rv['summary']['showAvg'])<x-star /><b>{{ $rv['summary']['avg'] }}</b> · @endif{{ $rv['summary']['count'] }} ulasan</a></p>
@endif
        @if ($p['tags'])
          <div class="tags">@foreach ($p['tags'] as $t)<span class="tag">{{ $t }}</span>@endforeach</div>
        @endif
        <p class="lead">{{ $p['lead'] }}</p>
        @foreach ($p['paras'] as $para)<p>{{ $para }}</p>@endforeach

        <div class="facts">
          @foreach ($p['facts'] as [$k, $val])<div class="fact"><div class="k">{{ $k }}</div><div class="v">{{ $val }}</div></div>@endforeach
        </div>
      </section>

@if ($p['facilities'])
      <section class="blk">
        <h2 class="display">Fasilitas</h2>
        <p>{{ $p['includedNote'] }}</p>
        <ul class="incl">
          @foreach ($p['facilities'] as [$b, $rest])<li><i class="dot"></i><span><b>{{ $b }}</b>@if ($rest !== '') — {{ $rest }}@endif</span></li>@endforeach
        </ul>
      </section>
@endif

@if ($p['packages'])
      <section class="blk">
        <h2 class="display">Paket harga</h2>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:12px">
          @foreach ($p['packages'] as $pkg)
                      <div>
                        <img src="{{ $pkg['url'] }}" alt="{{ $pkg['caption'] ?: 'Paket harga' }}" loading="lazy" style="width:100%;border-radius:8px;background:#e4e4e7;cursor:pointer" decoding="async" onclick="openLightbox('{{ $pkg['url'] }}', '{{ $pkg['caption'] ?: '' }}')">
                        @if ($pkg['caption'])<p style="font-size:13px;color:#52525b;margin-top:4px;text-align:center">{{ $pkg['caption'] }}</p>@endif
                      </div>
                     @endforeach
        </div>
      </section>
@endif

{{-- Lightbox untuk gambar paket --}}
<dialog class="viewer" id="pkg-viewer" onclick="this.close()" style="justify-content:center;align-items:center;text-align:center" ontouchend="this.close()">
  <button type="button" class="viewer-x" onclick="document.getElementById('pkg-viewer').close()" aria-label="Tutup" style="position:absolute;top:12px;right:16px">×</button>
  <img id="pkg-viewer-img" style="max-width:90vw;max-height:90vh;border-radius:8px;object-fit:contain">
  <p id="pkg-viewer-cap" style="color:rgba(255,255,255,.85);font-size:14.5px;margin-top:12px;display:none"></p>
</dialog>
<script>
function openLightbox(url, caption) {
  document.getElementById('pkg-viewer-img').src = url;
  const cap = document.getElementById('pkg-viewer-cap');
  if (caption) { cap.textContent = caption; cap.style.display = ''; }
  else { cap.style.display = 'none'; }
  document.getElementById('pkg-viewer').showModal();
}
</script>

      <section class="blk">
        <h2 class="display">Lokasi</h2>
        <p>{{ $p['location'] }}</p>
        @if ($p['address'])<p class="addr-full"><b>Alamat:</b> {{ $p['address'] }}</p>@endif
        <div class="map">
          <div class="pin"></div>
          <div class="addr">{{ $p['mapLabel'] }}</div>
        </div>
      </section>

      <section class="blk">
        <h2 class="display">Pertanyaan yang sering masuk</h2>
        @foreach ($p['faqs'] as $i => $f)
          <details class="faq" @if ($i === 0) open @endif>
            <summary>{{ $f['q'] }}</summary>
            <p>{{ $f['a'] }}</p>
          </details>
        @endforeach
      </section>

      @include('pages.partials.reviews', ['rv' => $rv, 'slug' => $p['vendorRef']['slug'], 'type' => $p['type']])

    </main>

    <aside>
      <x-cta-card :cta="$p['cta']" :save-key="$p['saveKey']" :name="$p['name']" :share="$p['share']" />
    </aside>
  </div>

  @if ($p['bundles'])
    <section class="blk" style="margin-top:20px">
      <p class="eyebrow">Paket bundle</p>
      <h2 class="display">{{ $p['bundlesTitle'] }}</h2>
      <p class="blk-intro">Disusun oleh EO rekanan — satu kontak untuk semua vendor di dalamnya.</p>
      <x-row :items="$p['bundles']" cta="tint" />
    </section>
  @endif

@if ($p['similar'])
  <section class="blk" @if (! $p['bundles']) style="margin-top:20px" @endif>
    <p class="eyebrow">Serupa</p>
    <h2 class="display">{{ $p['similarTitle'] }}</h2>
    <p class="blk-intro">Kapasitas dan suasana yang mirip, sudah kami datangi juga.</p>
    <x-row :items="$p['similar']" cta="tint" :chip="false" />
  </section>
@endif

</div>
<x-mbar :mbar="$p['mbar']" />
</div>
@endsection
