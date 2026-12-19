{{-- Pratinjau satu gambar paket di repeater admin. --}}
@php($pkg = $getRecord())
@if ($pkg)
  <div style="display:flex;flex-direction:column;gap:6px">
    <img src="{{ $pkg->url() }}" alt="" loading="lazy" style="width:100%;aspect-ratio:4/3;object-fit:contain;border-radius:8px;background:#e4e4e7">
    @if ($pkg->caption)<span style="font-size:12px;color:#52525b;text-align:center">{{ $pkg->caption }}</span>@endif
  </div>
@endif
