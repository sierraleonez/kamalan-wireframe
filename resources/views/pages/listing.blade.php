@extends('layouts.site')
@section('content')
<div class="shell">
  {{-- cat kosong = halaman semua vendor /{type}/vendor (kategori & area ada di query string). --}}
  {{-- $p['area'] di Pages::listing berisi daftar area terpilih ("a,b" saat beberapa area);
       halaman pendarat /{type}/{cat}/{area} selalu satu area (segmen URL). --}}
  {{-- Halaman semua vendor (all) selalu mount komponen dengan cat='' — kategori terpilihnya
       (?kategori=) dibaca komponennya sendiri dari query string, bukan dianggap halaman kategori. --}}
  <livewire:listing :type="$p['type']" :cat="$p['all'] ? '' : ($p['cat'] ?? '')" :area="$p['landing']" />
</div>
@endsection
