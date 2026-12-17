{{-- Banner kategori (admin → Kategori → Banner). Satu foto = gambar diam; lebih dari satu = carousel heroCarousel seperti beranda. --}}
@php($n = count($slides))
<div class="cat-banner{{ $n > 1 ? ' multi' : '' }}" wire:ignore data-category-banner
  @if ($n > 1) x-data="heroCarousel({{ $n }}, {{ $interval }})"
  @mouseenter="pause(true)" @mouseleave="pause(false)" @focusin="pause(true)" @focusout="pause(false)"
  @touchstart.passive="tx = $event.touches[0].clientX" @touchend="swipe($event.changedTouches[0].clientX)"
  @keydown.left.prevent="prev()" @keydown.right.prevent="next()" role="region" aria-roledescription="carousel" aria-label="Foto kategori" @endif>
  @foreach ($slides as $i => $s)
    <img class="hero-img{{ $i === 0 ? ' on' : '' }}" src="{{ $s['url'] }}" alt="{{ $s['alt'] }}" decoding="async"
      @if ($i === 0) fetchpriority="high" @else loading="lazy" @endif
      @if ($n > 1) :class="{ on: i === {{ $i }} }" :aria-hidden="i !== {{ $i }}" @endif>
  @endforeach
  @if ($n > 1)
    <button type="button" class="hero-nav prev" @click="prev()" aria-label="Foto sebelumnya">‹</button>
    <button type="button" class="hero-nav next" @click="next()" aria-label="Foto berikutnya">›</button>
    <div class="hero-dots">
      @foreach ($slides as $i => $s)
        <button type="button" @click="go({{ $i }})" :aria-current="i === {{ $i }}" aria-current="{{ $i === 0 ? 'true' : 'false' }}" aria-label="Foto {{ $i + 1 }} dari {{ $n }}"></button>
      @endforeach
    </div>
  @endif
</div>
