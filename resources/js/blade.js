// Livewire (dengan Alpine) di-bundle manual lewat Vite.
import { Livewire, Alpine } from '../../vendor/livewire/livewire/dist/livewire.esm';
import { registerListingFeed, makeListingUrl, makeListingRoot } from './listing-feed';
// Pencarian global didaftarkan saat Alpine mulai (alpine:init) — dengan cara yang sama seperti yang
// diharapkan Livewire; didaftarkan sebelum Livewire.start juga boleh, ini hanya lebih aman.


function read(key, fallback) {
    try {
        const v = localStorage.getItem(key);
        return v ? JSON.parse(v) : fallback;
    } catch (e) {
        return fallback;
    }
}
function write(key, value) {
    try {
        localStorage.setItem(key, JSON.stringify(value));
    } catch (e) {
        /* browser memblokir penyimpanan: tetap jalan tanpa simpan */
    }
}

// Analitik Umami (kalau skripnya dipasang; admin tidak). Tanpa data pribadi: hanya kode/slug vendor,
// jenis acara, dan tempat tombol.
function track(name, data = {}) {
    try {
        if (window.umami) window.umami.track(name, data);
    } catch (e) {
        /* analitik tidak boleh mengganggu situs */
    }
}
const slugOf = (key) => String(key || '').split(':')[2] || '';

// Setiap tombol WhatsApp lewat /go/{ref}?t=&p=: satu pendengar untuk semuanya.
document.addEventListener('click', (e) => {
    const a = e.target.closest && e.target.closest('a[href*="/go/"]');
    if (!a) return;
    const u = new URL(a.href, location.href);
    track('whatsapp', { ref: u.pathname.split('/go/')[1] || '', occasion: u.searchParams.get('t') || '', placement: u.searchParams.get('p') || '', page: location.pathname });
}, true);

// ♡ Tersimpan: kunci "v:<jenis>:<slug>" atau "b:<jenis>:<slug>", sama dengan prototipe.
// Dengan akun (ACCOUNTS=true, ada #account-state di halaman): simpanan & catatan di server, tamu yang
// menekan ♡ diajak masuk. Tanpa akun: seperti dulu, di localStorage browser ini.
const accountEl = document.getElementById('account-state');
const account = accountEl ? JSON.parse(accountEl.textContent) : null;
const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content;
async function api(path, body) {
    const res = await fetch(path, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf() },
        body: JSON.stringify(body),
    });
    if (!res.ok) throw new Error(res.status);
    return res.json();
}

Alpine.store('saved', {
    accounts: !!account,
    signedIn: !!(account && account.in),
    keys: account ? (account.keys || []) : read('eh_saved', []),
    notes: account ? (account.notes || {}) : read('eh_item_notes', {}),
    imported: 0,
    init() {
        if (!this.signedIn) return;
        // Simpanan lama di browser (sebelum ada akun) pindah ke akun sekali, lalu dihapus dari browser.
        const old = read('eh_saved', []);
        if (old.length) {
            api('/akun/impor', { keys: old, notes: read('eh_item_notes', {}) })
                .then((st) => {
                    this.imported = st.keys.length - this.keys.length;
                    this.keys = st.keys;
                    this.notes = st.notes;
                    write('eh_saved', []);
                    write('eh_item_notes', {});
                    try { sessionStorage.setItem('eh_imported', String(this.imported)); } catch (e) { /* tanpa pemberitahuan */ }
                })
                .catch(() => {});
        }
    },
    has(key) {
        return this.keys.includes(key);
    },
    sync(key, on) {
        if (!this.accounts) return write('eh_saved', this.keys);
        api('/akun/simpan', { key, on }).then((st) => (this.keys = st.keys)).catch(() => {
            this.keys = on ? this.keys.filter((k) => k !== key) : [...this.keys, key];   // kembalikan kalau gagal
        });
    },
    toggle(key) {
        if (this.accounts && !this.signedIn) {
            track('login_prompt', { vendor: slugOf(key) });
            window.dispatchEvent(new CustomEvent('login-prompt', { detail: { key } }));
            return;
        }
        const on = !this.has(key);
        track(on ? 'save' : 'unsave', { vendor: slugOf(key), kind: key.startsWith('b:') ? 'bundle' : 'vendor' });
        this.keys = on ? [...this.keys, key] : this.keys.filter((k) => k !== key);
        this.sync(key, on);
    },
    remove(key) {
        if (!this.has(key)) return;
        this.keys = this.keys.filter((k) => k !== key);
        this.sync(key, false);
    },
    clear() {
        this.keys = [];
        if (this.accounts) api('/akun/hapus-semua', {}).catch(() => {});
        else write('eh_saved', []);
    },
    note(key) {
        return this.notes[key] || '';
    },
    setNote(key, value) {
        this.notes[key] = value;
        if (!this.accounts) return write('eh_item_notes', this.notes);
        clearTimeout(this._noteTimers?.[key]);
        this._noteTimers = { ...(this._noteTimers || {}), [key]: setTimeout(() => api('/akun/catatan', { key, note: value }).catch(() => {}), 600) };
    },
    get count() {
        return this.keys.length;
    },
});

// Foto ulasan dikecilkan di browser sebelum dikirim (maks. 2000 px, JPEG): unggahan dari HP jadi
// cepat, dan metadata seperti lokasi GPS ikut terbuang. Server mengubahnya lagi jadi WebP.
async function shrinkPhoto(file, max = 2000) {
    const bmp = await createImageBitmap(file);
    const scale = Math.min(1, max / Math.max(bmp.width, bmp.height));
    const c = document.createElement('canvas');
    c.width = Math.round(bmp.width * scale);
    c.height = Math.round(bmp.height * scale);
    c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
    bmp.close?.();
    const blob = await new Promise((ok) => c.toBlob(ok, 'image/jpeg', 0.86));
    if (!blob) throw new Error('encode');
    return new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' });
}

// Form ulasan: foto yang sudah ada (bisa dihapus) + foto baru (pratinjau, dikirim lewat input tersembunyi).
Alpine.data('reviewPhotos', (existing, max) => ({
    existing: existing.map((p) => ({ ...p, removed: false })),
    added: [],
    busy: 0,
    error: '',
    get count() {
        return this.existing.filter((p) => !p.removed).length + this.added.length + this.busy;
    },
    async pick(e) {
        this.error = '';
        for (const file of [...e.target.files]) {
            if (this.count >= max) {
                this.error = 'Maksimal ' + max + ' foto per ulasan.';
                break;
            }
            this.busy++;
            try {
                const small = await shrinkPhoto(file);
                this.added.push({ url: URL.createObjectURL(small), file: small });
            } catch (err) {
                this.error = 'Foto "' + file.name + '" tidak bisa dibaca. Pakai JPG, PNG, atau WebP.';
            }
            this.busy--;
        }
        e.target.value = '';
        this.sync();
    },
    drop(i) {
        URL.revokeObjectURL(this.added[i].url);
        this.added.splice(i, 1);
        this.sync();
    },
    sync() {
        const dt = new DataTransfer();
        this.added.forEach((a) => dt.items.add(a.file));
        this.$refs.files.files = dt.files;
    },
}));

