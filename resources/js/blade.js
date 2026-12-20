// Livewire (dengan Alpine) di-bundle manual lewat Vite.
import { Livewire, Alpine } from '../../vendor/livewire/livewire/dist/livewire.esm';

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
// di HP. items = foto (type 'photo') lalu video siap tayang (type 'video', V4); video tidak pernah
// diputar otomatis, hanya satu yang berbunyi sekaligus (video lain dihentikan saat satu diputar),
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
    (commit.calls || []).forEach((c) => (c.method === 'toggle' || c.method === 'remove') && track('filter', { key: String(c.params?.[0] || ''), page: location.pathname }));
});

Livewire.start();
