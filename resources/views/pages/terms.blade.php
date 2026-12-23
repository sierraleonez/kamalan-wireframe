@extends('layouts.site')
@section('content')
<div class="shell plain">
  <p class="eyebrow">Syarat &amp; ketentuan</p>
  <h1 class="display">Syarat &amp; ketentuan</h1>
  @if ($p['updated'])
  <p class="muted">Terakhir diperbarui: <time datetime="{{ $p['updated_iso'] }}">{{ $p['updated'] }}</time></p>
  @endif
  <div class="prose" style="max-width:62ch">
    {!! $p['body'] !!}
  </div>
</div>
@endsection