// Halaman vendor: daftar ulasan, disaring per jenis acara dan diurutkan di browser.
Alpine.data('reviewList', (items) => ({
    items,
    occ: '',
    withPhotos: false,
    sort: 'new',
    limit: 3,
    get filtered() {
        const list = this.items.filter((r) => (!this.occ || r.occ === this.occ) && (!this.withPhotos || r.photos.length));
        const by = { new: (a, b) => b.at - a.at, high: (a, b) => b.rating - a.rating || b.at - a.at, low: (a, b) => a.rating - b.rating || b.at - a.at };
        return [...list].sort(by[this.sort]);
    },
    get visible() {
        return this.filtered.slice(0, this.limit);
    },
}));

// "Apa artinya Verified?": dibuka dari centang di kartu / judul vendor.
Alpine.data('verifiedInfo', () => ({
    name: null,
    month: null,
    show(d) {
        track('verified_info', { vendor: d.name || '' });
        this.name = d.name || null;
        this.month = d.month || null;
        this.$refs.dlg.showModal();
    },
    close() {
        this.$refs.dlg.close();
    },
}));

// Ajakan masuk untuk tamu yang menekan ♡ (bottom sheet di HP, kotak di tengah di desktop).
// Setelah masuk, pengunjung kembali ke halaman ini dan vendornya langsung tersimpan.
Alpine.data('loginPrompt', () => ({
    key: null,
    show(detail) {
        this.key = detail.key;
        this.$refs.dlg.showModal();
    },
    close() {
        this.$refs.dlg.close();
    },
    href(base) {
        const q = new URLSearchParams({ next: location.pathname + location.search });
        if (this.key) q.set('save', this.key);
        return base + '?' + q.toString();
    },
}));

// Halaman tersimpan: tabel banding dari /tersimpan/data, catatan pribadi, antrean kontak.
Alpine.data('savedPage', () => ({
    items: [],
    loading: true,
    queue: null,
    confirming: false,
    init() {
        this.load();
        this.$watch('$store.saved.keys', () => this.load());
    },
    async load() {
        const keys = Alpine.store('saved').keys;
        if (!keys.length) {
            this.items = [];
            this.loading = false;
            return;
        }
        try {
            const res = await fetch('/tersimpan/data?keys=' + encodeURIComponent(keys.join(',')), { headers: { Accept: 'application/json' } });
            this.items = (await res.json()).items;
        } catch (e) {
            this.items = [];
        }
        this.loading = false;
    },
    get imported() {
        try { return Number(sessionStorage.getItem('eh_imported')) || Alpine.store('saved').imported; } catch (e) { return Alpine.store('saved').imported; }
    },
    note(key) {
        return Alpine.store('saved').note(key);
    },
    setNote(key, value) {
        Alpine.store('saved').setNote(key, value);
    },
    remove(key) {
        Alpine.store('saved').remove(key);
        this.queue = null;
    },
    get current() {
        return this.queue === null || this.queue >= this.items.length ? this.items[0] : this.items[this.queue];
    },
    get queueLabel() {
        if (this.queue === null) return 'Hubungi semua satu per satu';
        if (this.queue >= this.items.length) return 'Selesai. Mulai lagi dari awal';
        return 'Lanjut ke ' + this.items[this.queue].name + ' (' + (this.queue + 1) + '/' + this.items.length + ')';
    },
    advance() {
        this.queue = this.queue === null || this.queue >= this.items.length ? 1 : this.queue + 1;
    },
    clearAll() {
        Alpine.store('saved').clear();
        this.confirming = false;
        this.queue = null;
    },
}));

// Bagikan halaman: sheet bawaan HP (navigator.share) bila ada, selain itu popover
// dengan WhatsApp, salin tautan, dan kolom tautan untuk disalin manual. Di halaman vendor,
// URL mengikuti tab jenis acara yang aktif (occUrl dari occasionPage).
Alpine.data('shareButton', (share) => ({
    base: share,
    open: false,
    copied: false,
    get shareUrl() {
        return this.occUrl || this.base.url;
    },
    get shareWa() {
        return 'https://wa.me/?text=' + encodeURIComponent(this.base.text + ' ' + this.shareUrl);
    },
    async start() {
        track('share', { page: location.pathname });
        if (navigator.share) {
            try {
                await navigator.share({ title: this.base.title, text: this.base.text, url: this.shareUrl });
                return;
            } catch (e) {
                if (e && e.name === 'AbortError') return;
            }
        }
        this.open = !this.open;
    },
    async copy() {
        try {
            await navigator.clipboard.writeText(this.shareUrl);
            this.copied = true;
            setTimeout(() => (this.copied = false), 2000);
        } catch (e) {
            this.$refs.url.focus();
            this.$refs.url.select();
        }
    },
}));

// Halaman jenis acara: tab "Vendor pilihan" (Semua + per kategori). Panel dirender di server;
// di sini hanya status tab aktif (aria-selected/tabindex/panel) dan tautan "Semua … →" di judul.
// Panah kiri/kanan, Home/End, dan klik memilih tab; fokus ikut pindah ke tab yang dipilih.
Alpine.data('tabVendor', (tabs, start = 0) => ({
    tabs: tabs.map((t, i) => ({ ...t, i })),
    i: start,
    go(n) {
        const last = this.tabs.length - 1;
        this.i = Math.max(0, Math.min(last, n));
        this.$nextTick(() => {
            const el = this.$el.querySelector('#vt-' + this.tabs[this.i].key);
            if (el) el.focus();
        });
    },
    prev() {
        this.go((this.i - 1 + this.tabs.length) % this.tabs.length);
    },
    next() {
        this.go((this.i + 1) % this.tabs.length);
    },
}));

// Halaman vendor: tab jenis acara. Mengganti tab juga mengganti URL (replaceState),
// breadcrumb, frasa di pratinjau pesan, tautan WhatsApp, dan URL bagikan.
Alpine.data('occasionPage', (cfg) => ({
    occ: cfg.active,
    list: cfg.occasions,
    get cur() {
        return this.list.find((o) => o.slug === this.occ) || null;
    },
    get wa() {
        return this.cur ? this.cur.wa : cfg.wa;
    },
    get phrase() {
        return this.cur ? this.cur.phrase : cfg.phrase;
    },
    get occUrl() {
        return this.cur ? this.cur.url : null;
    },
    select(slug) {
        this.occ = slug;
        if (this.cur) history.replaceState(history.state, '', this.cur.href);
    },
}));

