@php($s = \App\Support\VendorStats::for($getRecord()))
<div style="display:flex;flex-direction:column;gap:14px">
  @if (! $s['umami'])
    <p style="margin:0;font-size:13px;color:#71717a">Kunjungan dan simpan dari Umami tampil setelah UMAMI_URL, UMAMI_WEBSITE_ID, UMAMI_USERNAME dan UMAMI_PASSWORD diisi di .env. Klik WhatsApp sudah dihitung.</p>
  @elseif (! $s['umamiOk'])
    <p style="margin:0;font-size:13px;color:#b45309">Umami belum bisa dihubungi; angka kunjungan dan simpan belum tampil. Klik WhatsApp tetap dihitung.</p>
  @endif
  <div style="overflow-x:auto">
    <table style="width:100%;border-collapse:collapse;font-size:14px">
      <thead><tr style="text-align:left;color:#71717a;font-size:12px"><th style="padding:6px 8px"></th>@foreach ($s['ranges'] as $d => $r)<th style="padding:6px 8px">{{ $d }} hari</th>@endforeach</tr></thead>
      <tbody>
        @foreach (['views' => 'Kunjungan halaman', 'clicks' => 'Klik WhatsApp', 'rate' => 'Klik per kunjungan', 'saves' => 'Disimpan (♡)'] as $k => $label)
          <tr style="border-top:1px solid #e4e4e7"><th style="padding:8px;text-align:left;font-weight:500">{{ $label }}</th>
            @foreach ($s['ranges'] as $r)<td style="padding:8px;font-variant-numeric:tabular-nums">{{ $r[$k] === null ? '—' : ($k === 'rate' ? str_replace('.', ',', $r[$k]).'%' : number_format($r[$k], 0, ',', '.')) }}</td>@endforeach
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
  @if ($s['placements'])
    <div style="font-size:13px;color:#3f3f46"><b>Klik WhatsApp 30 hari, dari mana:</b>
      @foreach ($s['placements'] as $p){{ $p['label'] }} {{ $p['n'] }}@if (! $loop->last) · @endif @endforeach</div>
  @endif
</div>
