@extends('layouts.site')
@section('content')
<div class="shell">
  {{-- cat kosong = halaman semua vendor /{type}/vendor (kategori & area ada di query string). --}}
  {{-- $p['area'] di Pages::listing berisi daftar area terpilih ("a,b" saat beberapa area);
       halaman pendarat /{type}/{cat}/{area} selalu satu area (segmen URL). --}}
  <livewire:listing :type="$p['type']" :cat="$p['cat'] ?? ''" :area="$p['landing']" />
</div>
@endsection