// Beranda: carousel foto hero. Berhenti saat kursor/fokus di atasnya dan saat tab tidak terlihat;
// tanpa pergantian otomatis kalau pengunjung meminta animasi dikurangi.
Alpine.data('heroCarousel', (count, seconds) => ({
    i: 0,
    tx: null,
    held: false,
    timer: null,
    init() {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        this.timer = setInterval(() => {
            if (!this.held && !document.hidden) this.i = (this.i + 1) % count;
        }, seconds * 1000);
    },
    destroy() {
        clearInterval(this.timer);
    },
    pause(on) {
        this.held = on;
    },
    go(n) {
        this.i = (n + count) % count;
    },
    prev() {
        this.go(this.i - 1);
    },
    next() {
        this.go(this.i + 1);
    },
    swipe(x) {
        if (this.tx === null) return;
        const dx = x - this.tx;
        this.tx = null;
        if (Math.abs(dx) > 40) dx < 0 ? this.next() : this.prev();
    },
}));

// Halaman vendor: penampil layar penuh untuk gambar paket harga. Sama seperti galeri foto:
// <dialog> menangani Esc dan fokus; panah kiri/kanan, geser di HP untuk pindah, cubit untuk zoom.
Alpine.data('packageViewer', (items) => ({
    items,
    i: 0,
    tx: null,
    ty: null,
    scale: 1,
    x: 0,
    y: 0,
    pinch: null,
    dragging: false,
    moved: false,
    get photo() {
        return this.items[this.i] || { url: '', caption: '' };
    },
    reset() {
        this.scale = 1;
        this.x = 0;
        this.y = 0;
        this.pinch = null;
        this.tx = null;
        this.ty = null;
    },
    show(i) {
        this.i = i;
        this.reset();
        this.$refs.dlg.showModal();
    },
    close() {
        this.$refs.dlg.close();
    },
    go(n) {
        this.reset();
        this.i = (n + this.items.length) % this.items.length;
    },
    prev() {
        this.go(this.i - 1);
    },
    next() {
        this.go(this.i + 1);
    },
    // Dua jari: catat jarak awal; perubahan jarak = skala (1–4×).
    pinchStart(e) {
        const [a, b] = e.touches;
        this.pinch = { d: Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY), s: this.scale };
        this.tx = null;
    },
    pinchMove(e) {
        if (!this.pinch) return;
        const [a, b] = e.touches;
        const d = Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY);
        this.scale = Math.min(4, Math.max(1, this.pinch.s * (d / this.pinch.d)));
        if (this.scale === 1) { this.x = 0; this.y = 0; }
        this.clampPan(e);
    },
    pinchEnd() {
        this.pinch = null;
        this.dragging = false;
        this.clampPan();
    },
    // Saat diperbesar: geser satu jari untuk menggeser gambar, bukan pindah paket.
    start(e) {
        if (e.touches.length === 2) { this.pinchStart(e); this.dragging = false; return; }
        if (this.scale > 1) {
            const t = e.touches[0];
            this.dragging = true;
            this.moved = false;
            this.tx = t.clientX - this.x;
            this.ty = t.clientY - this.y;
        } else {
            this.tx = e.touches[0].clientX;
            this.ty = null;
        }
    },
    move(e) {
        if (e.touches.length === 2) {
            if (!this.pinch) this.pinchStart(e);
            this.pinchMove(e);
            return;
        }
        if (this.pinch) return;
        const t = e.touches[0];
        if (this.scale > 1 && this.dragging) {
            this.x = t.clientX - this.tx;
            this.y = t.clientY - this.ty;
            this.moved = true;
            this.clampPan();
            return;
        }
        if (this.tx !== null && Math.abs(t.clientX - this.tx) > 10) this.moved = true;
    },
    end(e) {
        if (this.pinch) { this.pinchEnd(); return; }
        if (this.dragging) { this.dragging = false; return; }
        if (this.tx === null) return;
        const dx = e.changedTouches[0].clientX - this.tx;
        this.tx = null;
        if (Math.abs(dx) > 40) dx < 0 ? this.next() : this.prev();
    },
    // Batasi geseran gambar saat zoom agar tidak keluar layar.
    clampPan() {
        const el = this.$refs.fig;
        if (!el || this.scale <= 1) { this.x = 0; this.y = 0; return; }
        const img = this.$refs.img;
        const w = (img ? img.getBoundingClientRect().width : el.clientWidth) * this.scale;
        const h = (img ? img.getBoundingClientRect().height : el.clientHeight) * this.scale;
        const mx = Math.max(0, (w - el.clientWidth) / 2);
        const my = Math.max(0, (h - el.clientHeight) / 2);
        this.x = Math.max(-mx, Math.min(mx, this.x));
        this.y = Math.max(-my, Math.min(my, this.y));
    },
}));

// Halaman vendor: foto dan video layar penuh. <dialog> menangani Esc dan fokus; panah kiri/kanan dan geser
// di HP. items = foto (type 'photo') lalu video siap tayang (type 'video', V4); video
// diputar otomatis saat penampil dibuka dari tile/chip, hanya satu yang berbunyi sekaligus (video lain dihentikan saat satu diputar),
// dan video dihentikan saat pindah item / penampil ditutup.
Alpine.data('gallery', (items, videos = [], photoAlt = 'Foto', label = 'Foto') => ({
    items: [...items, ...videos],
    photoAlt,
    i: 0,
    open: false,
    tx: null,
    get photo() {
        return this.items[this.i];
    },
    show(i) {
        track('gallery', { page: location.pathname, from: this.$el.closest('#ulasan') || this.$el.querySelector('#ulasan') ? 'ulasan' : 'vendor' });
        // Reset dulu (close() → i=0): saat dialog tertutup, isi x-if (img/video) sudah dibuang Alpine
        // sehingga posisi i lama bisa "basi" di hint index dan klik berikutnya pada entri yang sama
        // (mis. chip Video lagi) tidak mengubah i; open=true lalu memunculkan ulang entri i.
        this.i = 0;
        this.stopVideo();
        this.i = i;
        this.open = true;
        if (!this.$refs.dlg.open) this.$refs.dlg.showModal();
        // Keputusan pemilik: video langsung diputar (dengan suara) saat penampil dibuka dari klik tile/chip.
        // Dipanggil setelah x-if memasang <video> dan :src terisi; klik pengguna masih berlaku
        // (aktivasi sementara). Ditolak kebijakan autoplay → diam saja, kontrol tetap tampil.
        this.$nextTick(() => this.autoplay());
    },
    autoplay() {
        const v = this.$refs.video;
        if (!v || !this.open || !this.photo || this.photo.type !== 'video') return;
        try {
            const p = v.play();
            if (p && typeof p.catch === 'function') p.catch(() => {});
        } catch (e) { /* tidak ada kontrol lain yang perlu: pengguna menekan putar */ }
    },
    go(i) {
        this.stopVideo();
        this.i = (i + this.items.length) % this.items.length;
        // Elemen <video> diganti Alpine saat entri berubah (x-if): tunggu sebentar lalu pastikan
        // elemen baru berhenti dan mulai dari awal (tidak mewarisi posisi/main play video sebelumnya).
        this.$nextTick(() => {
            const v = this.$refs.video;
            if (v && !v.paused) {
                v.pause();
                v.currentTime = 0;
            }
        });
    },
    close() {
        this.stopVideo();
        this.$refs.dlg.close();
        // Setelah ditutup, penampil selalu mulai lagi dari entri yang diklik (bukan sisa posisi
        // jelajah sebelumnya): tanpa ini hint Alpine untuk index i tertahan oleh entri x-if lama
        // yang sudah dibuang saat dialog ditutup (lihat show()).
        this.i = 0;
    },
    prev() {
        this.go(this.i - 1);
    },
    next() {
        this.go(this.i + 1);
    },
    // Hanya satu video berbunyi: hentikan semua <video> lain di halaman (termasuk di penampil ini).
    onlyOne(playing) {
        document.querySelectorAll('video').forEach((v) => {
            if (v !== playing && !v.paused) v.pause();
        });
    },
    stopVideo() {
        const v = this.$refs.video;
        if (v && !v.paused) v.pause();
    },
    swipe(x) {
        if (this.tx === null) return;
        const dx = x - this.tx;
        this.tx = null;
        if (Math.abs(dx) > 40) dx < 0 ? this.next() : this.prev();
    },
}));

