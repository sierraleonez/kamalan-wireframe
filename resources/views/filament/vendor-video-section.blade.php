{{-- Bagian "Video" di form vendor (V2). Satu komponen untuk halaman create dan edit; lihat vendor-video-script. --}}
@php
    /** @var \Filament\Schemas\Components\ViewField $field */
    $livewire = $livewire ?? $this ?? null;   // $this = halaman Filament (CreateVendor / EditVendor)
    $isEdit = ($operation ?? 'create') === 'edit' && $livewire?->record;
    $cfg = [
        'mode' => $isEdit ? 'edit' : 'create',
        'vendorId' => $isEdit ? $livewire->record->getKey() : null,
        'uploadToken' => $isEdit ? '' : (string) ($livewire->uploadToken ?? ''),
        'existing' => $livewire ? ($isEdit ? $livewire->videos() : $livewire->pendingVideos()) : [],
        'accept' => array_values((array) config('media.video.mime')),
        'maxBytes' => (int) config('media.video.max_bytes'),
        'maxPerVendor' => (int) config('media.video.max_per_vendor'),
        'maxSeconds' => (int) config('media.video.max_seconds'),
        'partSize' => (int) config('media.video.part_size'),
    ];
@endphp
<div
    class="kv-videos"
    x-data="vendorVideos(@js($cfg))"
    data-mode="{{ $cfg['mode'] }}"
    data-busy="false"
    x-bind:data-busy="busy ? 'true' : 'false'"
    data-testid="vendor-videos"
    x-on:keydown.escape.window="if (confirmingId !== null) cancelRemove()"
