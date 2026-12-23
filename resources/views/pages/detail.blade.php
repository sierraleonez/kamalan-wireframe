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

@if ($p['gallery'] || $p['videos'])
    @php($g = $p['gallery'])
    @php($vs = $p['videos'])
    {{-- Tile samping = foto lalu video, paling banyak empat; tata letak (side-N) dihitung dari jumlah tile, bukan hanya foto. --}}
    @php($side = array_slice($g, 1, 4))
    @php($sideVs = array_slice($vs, 0, 4 - count($side)))
    @php($sideN = count($side) + count($sideVs))
    @php($extra = count($g) + count($vs) - 5)
    @php($videosJson = array_map(fn ($v) => ['type' => 'video', 'key' => $v['key'], 'src' => $v['src'], 'poster' => $v['poster'], 'caption' => $v['caption'], 'aria' => $v['aria'], 'duration' => $v['durationLabel']], $vs))
    {{-- Foto vendor: sampul besar + sampai empat kecil; video siap tayang menyusul setelah sampul
         di galeri & penampil. Klik membuka penampil layar penuh. --}}
    <div x-data="gallery(@js($g ? array_map(fn ($i) => ['type' => 'photo', 'src' => $i['full'], 'srcset' => $i['gallery'].' '.min($i['width'], 1280).'w, '.$i['full'].' '.min($i['width'], 2048).'w', 'caption' => $i['caption'], 'width' => $i['width'], 'height' => $i['height']], $g) : []), @js($videosJson), @js('Foto '.$p['name']), @js($p['name']))">
      <div class="gallery has-img side-{{ $sideN }}">
        @if ($g)
          <button type="button" class="shot shot-main" @click="show(0)" aria-label="Lihat foto 1 dari {{ count($g) + count($vs) }}">
            <img src="{{ $g[0]['gallery'] }}" srcset="{{ $g[0]['card'] }} {{ min($g[0]['width'], 640) }}w, {{ $g[0]['gallery'] }} {{ min($g[0]['width'], 1280) }}w, {{ $g[0]['full'] }} {{ min($g[0]['width'], 2048) }}w" sizes="(min-width:800px) 760px, 100vw" alt="{{ $g[0]['caption'] ?: 'Foto '.$p['name'] }}" decoding="async" fetchpriority="high">
          </button>
        @else
          <span class="shot shot-main">foto utama</span>
        @endif
        @if ($sideN)
          <div class="gal-side">
            @foreach ($side as $i => $img)
              <button type="button" class="shot shot-s" @click="show({{ $i + 1 }})" aria-label="{{ $loop->last && ! $sideVs && $extra > 0 ? 'Lihat semua ('.$extra.' lainnya)' : 'Lihat foto '.($i + 2).' dari '.(count($g) + count($vs)) }}">
                <img src="{{ $img['card'] }}" alt="{{ $img['caption'] ?: 'Foto '.$p['name'] }}" loading="lazy" decoding="async">
                @if ($loop->last && ! $sideVs && $extra > 0)<span class="more-shot">+{{ $extra }}</span>@endif
              </button>
            @endforeach
            @foreach ($sideVs as $j => $v)
              <button type="button" class="shot shot-s shot-video" @click="show({{ count($g) + $j }})" aria-label="{{ $loop->last && $extra > 0 ? 'Lihat semua ('.$extra.' lainnya)' : $v['aria'] }}" data-video-tile="{{ $v['id'] }}">
                @if ($v['poster'])<img src="{{ $v['poster'] }}" alt="" loading="lazy" decoding="async" onerror="this.remove()">@endif
                <span class="play-badge" aria-hidden="true">▶</span>
                @if ($v['durationLabel'])<span class="video-dur" aria-hidden="true">{{ $v['durationLabel'] }}</span>@endif
                @if ($loop->last && $extra > 0)<span class="more-shot">+{{ $extra }}</span>@endif
              </button>
            @endforeach
          </div>
        @endif
        @if ($vs)
          <button type="button" class="video-chip" @click="show({{ count($g) }})" aria-label="Putar video ({{ count($vs) }})" data-testid="video-chip">▶ Video</button>
        @endif
      </div>
      <dialog class="viewer" x-ref="dlg" aria-label="Foto {{ $p['name'] }}" @close="open = false" @keydown.left.prevent="prev()" @keydown.right.prevent="next()"
        @touchstart.passive="tx = $event.touches[0].clientX" @touchend="swipe($event.changedTouches[0].clientX)" @click.self="close()">
        <div class="viewer-bar">
          <span class="viewer-count" x-text="(i + 1) + ' / ' + items.length"></span>
          <button type="button" class="viewer-x" @click="close()" aria-label="Tutup">×</button>
        </div>
        <figure class="viewer-fig" @click.self="close()">
          <template x-if="open && photo && photo.type === 'photo'"><img :src="photo.src" :srcset="photo.srcset" sizes="100vw" :alt="photo.caption || photoAlt" :width="photo.width" :height="photo.height"></template>
          <template x-if="open && photo && photo.type === 'video'">
            <video class="viewer-video" controls playsinline preload="none" controlslist="nodownload" :poster="photo.poster || undefined" :src="photo.src" :aria-label="photo.aria" :data-video-id="photo.key" x-ref="video"
              x-on:play="onlyOne($event.target)" x-on:click.stop></video>
          </template>
          <figcaption x-show="photo && photo.caption" x-text="photo && photo.caption"></figcaption>
        </figure>
        <template x-if="items.length > 1">
          <div>
            <button type="button" class="viewer-nav prev" @click="prev()" aria-label="Sebelumnya">‹</button>
            <button type="button" class="viewer-nav next" @click="next()" aria-label="Berikutnya">›</button>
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
      <div class="shot shot-s s4">foto<div class="more-shot">+{{ $p['photos'] - 4 }}</div></div>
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
@if ($p['hasWriteup'])
        <p class="lead">{{ $p['lead'] }}</p>
        @foreach ($p['paras'] as $para)<p>{{ $para }}</p>@endforeach
