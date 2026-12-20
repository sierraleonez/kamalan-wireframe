@extends('layouts.site')
@section('content')
<div class="shell">
  {{-- cat kosong = halaman semua vendor /{type}/vendor (kategori & area ada di query string). --}}
  <livewire:listing :type="$p['type']" :cat="$p['cat'] ?? ''" :area="$p['area']" />
</div>
@endsection