// Satu video berbunyi sekaligus di halaman mana pun (penampil video, galeri, atau video lain).
document.addEventListener('play', (e) => {
    if (!(e.target instanceof HTMLVideoElement)) return;
    document.querySelectorAll('video').forEach((v) => {
        if (v !== e.target && !v.paused) v.pause();
    });
}, true);

// Filter listing (Livewire): catat kunci filter yang diubah, bukan isinya per orang.
Livewire.hook('commit', ({ component, commit }) => {
    if (component.name !== 'listing') return;
    Object.keys(commit.updates || {}).forEach((k) => track('filter', { key: k, page: location.pathname }));
    (commit.calls || []).forEach((c) => ['toggle', 'remove', 'toggleArea', 'pickOpt', 'sheetBand', 'applySheet'].includes(c.method) && track('filter', { key: String(c.params?.[0] || c.method), page: location.pathname }));
});

// Bar listing HP: baris jumlah + urutan (di bawah chip cepat) bersembunyi saat halaman digulir
// ke bawah dan muncul lagi saat digulir ke atas. Header situs ikut hilang (tidak sticky di
// halaman listing), jadi hanya bar cari + chip yang menempel.
(() => {
    // Ambang tanpa umpan balik: menyembunyikan baris jumlah memendekkan bar menempel, dan di
    // dekat dasar halaman pemendekan itu dapat menarik posisi gulir kembali ke atas — vital
    // (scroll docking) di Chrome Android. Perubahan < 12px diabaikan supaya tidak berosilasi.
    let last = Math.max(0, window.scrollY || 0);
    let ticking = false;
    const apply = () => {
        ticking = false;
        const mline = document.querySelector('.lv .mline');
        if (!mline) {
            last = Math.max(0, window.scrollY || 0);
            return;
        }
        const y = Math.max(0, window.scrollY || 0);
        const dy = y - last;
        if (Math.abs(dy) < 12) return;
        if (dy > 0 && y > 64) mline.classList.add('hide');
        else if (dy < 0) mline.classList.remove('hide');
        last = y;
    };
    window.addEventListener('scroll', () => {
        if (document.documentElement.classList.contains('sheet-open')) return;
        if (ticking) return;
        ticking = true;
        requestAnimationFrame(apply);
    }, { passive: true });
})();

// Pencarian global di header (card #16, P3b): input di nav (desktop), tombol kaca pembesar
// (HP <1024px, layar penuh dengan panah kembali), panel hasil di bawahnya. Pencocokan ada di
// server: GET /cari?q=&type= (App\Catalog\GlobalSearch, memakai Search #15). Label hasil dirender
// dengan x-text / atribut :href/:id dari server (tidak pernah x-html dari data), jadi tidak bisa
// jadi HTML/script. Pencarian terakhir disimpan di localStorage perangkat ini saja (maks. 5).
// Pencarian global di header (card #16, P3b): markup panel datang dari partial nav-search (dirender
// server di <script type="application/json" id="gs-tpl">), dipasang ke .nav-right sebelum Alpine
// mulai. Halaman tanpa komponen ini (Segera hadir / pengunjung) tidak punya #gs-tpl.
// Dengan wire:navigate, body diganti Livewire tanpa memuat ulang modul ini: #gs-tpl ikut hilang
// setelah pemasangan pertama, jadi salin HTML-nya di sini dan pasang ulang di 'livewire:navigated'.
let globalSearchHtml = null;
function mountGlobalSearch() {
    const nav = document.querySelector('.nav-right');
    if (!nav || nav.querySelector('[data-gs]')) return;
    if (globalSearchHtml === null) {
        const tpl = document.getElementById('gs-tpl');
        if (!tpl) return;
        try { globalSearchHtml = JSON.parse(tpl.textContent); } catch (e) { return; }
        if (typeof globalSearchHtml !== 'string') { globalSearchHtml = null; return; }
    }
    nav.insertAdjacentHTML('afterbegin', globalSearchHtml);
    document.getElementById('gs-tpl')?.remove();
}
mountGlobalSearch();
document.addEventListener('livewire:navigated', mountGlobalSearch);

// Daftar tanpa batas (card #14): komponen listingFeed + hook dokumen, didaftarkan sebelum
// Livewire.start() yang memicu alpine:init dan menginisialisasi pohon pertama.
registerListingFeed(Alpine);

