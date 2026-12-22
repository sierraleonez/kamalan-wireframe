@props(['name'])
@php($d = \App\Catalog\Icons::path($name))
<svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="#022A5B" stroke-width="2" aria-hidden="true"><path d="{{ $d }}"/></svg>
