{{-- Beranda: kolom Acara/Kategori (kamalan-home.html). Halaman lain: kolom Wedding/Corporate (kamalan-vendor-detail.html). --}}
@props(['home' => false])
@php($f = \App\Catalog\Pages::footer())
<footer>
  <x-ribbon />
  <div class="shell">
    <div class="brand"><img class="mark" src="/brand/kamalan-mark-light.png" width="38" height="38" alt="" loading="lazy"><span><em>Kamalan</em><small>EVENT HUB</small></span></div>
    <p>Venue, catering, EO, dan hiburan di Jabodetabek.</p>
    <div class="fcols">
      @if ($home)
        <div><h5>Acara</h5>@foreach ($f['occasions'] as $a)<a href="{{ $a['href'] }}" wire:navigate>{{ $a['label'] }}</a>@endforeach</div>
        <div><h5>Kategori</h5>@foreach ($f['cats'] as $a)<a href="{{ $a['href'] }}" wire:navigate>{{ $a['label'] }}</a>@endforeach</div>
      @else
        <div><h5>Wedding</h5>@foreach ($f['wedding'] as $a)<a href="{{ $a['href'] }}" wire:navigate>{{ $a['label'] }}</a>@endforeach</div>
        <div><h5>Corporate</h5>@foreach ($f['corporate'] as $a)<a href="{{ $a['href'] }}" wire:navigate>{{ $a['label'] }}</a>@endforeach</div>
      @endif
      <div><h5>Area</h5>@foreach ($f['areas'] as $a)<a href="{{ $a['href'] }}" wire:navigate>{{ $a['label'] }}</a>@endforeach</div>
      <div><h5>Kamalan</h5>@foreach ($f['about'] as $a)<a href="{{ $a['href'] }}" wire:navigate>{{ $a['label'] }}</a>@endforeach</div>
@if ($f['contact'])
        @php([$icons, $texts] = \App\Support\SiteContact::split($f['contact']))
        <div class="fcontact"><h5>Hubungi kami</h5>
          @if ($icons)<div class="cicons">@foreach ($icons as $r)<x-contact-link :kind="$r['kind']" :href="$r['href']" :label="$r['label']" />@endforeach</div>@endif
          @foreach ($texts as $r)<span>{{ $r['label'] }}</span>@endforeach
        </div>
@endif
    </div>
  </div>
</footer>