document.addEventListener('alpine:init', () => {
Alpine.data('globalSearch', () => ({
    cfg: {},
    phone: false,
    open: false,
    q: '',
    type: '',
    data: null,
    loading: false,
    failed: false,
    hidden: false,
    active: -1,
    recent: [],
    timer: null,
    seq: 0,
    icons: {
        cat: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M4 6h16M4 12h16M4 18h10"/></svg>',
        vendor: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 10 5.5 5h13L20 10v9a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1z"/><path d="M4 10a2.5 2.5 0 0 0 5 0 2.5 2.5 0 0 0 6 0 2.5 2.5 0 0 0 5 0"/></svg>',
        bundle: '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m12 3 8 4.5v9L12 21l-8-4.5v-9z"/><path d="m4 7.5 8 4.5 8-4.5M12 12v9"/></svg>',
    },
    init() {
        // Props panel ada di atribut data-cfg elemen root (dihapus setelah dibaca supaya tidak dobel di DOM).
        const raw = this.$el.getAttribute('data-cfg');
        if (raw) { try { this.cfg = JSON.parse(raw); } catch (e) { this.cfg = {}; } this.$el.removeAttribute('data-cfg'); }
        // Atribut tanpa-JS (data-gs="noscript" + onclick pada tombol) dilepas setelah Alpine mengambil alih —
        // onclick akan membalik tombol kembali ke form GET kalau dibiarkan.
        this.$el.setAttribute('data-gs', 'on');
        // Chip jenis acara dari alamat (mis. tautan "Ada N hasil di {Type} →" → /?type=corporate): pilih chipnya.
        try {
            const t = new URLSearchParams(window.location.search).get('type') || '';
            if (t && (this.cfg.types || []).some((x) => x.slug === t)) this.type = t;
        } catch (e) { /* URL aneh */ }
        this.recent = this.loadRecent();
        // Indeks tab (fokus keyboard) untuk baris sebelum mengetik: pencarian terakhir lalu kata populer.
        // -1 = tidak ada yang ditandai.
        this.clearIdx = -1;
        this.recentIdx = -1;
        this.termIdx = (this.cfg.popular || []).map((_, i) => i);
        this._onKey = (e) => this.onDocKey(e);
        document.addEventListener('keydown', this._onKey);
        // Perangkap fokus layar penuh HP: elemen yang difokuskan di luar panel (mis. Tab dari input saat
        // baris hasil berubah) dikembalikan ke elemen pertama di dalam panel.
        this._onFocusIn = (e) => {
            if (!this.phone || !this.open || !e.target) return;
            const t = e.target;
            const pop = this.$el.querySelector('.gs-pop');
            if (pop && pop.contains(t)) return;
            const f = this.focusables();
            if (!f.length) return;
            // Fokus di luar panel saat layar penuh HP terbuka → tarik kembali ke input cari.
            const inp = f.find((x) => x.matches && x.matches('[data-gs-input]'));
            (inp || f[0]).focus();
        };
        // Fokus ke tombol pemicu (mousedown sebelum @click, atau Tab ke tombol) saat layar penuh HP terbuka:
        // fokus harus berada di input cari, bukan di tombol (yang tersembunyi di balik overlay).
        this._onTriggerFocus = (e) => {
            if (!e.target || !e.target.matches || !e.target.matches('[data-gs-open]')) return;
            if (this.phone && this.open) { const inp = this.activeInput(); if (inp) inp.focus(); return; }
            // Fokus datang sebelum @click (mousedown): tunda sampai klik membuka layar penuh, lalu pindah ke input.
            setTimeout(() => {
                if (!this.phone || !this.open) return;
                if (document.activeElement === e.target || !this.$el.querySelector('.gs-pop')?.contains(document.activeElement)) {
                    const inp = this.activeInput();
                    if (inp) inp.focus();
                }
            }, 0);
        };
        this.$el.addEventListener('focusin', this._onTriggerFocus);
        document.addEventListener('focusin', this._onFocusIn, true);
        // Klik di luar panel desktop menutupnya. Sengaja di-pasang di dokumen (bukan @click.outside Alpine):
        // klik pada kolom cari (= pemicu panel) tidak dihitung "di luar" sehingga panel tidak tertutup lalu dibuka lagi.
        this._onDocClick = (e) => {
            if (!this.open || this.phone || this.desktop === false) return;
            const t = e.target;
            if (!t || !t.closest) return;
            if (t.closest('[data-gs-pop]') || t.closest('[data-gs]') || t.closest('[data-gs-open]')) return;
            this.closePop();
        };
        document.addEventListener('click', this._onDocClick, true);
        this._mq = window.matchMedia('(min-width: 1024px)');
        this._mqHandler = () => this.onBreakpoint();
        if (this._mq.addEventListener) this._mq.addEventListener('change', this._mqHandler);
    },
    destroy() {
        document.removeEventListener('keydown', this._onKey);
        document.removeEventListener('focusin', this._onFocusIn, true);
        document.removeEventListener('click', this._onDocClick, true);
        this.$el.removeEventListener('mousedown', this._onDown, true);
        this.$el.removeEventListener('focusin', this._onTriggerFocus);
        document.removeEventListener('mouseup', this._onUp, true);
        if (this._mq && this._mq.removeEventListener) this._mq.removeEventListener('change', this._mqHandler);
        clearTimeout(this.timer);
    },
    get desktop() {
        return this._mq ? this._mq.matches : window.innerWidth >= 1024;
    },
    get trimmed() {
        return String(this.q || '').replace(/\s+/g, ' ').trim();
    },

    /* ---------- buka / tutup ---------- */
    openPhone(evt) {
        if (this.open) return;
        // Tombol pemicu = currentTarget (klik); cadangan untuk pemanggil tanpa event = tombol di DOM.
        this._ret = (evt && evt.currentTarget && evt.currentTarget.matches && evt.currentTarget.matches('[data-gs-open]') && evt.currentTarget) || document.activeElement || this.$el.querySelector('[data-gs-open]');
        if (this._ret === document.body || this._ret === document.documentElement) this._ret = this.$el.querySelector('[data-gs-open]');
        this.phone = true;
        this.open = true;
        this.hidden = false;
        this.failed = false;
        this.recent = this.loadRecent();
        document.documentElement.classList.add('gs-open');
        // Panel (x-show) baru tampil setelah animasi frame berikutnya; fokus ke input HP ditunda sampai
        // panel benar-benar terlihat (bukan sekadar microtask $nextTick).
        let tries = 0;
        const focusInput = () => {
            // Selalu ambil elemen dari dokumen: $el milik instance ini bisa saja node lepas (instance ganda
            // bila Livewire/Alpine memindahkan komponen saat init).
            const root = document.querySelector('[data-gs]') || this.$el;
            if (!this.phone || !this.open || !root.isConnected) return;
            const pop = root.querySelector('.gs-pop');
            const inp = root.querySelector('#gs-qp');
            if (pop && pop.getClientRects().length > 0 && inp) { inp.focus(); this.syncAria(); return; }
            if (++tries <= 20) setTimeout(focusInput, 16);
        };
        focusInput();
    },
    openPop() {
        if (this.open || this.phone) return;
        this._ret = this.activeInput();
        this.open = true;
        if (this.trimmed !== '') this.run();
        this.syncAria();
    },
    // Fokus masuk ke mana pun di dalam komponen (kolom cari, chip, tombol) membuka panel.
    onFocusIn(e) {
        if (this.open || this.phone) {
            // Fokus masuk ke elemen di dalam komponen saat sedang terbuka (mis. setelah klik tombol di layar
            // penuh HP): jangan pernah membuka panel desktop di atasnya.
            return;
        }
        const t = e.target;
        // Kolom cari punya @focus sendiri; tombol kaca pembesar membuka lewat @click (bukan fokus);
        // segala hal di dalam panel tidak boleh memicu openPop.
        if (t && t.matches && (t.matches('[data-gs-input]') || t.matches('[data-gs-open]'))) return;
        if (t && t.closest && t.closest('[data-gs-pop]')) return;
        this.openPop();
    },
    closePop() {
        if (!this.open) return;
        this.open = false;
        this.phone = false;
        document.documentElement.classList.remove('gs-open');
        // Panel ditutup (Esc / klik di luar): sorotan panah direset & fokus kembali ke kolom cari desktop.
        this.active = -1;
        this.focusActive();
        const inp = this.activeInput();
        if (inp && document.activeElement !== inp && this.$el.contains(document.activeElement)) inp.focus();
    },
    closePhone() {
        const ret = this._ret;
        this.open = false;
        this.phone = false;
        document.documentElement.classList.remove('gs-open');
        this.syncAria();
        this.$nextTick(() => {
            if (ret && typeof ret.focus === 'function' && document.contains(ret) && ret.getClientRects().length) ret.focus();
            else { const b = this.$el.querySelector('[data-gs-open]'); if (b) b.focus(); }
        });
    },
    onBreakpoint() {
        // Rotasi layar / ubah ukuran: layar penuh HP hanya untuk <1024px.
        if (this.desktop && this.phone) this.closePhone();
    },
    onEsc(e) {
        if (!this.open) return;
        e.preventDefault();
        e.stopPropagation();
        if (this.phone) { this.closePhone(); return; }
        this.closePop();
    },
    onDocKey(e) {
        // "/" memfokuskan kolom cari dari mana saja, kecuali saat pengunjung sedang mengetik di input.
        if (e.defaultPrevented || e.ctrlKey || e.metaKey || e.altKey || e.isComposing || e.key !== '/') return;
        // Hanya '/' polos (tanpa Shift); Shift+/ adalah '?' — tetap jadi karakter biasa.
        if (e.shiftKey) return;
        const t = e.target;
        const tag = t && t.tagName ? t.tagName.toLowerCase() : '';
        if (tag === 'input' || tag === 'textarea' || tag === 'select' || (t && t.isContentEditable)) return;
        const inp = this.activeInput();
        if (!inp) return;
        e.preventDefault();
        if (!this.open) {
            if (this.phone === false && !this.desktop) this.openPhone();
            else this.openPop();
        }
        inp.focus();
        inp.select();
    },
    activeInput() {
        return this.$el.querySelector(this.phone ? '#gs-qp' : '#gs-q');
    },
    syncAria() {
        this.$nextTick(() => {
            this.$el.querySelectorAll('[data-gs-input]').forEach((el) => {
                if (!el.getClientRects().length) return;
                el.setAttribute('aria-expanded', this.open ? 'true' : 'false');
            });
        });
    },

    /* ---------- ketik / ambil hasil ---------- */
    onInput() {
        if (!this.open) this.open = true;
        clearTimeout(this.timer);
        this.failed = false;
        this.active = -1;
        if (this.trimmed === '') {
            this.seq++;
            this.data = null;
            this.loading = false;
            this.hidden = false;
            this.announce();
            this.syncAria();
            return;
        }
        this.loading = true;
        this.timer = setTimeout(() => this.run(), 300);
    },
    async run() {
        const q = this.trimmed;
        if (q === '') return;
        const seq = ++this.seq;
        const url = '/cari?' + new URLSearchParams({ q, type: this.type }).toString();
        try {
            const res = await fetch(url, { headers: { Accept: 'application/json' } });
            if (seq !== this.seq) return;
            if (!res.ok) throw new Error(String(res.status));
            const data = await res.json();
            if (seq !== this.seq || this.trimmed !== q) return;
            this.data = data;
            this.hidden = !!data.hidden;
            this.failed = false;
            this.loading = false;
            this.active = -1;
            this.announce();
        } catch (e) {
            if (seq !== this.seq) return;
            this.failed = true;
            this.loading = false;
            this.data = null;
        }
        this.syncAria();
    },
    setType(slug) {
        if (this.type === slug) return;
        this.type = slug;
        this.active = -1;
        if (this.trimmed !== '') {
            clearTimeout(this.timer);
            this.loading = true;
            this.run();
        }
        const inp = this.activeInput();
        if (inp) inp.focus();
    },

    /* ---------- daftar hasil datar (panah atas/bawah + aria-activedescendant) ----------
       Satu larik berurutan untuk semua baris yang bisa dipilih; id elemennya:
       - sebelum mengetik: gs-r{0..} (pencarian terakhir), gs-p{0..} (kata populer)
       - hasil: gs-c{t}-r{i} (kategori & area), gs-v{i} (vendor), gs-b{i} (bundle), gs-all */
    // Daftar blok datar untuk panah atas/bawah & Tab. Setiap baris punya `index` (urutan pilih) dan
    // id elemen (aria-activedescendant). Hasil x-for dibangun ulang setiap `data` berubah, jadi
    // barisnya objek biasa — tidak perlu reaksi Alpine tambahan.
    get blocks() {
        const d = this.data;
        if (!d || d.q === '' || d.hidden) return [];
        const out = [];
        let n = 0;
        const add = (kind, key, title, typeName, rows, extra = {}) => {
            out.push(Object.assign({ kind, key, title, typeName, rows }, extra));
        };
        const index = (rows) => rows.map((r) => { r.index = n++; return r; });
        // Urutan: Kategori & area (SATU blok, maks. 4 baris dari server — jenis acaranya tertulis
        // di label baris), lalu Vendor, lalu Bundle. Penyaring jenis acara ada di chip (.gs-chips).
        const color = ['sky', 'pink', 'lime', 'cream'];
        d.groups.forEach((g) => {
            if (!g.rows.length) return;
            const key = 'grp-' + (g.type || 'all');
            add('cat', key, 'Kategori & area', '',
                index(g.rows.map((r, i) => ({ id: 'gs-' + key + '-r' + i, label: r.label, meta: r.meta + ' vendor', count: r.meta, href: r.href, color: color[i % 4] }))),
                // href = "lihat semua" jenis acara dengan hasil terbanyak (sama seperti tautan Lihat semua di bawah);
                // "+N lainnya" memakainya untuk membuka daftar lengkap. Tidak ikut `flat` (indeks keyboard).
                { more: g.more, moreText: g.moreText || '', href: d.seeAll ? d.seeAll.href : '' });
        });
        if (d.vendors.length) {
            add('vendor', 'vendors', 'Vendor', '',
                index(d.vendors.map((v, i) => ({ id: 'gs-v' + i, label: v.name, meta: v.cat + ' · ' + v.area, href: v.href }))));
        }
        if (d.bundles.length) {
            add('bundle', 'bundles', 'Bundle', '',
                index(d.bundles.map((b, i) => ({ id: 'gs-b' + i, label: b.name, meta: b.meta, href: b.href }))));
        }
        return out;
    },
    get flat() {
        return this.blocks.reduce((a, b) => a.concat(b.rows), []);
    },
    get seeAll() {
        return this.data && this.data.seeAll ? this.data.seeAll : null;
    },
    // Label "Lihat semua": Semua (tanpa jenis acara) = total vendor lintas jenis acara, tanpa
    // menyebut nama jenis acara; jenis acara dipilih = kueri seperti semula.
    get seeAllLabel() {
        const s = this.seeAll;
        if (!s) return '';
        if (this.type === '' && s.type === null) return 'Lihat semua hasil (' + (s.total ?? s.count ?? 0) + ')';
        return 'Lihat semua hasil "' + this.trimmed + '"';
    },
    get hasResults() {
        return this.flat.length > 0;
    },
    // Saran ejaan dari server (hanya kueri tanpa hasil); string kosong = tidak ada.
    get suggestion() {
        return this.data && typeof this.data.suggestion === 'string' ? this.data.suggestion : '';
    },
    // "Ada N hasil di {Type} →" dari server (hanya kueri tanpa hasil): {type, name, count, href} | null.
    get elsewhere() {
        return this.data && this.data.elsewhere ? this.data.elsewhere : null;
    },
    get elsewhereText() {
        const e = this.elsewhere;
        return e ? 'Ada ' + e.count + ' hasil di ' + e.name + ' →' : '';
    },
    get elsewhereHref() {
        const e = this.elsewhere;
        return e ? '/cari?' + new URLSearchParams({ q: this.trimmed, type: e.type }).toString() : '/cari';
    },
    // Jenis acara untuk grid ubin di status kosong: chip aktif, atau jenis acara default (Wedding).
    get gridType() {
        return this.type || this.cfg.default || '';
    },
    // Ubin kategori jenis acara yang sedang aktif (data dari cfg.grids, dirender x-for di klien).
    get gridItems() {
        const g = this.cfg.grids && this.cfg.grids[this.gridType];
        return Array.isArray(g) ? g : [];
    },
    get demandHref() {
        return (this.cfg.demand || '/kasih-tau-kami?cari=') + encodeURIComponent(this.trimmed);
    },
    get totalCount() {
        return this.flat.length + (this.seeAll ? 1 : 0);
    },
    get activeId() {
        if (this.trimmed === '' || !this.data) {
            // Sebelum mengetik: baris = pencarian terakhir lalu kata populer; active langsung indeks baris
            // (-1 = belum ada yang disorot).
            return this.active < 0 ? null : (this.beforeIds()[this.active] || null);
        }
        if (this.active < 0) return null;
        const items = this.flat;
        if (this.active < items.length) return items[this.active].id;
        if (this.active === items.length && this.seeAll) return 'gs-all';
        return null;
    },
    beforeIds() {
        const ids = this.recent.map((_, i) => 'gs-r' + i);
        (this.cfg.popular || []).forEach((_, i) => ids.push('gs-p' + i));
        return ids;
    },
    locate(id) {
        return this.flat.find((x) => x.id === id) || null;
    },

    /* ---------- keyboard ---------- */

    focusActive() {
        this.$nextTick(() => {
            const id = this.activeId;
            const inp = this.activeInput();
            // aria-activedescendant hanya untuk daftar hasil (#gs-list); sebelum mengetik cukup sorotan visual.
            const results = this.trimmed !== '' && !!this.data;
            if (inp) {
                if (id && results) inp.setAttribute('aria-activedescendant', id);
                else inp.removeAttribute('aria-activedescendant');
            }
            if (!id) return;
            const el = document.getElementById(id);
            if (el && el.scrollIntoView) el.scrollIntoView({ block: 'nearest' });
        });
    },
    onKey(e) {
        if (e.isComposing) return;
        const k = e.key;
        if (k === 'ArrowDown' || k === 'ArrowUp') {
            e.preventDefault();
            if (!this.open) this.openPop();
            const before = this.trimmed === '' || !this.data;
            const n = before ? this.beforeIds().length : this.totalCount;
            if (n === 0) return;
            const cur = this.active;
            if (cur >= n) this.active = -1; // aktif di Lihat semua (indeks n) → mulai ulang dari -1.
            const cur2 = this.active;
            // ↓/↑ berputar: sebelum mengetik, ↑ dari -1 → baris terakhir (kata populer terakhir);
            // setelah ada hasil, -1 = belum ada sorotan → ↓ ke hasil pertama, ↑ ke Lihat semua (baris terakhir).
            if (k === 'ArrowDown') this.active = cur2 < 0 ? 0 : (cur2 + 1 >= n ? 0 : cur2 + 1);
            else if (before) this.active = cur2 < 0 ? n - 1 : (cur2 - 1 < 0 ? n - 1 : cur2 - 1);
            else this.active = cur2 <= 0 ? n - 1 : cur2 - 1;
            this.focusActive();
            return;
        }
        if (k === 'Enter') {
            e.preventDefault();
            if (this.trimmed === '' || !this.data) {
                const i = this.active;
                if (i >= 0 && i < this.recent.length) { this.pickRecent(this.recent[i]); return; }
                if (i >= this.recent.length && i < this.beforeIds().length) { this.pickRecent(this.cfg.popular[i - this.recent.length]); return; }
                this.submit();
                return;
            }
            // Enter membuka hasil yang disorot (Lihat semua = baris terakhir) — atau "Lihat semua" kalau belum ada yang disorot.
            if (this.active === -1 && this.seeAll) { this.go(this.seeAll.href); return; }
            const it = this.flat[this.active] || null;
            if (it) { this.pickRow(it); return; }
            if (this.active >= this.flat.length && this.seeAll && this.activeId === 'gs-all') { this.go(this.seeAll.href); return; }
            this.submit();
            return;
        }
        if (k === 'Tab' && this.phone) {
            // Perangkap fokus layar penuh HP: Tab maju berputar dari elemen terakhir ke pertama, Shift+Tab sebaliknya.
            // Urutan: panah kembali, kolom cari, [×], chip, baris hasil, lihat semua; elemen tersembunyi dilewati.
            // Tab di dalam kolom cari (atau elemen mana pun di overlay) diarahkan ke elemen berikutnya di daftar
            // — bukan ke urutan Tab dokumen — supaya fokus tidak pernah keluar walau daftar berubah.
            const f = this.focusables();
            if (f.length === 0) return;
            e.preventDefault();
            const cur = document.activeElement;
            const i = f.indexOf(cur);
            const next = i < 0 ? (e.shiftKey ? f.length - 1 : 0) : (i + (e.shiftKey ? -1 : 1) + f.length) % f.length;
            f[next].focus();
        }
    },
    focusables() {
        // Hanya elemen yang terlihat: x-show/x-cloak menandai display:none; baris hasil dipilih lewat data-index.
        const out = [];
        const add = (el) => { if (el && el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden') out.push(el); };
        add(this.$el.querySelector('[data-gs-back]'));
        add(this.activeInput());
        const x = this.$el.querySelector(this.phone ? '#gs-qp ~ [data-gs-clear]' : '.nsearch-form [data-gs-clear]');
        if (x && x.getClientRects().length > 0) add(x);
        if (this.trimmed === '') {
            this.$el.querySelectorAll('.gs-term, [data-recent]').forEach(add);
            return out;
        }
        const f = this.flat;
        f.forEach((r, i) => {
            const el = document.getElementById(r.id);
            add(el);
            // di belakang "lihat semua" (setelah baris terakhir) ada di urutan terpisah
            if (i === f.length - 1) add(document.getElementById('gs-all'));
        });
        // Status kosong: saran, "Ada N hasil", semua jenis acara, ubin kategori, CTA (yang terlihat saja).
        this.$el.querySelectorAll('[data-gs-suggest-link], [data-gs-elsewhere], [data-gs-alltypes], [data-gs-cats] .gs-cat, [data-gs-demand] a').forEach(add);
        return out;
    },

    /* ---------- navigasi / aksi ---------- */
    submit() {
        const q = this.trimmed;
        if (q === '') return;
        // Chip Semua (tanpa jenis acara) → halaman hasil semua jenis acara /cari?q=…. Chip jenis
        // acara tetap ke daftar jenis acara itu /{type}/vendor?q=… (card #36).
        if (this.type === '') {
            this.go('/cari?q=' + encodeURIComponent(q).replace(/%20/g, '+'));
            return;
        }
        this.go('/' + this.type + '/vendor?q=' + encodeURIComponent(q).replace(/%20/g, '+'));
    },
    onSubmit(e) {
        e.preventDefault();
        this.submit();
    },
    pickRow(row) {
        if (row.href) this.go(row.href);
    },
    // "Maksud kamu: <b>saran</b>?": jalankan pencarian untuk kueri koreksi di panel (chip tetap).
    applySuggestion() {
        const sug = this.suggestion;
        if (!sug) return;
        this.q = sug;
        const inp = this.activeInput();
        if (inp) { inp.value = sug; inp.focus(); }
        this.active = -1;
        this.open = true;
        this.loading = true;
        this.run();
    },
    // "Ada N hasil di {Type} →": pindah chip ke jenis acara itu lalu cari ulang di panel yang sama
    // (klik dengan modifier = buka tautan /cari?q=…&type=… di tab baru seperti biasa).
    onElsewhere(e) {
        const el = this.elsewhere;
        if (!el || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
        e.preventDefault();
        this.setType(el.type);
    },
    // Tautan hasil kosong: ubin kategori & CTA "Biar kami carikan" — navigasi biasa, disimpan sebagai pencarian terakhir.
    onCat(e, href) {
        if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
        e.preventDefault();
        this.go(href);
    },
    onDemand(e) {
        if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
        e.preventDefault();
        this.go(this.demandHref);
    },
    pickRecent(term) {
        if (!term) return;
        this.q = term;
        const inp = this.activeInput();
        if (inp) { inp.value = term; inp.focus(); }
        this.active = -1;
        this.open = true;
        this.loading = true;
        this.run();
    },
    onSeeAll(e) {
        if (!this.seeAll || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) return;
        e.preventDefault();
        this.go(this.seeAll.href);
    },
    go(href) {
        if (this.trimmed !== '') this.remember(this.trimmed);
        window.location.assign(href);
    },
    openPopFromChip() {
        // Chip jenis acara bisa difokus saat panel tertutup (mis. setelah Esc): buka lagi panelnya.
        if (this.open) return;
        this.open = true;
        if (this.trimmed !== '') this.run();
        this.syncAria();
    },
    clearInput() {
        const inp = this.activeInput();
        this.q = '';
        if (inp) { inp.value = ''; inp.focus(); }
        this.onInput();
    },

    /* ---------- pencarian terakhir (perangkat ini) ---------- */
    loadRecent() {
        try {
            const v = JSON.parse(localStorage.getItem('kamalan_search_recent') || '[]');
            return Array.isArray(v) ? v.filter((x) => typeof x === 'string' && x.trim() !== '').slice(0, 5) : [];
        } catch (e) { return []; }
    },
    remember(q) {
        q = String(q).replace(/\s+/g, ' ').trim().slice(0, this.cfg.max);
        if (!q) return;
        const list = [q, ...this.recent.filter((r) => r.toLowerCase() !== q.toLowerCase())].slice(0, 5);
        this.recent = list;
        try { localStorage.setItem('kamalan_search_recent', JSON.stringify(list)); } catch (e) { /* diblokir browser */ }
    },
    clearRecent() {
        this.recent = [];
        try { localStorage.removeItem('kamalan_search_recent'); } catch (e) { /* diblokir browser */ }
        this.active = -1;
        const inp = this.activeInput();
        if (inp) inp.focus();
    },
    announce() {
        const el = this.$el.querySelector('[data-gs-live]');
        if (!el) return;
        const d = this.data;
        if (this.trimmed === '' || !d || d.hidden) { el.textContent = ''; return; }
        el.textContent = this.hasResults ? this.totalCount + ' hasil untuk ' + d.q : 'Tidak ada hasil untuk ' + d.q;
    },
}));
});

// Sinkron filter listing → query string (kartu #23, pengganti #[Url] di App\Livewire\Listing).
// Dulu tiap properti #[Url] membuat Livewire (supportQueryString.js) memanggil history.replaceState
// dua kali saat mount: track() mengganti state sekali, lalu efek Alpine-nya langsung jalan dan
// mengganti sekali lagi. Dengan 14 properti itu 28 replaceState per muat halaman dan tiap
// kedatangan wire:navigate; Safari/WebKit melempar SecurityError setelah 100 push/replace dalam
// 30 detik sehingga navigasi putus. Di sini: satu pengamat untuk semua properti, satu replaceState
// per perubahan, dan hanya bila alamatnya benar-benar berubah — saat muat tidak ada panggilan.
// Nilai '' menghapus kuncinya dari alamat (sama dengan #[Url(except: '')]).
//
// Pabriknya di listing-feed.js (makeListingUrl) supaya bisa dipakai dua kali di handler
// alpine:init yang sama: `listingUrl(URL_MAP)` (root x-data halaman listing biasa) dan
// `listingRoot(URL_MAP)` (root .lv gabungan kartu #14 + #23: satu atribut x-data → listingUrl +
// listingFeed dalam satu komponen Alpine, lihat makeListingRoot). Satu penulis history per
// peristiwa: filter/urut/area/cari → listingUrl (1 replaceState bila alamat berubah);
// muat-otomatis (more/gotoPage) → 0 (page/batch/shown tidak ada di URL_MAP sehingga tidak
// pernah masuk URL yang dibagikan).
document.addEventListener('alpine:init', () => {
Alpine.data('listingUrl', (map) => makeListingUrl(map));
Alpine.data('listingRoot', (map) => makeListingRoot(map, makeListingUrl));
});

Livewire.start();