>
    <style>
        .kv-videos{display:flex;flex-direction:column;gap:12px;font-size:14px}
        .kv-videos .kv-drop{border:1px dashed #cbd5e1;border-radius:10px;padding:18px;text-align:center;color:#475569;background:#f8fafc;transition:border-color .12s,background-color .12s}
        .kv-videos .kv-drop.is-dragging{border:2px solid #022A5B;background:#eff6ff;color:#022A5B}
        .kv-videos .kv-drop input{display:block;margin:8px auto 0}
        .kv-videos .kv-meta{color:#64748b;font-size:12px}
        .kv-videos .kv-err{color:#b91c1c;background:#fef2f2;border:1px solid #fecaca;border-radius:8px;padding:8px 10px}
        .kv-videos .kv-busy{color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:8px;padding:8px 10px;font-weight:600}
        .kv-videos .kv-row{display:grid;grid-template-columns:96px 1fr auto;gap:12px;align-items:center;border:1px solid #e4e4e7;border-radius:10px;padding:10px;background:#fff}
        .kv-videos .kv-thumb{width:96px;height:64px;border-radius:8px;background:#0f172a;color:#e2e8f0;display:flex;align-items:center;justify-content:center;font-size:12px;text-align:center;overflow:hidden;position:relative}
        .kv-videos .kv-thumb img{width:100%;height:100%;object-fit:cover}
        .kv-videos .kv-bar{height:6px;border-radius:999px;background:#e4e4e7;overflow:hidden;margin-top:6px}
        .kv-videos .kv-bar > i{display:block;height:100%;background:#022A5B}
        .kv-videos .vst{display:inline-block;font-size:12px;font-weight:600;border-radius:999px;padding:2px 8px}
        .kv-videos .kv-bar.is-indet > i{width:35%;animation:kv-indet 1.1s ease-in-out infinite}
        @keyframes kv-indet{0%{margin-left:-35%}100%{margin-left:100%}}
        .kv-videos .vst-check{background:#f1f5f9;color:#334155}
        .kv-videos .kv-confirm{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-top:8px;padding:8px 10px;border:1px solid #fecaca;background:#fef2f2;border-radius:8px;color:#7f1d1d;font-size:13px}
        .kv-videos .kv-confirm button{border:1px solid #d4d4d8;background:#fff;color:#27272a;border-radius:6px;padding:3px 10px;font-size:12px;font-weight:600;cursor:pointer}
        .kv-videos .kv-confirm button.is-danger{background:#dc2626;border-color:#dc2626;color:#fff}
        .kv-videos .kv-confirm button:focus-visible{outline:2px solid #022A5B;outline-offset:2px}
        .kv-videos .vst-up{background:#dbeafe;color:#1e40af}
        .kv-videos .vst-proc{background:#fef3c7;color:#92400e}
        .kv-videos .vst-ready{background:#dcfce7;color:#166534}
        .kv-videos .vst-failed{background:#fee2e2;color:#991b1b}
        .kv-videos .kv-actions{display:flex;gap:6px;flex-wrap:wrap;justify-content:flex-end}
        .kv-videos .kv-actions button{border:1px solid #d4d4d8;background:#fff;border-radius:6px;padding:3px 8px;font-size:12px;cursor:pointer}
        .kv-videos .kv-actions button:disabled{opacity:.4;cursor:default}
        .kv-videos .kv-cap{width:100%;border:1px solid #d4d4d8;border-radius:6px;padding:5px 8px;margin-top:6px}
        .kv-videos .kv-empty{color:#64748b;font-size:13px}
    </style>

    {{-- Peringatan saat Simpan ditahan (disalin ke samping tombol Simpan oleh vendor-video-script). --}}
    <div class="kv-busy" x-show="busy" x-text="busyMessage" data-testid="video-busy" data-busy-label="Tunggu unggahan video selesai" x-cloak></div>

    <div
        class="kv-drop"
        x-bind:class="dragging ? 'is-dragging' : ''"
        x-on:dragenter.prevent="enterDrag($event)"
        x-on:dragover.prevent="enterDrag($event)"
        x-on:dragleave="leaveDrag($event)"
        x-on:drop.prevent="dropFiles($event)"
        data-testid="video-drop"
    >
        <div><strong>Tambah video</strong> — <span x-text="dragging ? 'Lepaskan untuk mengunggah' : 'Seret video ke sini atau pilih file'">Seret video ke sini atau pilih file</span>. MP4 atau WebM; maks. {{ $cfg['maxPerVendor'] }} video per vendor, {{ \App\Support\VendorVideoUploads::mbLabel($cfg['maxBytes']) }} per file, durasi maks. {{ $cfg['maxSeconds'] }} detik.</div>
        <input type="file" accept="{{ implode(',', $cfg['accept']) }}" multiple data-testid="video-input" x-on:change="pick($event)">
        <div class="kv-meta">Unggahan langsung ke penyimpanan privat. Video diperiksa dan sampulnya dibuat di browser sebelum diunggah.</div>
    </div>

    <div class="kv-err" x-show="error" x-text="error" data-testid="video-error" x-cloak></div>

    {{-- Unggahan yang sedang berjalan / gagal di browser ini --}}
    <template x-for="u in uploads" :key="u.localId">
        <div class="kv-row" data-testid="video-upload" x-bind:data-status="u.status">
            <div class="kv-thumb">Video</div>
            <div>
                <div>
                    <span class="vst" x-bind:class="u.status === 'failed' ? 'vst-failed' : (u.status === 'checking' ? 'vst-check' : 'vst-up')" x-text="u.status === 'failed' ? 'Gagal' : (u.status === 'checking' ? 'Memeriksa video…' : ('Mengunggah ' + u.pct + '%'))" data-testid="video-upload-status"></span>
                    <span class="kv-meta" x-text="u.name"></span>
                    <span class="kv-err" style="display:inline-block;margin-left:6px;padding:1px 6px" x-show="u.error" x-text="u.error"></span>
                </div>
                <div class="kv-bar" x-bind:class="u.status === 'checking' ? 'is-indet' : ''" x-show="u.status !== 'failed'" x-bind:data-indeterminate="u.status === 'checking' ? 'true' : 'false'" data-testid="video-upload-bar"><i x-bind:style="u.status === 'checking' ? '' : 'width:' + u.pct + '%'"></i></div>
            </div>
            <div class="kv-actions">
                <button type="button" x-show="u.status === 'uploading' || u.status === 'checking'" x-on:click="cancel(u)" data-testid="video-cancel">Batalkan</button>
            </div>
        </div>
    </template>

    {{-- Baris resmi dari server (edit: semua video vendor; create: yang sudah selesai diunggah) --}}
    <template x-if="existing.length === 0 && uploads.length === 0">
        <div class="kv-empty">Belum ada video.</div>
    </template>
    <template x-for="(v, i) in existing" :key="v.id">
        <div class="kv-row" data-testid="video-row" x-bind:data-status="v.status" x-bind:data-id="v.id">
            <div class="kv-thumb">
                <template x-if="v.status === 'ready' && v.poster_url"><img x-bind:src="v.poster_url" alt=""></template>
                <template x-if="v.status === 'ready' && !v.poster_url"><span data-testid="video-poster-placeholder">▶ Sampul</span></template>
                <template x-if="v.status === 'failed'"><span>Gagal</span></template>
            </div>
            <div>
                <div>
                    <span class="vst" x-bind:class="statusClass(v)" x-text="statusText(v)" data-testid="video-status"></span>
                    <span class="kv-err" style="display:inline-block;margin-left:6px;padding:1px 6px" x-show="v.status === 'failed' && v.error" x-text="v.error" data-testid="video-reason"></span>
                </div>
                <div class="kv-confirm" role="group" aria-label="Konfirmasi hapus video" data-testid="video-confirm" x-show="confirmingId === v.id" x-cloak>
                    <span>Hapus video ini? Video akan dihapus dari halaman vendor.</span>
                    <button type="button" class="is-danger" x-on:click="remove(v.id)" data-testid="video-delete-confirm">Hapus</button>
                    <button type="button" x-on:click="cancelRemove()" data-testid="video-delete-cancel">Batal</button>
                </div>
                <input type="text" class="kv-cap" maxlength="160" placeholder="Keterangan video (mis. Suasana resepsi)" x-model="v.caption" x-on:change="saveCaption(v)" x-on:blur="saveCaption(v)" data-testid="video-caption">
            </div>
            <div class="kv-actions">
                <button type="button" x-on:click="move(v.id, 'up')" x-bind:disabled="i === 0" title="Naikkan" data-testid="video-up">↑</button>
                <button type="button" x-on:click="move(v.id, 'down')" x-bind:disabled="i === existing.length - 1" title="Turunkan" data-testid="video-down">↓</button>
                <button type="button" x-on:click="askRemove(v.id)" x-show="confirmingId !== v.id" data-testid="video-delete">Hapus</button>
            </div>
        </div>
    </template>
</div>