@endif

        @if ($p['facts'])
        <div class="facts" data-n="{{ count($p['facts']) }}">
          @foreach ($p['facts'] as [$k, $val])<div class="fact"><div class="k">{{ $k }}</div><div class="v">{{ $val }}</div></div>@endforeach
        </div>
        @endif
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
      @php($pkgs = $p['packages'])
      {{-- Paket harga: petak gambar berukuran sama; klik membuka penampil layar penuh (geser & cubit zoom). --}}
      <section class="blk" x-data="packageViewer(@js($pkgs))" @keydown.left.prevent="prev()" @keydown.right.prevent="next()">
        <h2 class="display">Paket harga</h2>
        <div class="pkg-grid">
          @foreach ($pkgs as $i => $pkg)
            <figure class="pkg-cell">
              <button type="button" class="pkg-tile" @click="show({{ $i }})" aria-label="Lihat paket harga {{ $i + 1 }} dari {{ count($pkgs) }}{{ $pkg['caption'] ? ': '.$pkg['caption'] : '' }}">
                <img src="{{ $pkg['url'] }}" alt="{{ $pkg['caption'] ?: 'Paket harga '.($i + 1) }}" loading="lazy" decoding="async">
              </button>
              @if ($pkg['caption'])<figcaption class="pkg-cap">{{ $pkg['caption'] }}</figcaption>@endif
            </figure>
          @endforeach
        </div>
        <dialog class="viewer pkg-viewer" x-ref="dlg" aria-label="Paket harga" @close="reset()" @click.self="close()">
          <div class="viewer-bar">
            @if (count($pkgs) > 1)
              <span class="viewer-count" x-text="(i + 1) + ' / ' + items.length"></span>
            @else
              <span></span>
            @endif
            <button type="button" class="viewer-x" @click="close()" aria-label="Tutup">×</button>
          </div>
          <figure class="viewer-fig pkg-fig" x-ref="fig" @click.self="close()"
            @touchstart="start($event)" @touchmove.prevent="move($event)" @touchend="end($event)" @touchcancel="end($event)">
            <template x-if="items.length"><img x-ref="img" :src="photo.url" :alt="photo.caption || 'Paket harga'" draggable="false"
              :style="'transform:translate(' + x + 'px,' + y + 'px) scale(' + scale + ')'" :class="{ zoomed: scale > 1 }" @dblclick="scale = scale > 1 ? 1 : 2, x = 0, y = 0"></template>
            <figcaption x-show="photo.caption" x-text="photo.caption"></figcaption>
          </figure>
          @if (count($pkgs) > 1)
            <button type="button" class="viewer-nav prev" @click="prev()" aria-label="Paket sebelumnya">‹</button>
            <button type="button" class="viewer-nav next" @click="next()" aria-label="Paket berikutnya">›</button>
          @endif
        </dialog>
      </section>
@endif

      <section class="blk">
        <h2 class="display">Lokasi</h2>
        <p>{{ $p['location'] }}</p>
        @if ($p['address'])<p class="addr-full"><b>Alamat:</b> {{ $p['address'] }}</p>@endif
        <div class="map">
          <div class="pin"></div>
          <div class="addr">{{ $p['mapLabel'] }}</div>
        </div>
      </section>

@if ($p['faqs'])
      <section class="blk">
        <h2 class="display">Pertanyaan yang sering masuk</h2>
        @foreach ($p['faqs'] as $i => $f)
          <details class="faq" @if ($i === 0) open @endif>
            <summary>{{ $f['q'] }}</summary>
            <p>{{ $f['a'] }}</p>
          </details>
        @endforeach
      </section>
@endif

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
