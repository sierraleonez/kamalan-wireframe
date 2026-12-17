{{-- Tautan kontak berbentuk ikon saja (WhatsApp, email, Instagram). Nama aksesibel = label, mis. "WhatsApp 0812…". --}}
@props(['kind', 'href', 'label'])
@php($d = [
  'wa' => 'M3.5 20.5l1.2-3.7A8.5 8.5 0 1 1 8.2 19.3zM9 8.6c0 2.9 2.5 5.4 5.4 5.4l1-1.2c.2-.2.2-.5 0-.7l-1.1-.9c-.2-.2-.5-.2-.7 0l-.5.5c-.9-.4-1.8-1.3-2.2-2.2l.5-.5c.2-.2.2-.5 0-.7l-.9-1.1c-.2-.2-.5-.2-.7 0z',
  'email' => 'M3 6h18v12H3zM3 7l9 6 9-6',
  'ig' => 'M7 3h10a4 4 0 0 1 4 4v10a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4V7a4 4 0 0 1 4-4zM12 8.5a3.5 3.5 0 1 0 0 7 3.5 3.5 0 0 0 0-7zM17.2 6.8h.01',
][$kind] ?? 'M4 4h16v16H4z')
<a class="cicon" href="{{ $href }}" aria-label="{{ $label }}" title="{{ $label }}"@if ($kind !== 'email') target="_blank" rel="noopener"@endif><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $d }}"/></svg></a>
