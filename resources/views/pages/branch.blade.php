@extends('layouts.site')
@section('content')
<div class="shell branch-head">
  <x-crumb :items="$p['crumb']" />
  <div class="list-head">
    <p class="eyebrow">{{ $p['eyebrow'] }}</p>
    <h1 class="display">{{ $p['h1'] }}</h1>
    <p class="lead" style="max-width:56ch">{{ $p['lead'] }}</p>
    {{-- Pencarian di hero: form GET biasa ke /{type}/vendor?q=… (jalan tanpa JS). --}}
    <form class="hsearch" method="GET" action="{{ $p['search']['action'] }}" role="search">
      <label class="sr" for="hero-q">{{ $p['search']['label'] }}</label>
      <input id="hero-q" type="search" name="q" value="" maxlength="{{ \App\Catalog\Search::MAX_LENGTH }}" placeholder="{{ $p['search']['placeholder'] }}" autocomplete="off" enterkeyhint="search">
      <button type="submit" class="btn btn-navy">Cari</button>
    </form>
  </div>
</div>

@if ($p['cats'])
<div class="shell sec">
  <x-sec-head eyebrow="Kategori" title="Temukan Vendor Pilihanmu" :more="$p['catsMore']" :more-href="$p['catsHref']" />
  <x-cats :items="$p['cats']" />
</div>
@endif

@if ($p['bundles'])
<div class="shell sec">
  <x-sec-head eyebrow="Paket bundle" :title="$p['perHead'] ? 'Biaya Sesuai Jumlah Peserta' : 'Satu Pintu untuk Semua Kebutuhan Acara'"
    :intro="$p['perHead'] ? 'Paket lengkap dari EO dan vendor pilihan mereka.' : 'Paket yang disusun EO dari vendor rekanan mereka sendiri.'" more="Semua bundle →" :more-href="'/'.$p['type'].'/bundle'" />
  <x-row :items="$p['bundles']" />
</div>
@endif

@if ($p['vendorTabs'])
{{-- Vendor pilihan: tab Semua + tiap kategori yang punya vendor. Semua panel dirender di server;
     perpindahan tab (tabVendor di resources/js/blade.js) hanya mengganti panel, judul, dan tautan. --}}
<section class="shell sec" id="vendor" x-data="tabVendor(@js($tabData = array_map(fn ($t) => ['key' => $t['key'], 'href' => $t['href'], 'more' => $t['more']], $p['vendorTabs'])), 0)">
  <div class="sec-head">
    <div>
      <p class="eyebrow">Vendor pilihan</p>
      <h2 class="display">Sudah Kami Kunjungi</h2>
    </div>
    <a class="more" wire:navigate x-bind:href="tabs[i].href" x-text="tabs[i].more" href="{{ $p['vendorTabs'][0]['href'] }}">{{ $p['vendorTabs'][0]['more'] }}</a>
  </div>
  @if (count($p['vendorTabs']) > 1)
  <div class="vtabs" role="tablist" aria-label="Kategori vendor pilihan" x-ref="list" @keydown.right.prevent="next()" @keydown.left.prevent="prev()" @keydown.home.prevent="go(0)" @keydown.end.prevent="go(tabs.length - 1)">
    @foreach ($p['vendorTabs'] as $i => $tab)
    <button type="button" class="vtab" role="tab" id="vt-{{ $tab['key'] }}" aria-controls="vp-{{ $tab['key'] }}" aria-selected="{{ $i === 0 ? 'true' : 'false' }}" tabindex="{{ $i === 0 ? '0' : '-1' }}"
      x-bind:aria-selected="i === {{ $i }} ? 'true' : 'false'" x-bind:tabindex="i === {{ $i }} ? 0 : -1" @click="go({{ $i }})">{{ $tab['label'] }}</button>
    @endforeach
  </div>
  @endif
  @foreach ($p['vendorTabs'] as $i => $tab)
  <div role="tabpanel" id="vp-{{ $tab['key'] }}" @if (count($p['vendorTabs']) > 1) aria-labelledby="vt-{{ $tab['key'] }}" @endif x-show="i === {{ $i }}" @if ($i > 0) x-cloak @endif>
    <x-row :items="$tab['cards']" :cat="true" :panel="$tab['key']" />
  </div>
  @endforeach
</section>
@endif

@if ($p['collections'])
<div class="shell sec">
  <x-sec-head eyebrow="Koleksi" title="Sudah Kami Kurasi" more="Semua koleksi →" more-href="/koleksi" />
  <x-colls :items="$p['collections']" />
</div>
@endif

<div class="shell sec branch-end">
  <x-nemu :href="$p['bandHref']" />
</div>
@endsection
