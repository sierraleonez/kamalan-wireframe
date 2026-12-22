// Daftar tanpa batas (card #14, P2b) — komponen Alpine `listingFeed`.
//
// - Batch 9 kartu di HP (<1024px), 12 di desktop. Server hanya menerima 9 atau 12 (nilai lain
//   dipaksa 12: Pages::batchSize). Satu halaman Livewire = N × batch kartu.
// - Muat-otomatis lewat IntersectionObserver pada sentinel di bawah daftar; saat memuat,
//   skeleton abu-abu + "Memuat … berikutnya…" (role=status) tampil sampai balasan Livewire.
//   Di akhir daftar observer dilepas dan "Sudah semua N {noun}. Belum ketemu? Biar kami
//   carikan" (tautan ke formulir permintaan yang sudah ada) tampil.
// - Komponen ini TIDAK PERNAH memanggil history.pushState/replaceState: muat-otomatis, scroll,
//   dan klik kartu tidak menulis history. Safari/WebKit hanya mengizinkan 100 panggilan
//   push/replaceState per 30 detik (pengurangan replaceState dari #[Url] ada di card #23).
// - Back/Forward (penuh maupun wire:navigate/SPA) menampilkan MINIMAL sebanyak kartu sebelum
//   pergi lalu menggulir ke vendor yang tadi dibuka (data-restore-id = slug). Ingatan per alamat
//   daftar (tanpa ?halaman) disimpan di sessionStorage — bukan di URL yang dibagikan.
// - Filter/urutan/area/pencarian berubah → Livewire (dengan #[Url] tanpa ?halaman) me-reset
//   paging di server (resetPaging) dan alamat ditulis ulang oleh Livewire; komponen membuang
//   kartu batch lanjutan & menggulir ke atas hasil (instan bila prefers-reduced-motion).
// - "↑ Ke atas" tampil setelah ±2 layar gulir; klik → gulir ke atas daftar.

const KEY = 'kamalan:feed';
const MAX_ENTRIES = 60;

// Proxy $wire instance daftar yang aktif (lihat boot()).
let feedWire = null;

// Status antar-halaman untuk wire:navigate (modul tetap hidup selama SPA).
const nav = {
    leaving: null, // { key, keys, id, href, target } — daftar yang sedang ditinggalkan
    came: null, // catatan halaman asal bila halaman tujuan adalah daftar yang sama
};

const reduceMotion = () => typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const isDesktop = () => typeof window.matchMedia === 'function' ? window.matchMedia('(min-width: 1024px)').matches : window.innerWidth >= 1024;

/** Ukuran batch untuk lebar layar sekarang (9 HP, 12 desktop). */
export function feedBatch() {
    return isDesktop() ? 12 : 9;
}

/**
 * Kunci daftar: alamat tanpa ?halaman= & #hash, parameter terurut seperti Present::path
 * (area dulu, filter lain, q selalu paling akhir) supaya satu daftar = satu kunci.
 */
export function feedKey(url = location.href) {
    let u;
    try { u = new URL(url, location.href); } catch (e) { return ''; }
    u.hash = '';
    const p = u.searchParams;
    p.delete('halaman');
    const parts = [];
    if (p.has('area')) { parts.push('area=' + encodeURIComponent(p.get('area'))); p.delete('area'); }
    const q = p.has('q') ? p.get('q') : null;
    p.delete('q');
    for (const [k, v] of [...p.entries()].sort((a, b) => (a[0] + '\u0000' + a[1]).localeCompare(b[0] + '\u0000' + b[1]))) {
        parts.push(encodeURIComponent(k) + '=' + encodeURIComponent(v));
    }
    if (q !== null) parts.push('q=' + encodeURIComponent(q));
    return u.pathname + (parts.length ? '?' + parts.join('&') : '');
}

/** Halaman dari ?halaman=N di alamat (1 bila tidak ada / tidak sah / 1). */
export function urlPage(url = location.href) {
    try {
        const n = Number(new URL(url, location.href).searchParams.get('halaman'));
        return Number.isInteger(n) && n >= 2 ? n : 1;
    } catch (e) { return 1; }
}

function readAll() {
    try {
        const v = JSON.parse(sessionStorage.getItem(KEY) || '{}');
        return v && typeof v === 'object' ? v : {};
    } catch (e) { return {}; }
}

export const feedStore = {
    get(key) {
        const v = readAll()[key];
        return v && typeof v === 'object' ? v : null;
    },
    set(key, rec) {
        try {
            const a = readAll();
            delete a[key];
            a[key] = { ...rec, at: Date.now() };
            const keys = Object.keys(a);
            if (keys.length > MAX_ENTRIES) {
                keys.sort((x, y) => (a[x].at || 0) - (a[y].at || 0)).slice(0, keys.length - MAX_ENTRIES).forEach((k) => delete a[k]);
            }
            sessionStorage.setItem(KEY, JSON.stringify(a));
        } catch (e) { /* penyimpanan diblokir: jalan tanpa ingatan */ }
    },
};

const remember = (key, patch) => { if (key) feedStore.set(key, { ...(feedStore.get(key) || {}), ...patch }); };

function scrollInstant(y) {
    const top = Math.max(0, Math.round(y));
    try { window.scrollTo({ top, left: 0, behavior: 'instant' }); } catch (e) { window.scrollTo(0, top); }
}

function scrollSmooth(y) {
    const top = Math.max(0, Math.round(y));
    if (reduceMotion()) { scrollInstant(top); return; }
    try { window.scrollTo({ top, left: 0, behavior: 'smooth' }); } catch (e) { window.scrollTo(0, top); }
}

/** Jenis navigasi dokumen: 'navigate' (baru/tautan), 'back_forward' (Back/Forward), 'reload'. */
function navType() {
    try {
        const e = performance.getEntriesByType('navigation')[0];
        return (e && e.type) || 'navigate';
    } catch (e) { return 'navigate'; }
}

/** Penghitung panggilan history untuk pengujian (card #14/#23). Komponen ini tidak menambah. */
window.__kamalanHistory = { push: 0, replace: 0, urls: [] };
['pushState', 'replaceState'].forEach((m) => {
    const orig = history[m];
    history[m] = function (state, title, url) {
        window.__kamalanHistory[m === 'pushState' ? 'push' : 'replace']++;
        window.__kamalanHistory.urls.push(m + ' ' + String(url ?? ''));
        if (window.__kamalanHistory.urls.length > 300) window.__kamalanHistory.urls.shift();
        return orig.apply(this, arguments);
    };
});

// Penanda JS (pager ?halaman=N tanpa JS disembunyikan) — segera, tanpa menunggu Alpine.
function markJs() {
    const r = document.documentElement;
    if (!r.classList.contains('feed-js')) r.classList.add('feed-js');
    document.querySelectorAll('.lv [data-pager]').forEach((p) => { p.hidden = true; });
    tagCards();
}

/**
 * Tandai kartu daftar dengan data-restore-id (slug vendor/bundle) dari href kartu: segmen
 * terakhir path (/wedding/venue/rooftop-senapati → rooftop-senapati; /bundle/:slug → bundle-:slug).
 * Dilakukan di sini (bukan di card.blade.php) supaya markup kartu — termasuk halaman vendor
 * yang direkam VendorPageGoldenTest — tetap byte-identik. Dipanggil ulang setelah morph Livewire.
 */
export function cardIdFromHref(href) {
    let path;
    try { path = new URL(href, location.href).pathname; } catch (e) { return ''; }
    const seg = path.split('/').filter(Boolean);
    if (!seg.length) return '';
    const slug = decodeURIComponent(seg[seg.length - 1] || '');
    return seg.length >= 2 && seg[seg.length - 2] === 'bundle' ? 'bundle-' + slug : slug;
}

export function tagCards(scope) {
    const root = scope || document;
    root.querySelectorAll('.lv .lresults .row > .card:not([data-restore-id])').forEach((card) => {
        const a = card.querySelector('a.card-link[href]');
        const id = a ? cardIdFromHref(a.getAttribute('href')) : '';
        if (id) card.setAttribute('data-restore-id', id);
    });
}

/** Sembunyikan kartu mulai indeks n (kartu ke-n dan seterusnya) lewat atribut hidden. */
function hideFrom(grid, n) {
    const row = grid && grid.querySelector(':scope > .row');
    if (!row) return;
    let i = 0;
    for (const el of row.children) {
        if (!el.matches('.card')) continue;
        if (i >= n) el.hidden = true;
        i++;
    }
}

function showAll(grid) {
    const row = grid && grid.querySelector(':scope > .row');
    if (!row) return;
    for (const el of row.children) if (el.hidden) el.hidden = false;
}

function cardCount(grid) {
    const row = grid && grid.querySelector(':scope > .row');
    if (!row) return 0;
    let n = 0;
    for (const el of row.children) if (el.matches('.card')) n++;
    return n;
}

/**
 * Daftarkan komponen Alpine `listingFeed` (dipanggil dari blade.js di alpine:init) + hook
 * tingkat dokumen. Modul hidup sekali per dokumen; hook dipasang sekali walau pohon diganti
 * wire:navigate.
 */
export function listingFeedDef() {
    return {
        wire: null, // instance Livewire asli (state di .reactive)
        root: null,
        grid: null,
        batch: 12, // batch klien sekarang (9 HP / 12 desktop)
        total: 0,
        shown: 0, // jumlah kartu yang tampil / direncanakan tampil
        busy: false,
        ready: false,
        io: null,
        obs: null,
        obsEl: null,
        guardUntil: 0,
        resetHold: false, // true setelah resetToFirst(): muat-otomatis menunggu pengunjung menggulir
        resetHoldY: 0,
        restoring: false,
        lastQuery: '',
        lastState: { page: 1, batch: 12, shown: 0, url: '' },

        // x-init="boot($wire.__instance || $wire)"
        boot(wire) {
            if (this.root) return;
            const raw = wire.__instance || wire;
            // Instance Livewire asli (state paging di .reactive) + proxy $wire untuk memanggil
            // method. Alpine membungkus nilai properti dengan Proxy reaktif: proxy $wire harus
            // dipegang di variabel modul (bukan properti) agar target panggilannya tidak ikut
            // terbungkus (target proxy = instance, bukan proxy bertingkat → method salah).
            feedWire = raw.$wire || wire;
            // raw adalah komponen Livewire (punya .reactive); hook commit menerima komponen yang
            // sama per id walau objeknya berbeda — cocokkan lewat id.
            this.wire = raw;
            this.root = this.$root;
            this.grid = this.root.querySelector('.lresults');
            this.batch = feedBatch();
            this.total = Number(this.root.getAttribute('data-total') || 0);
            this.lastQuery = this.querySig();
            this.lastState = this.stateOf();
            this.ready = true;
            tagCards(this.root);
            this.restore();
            // Setelah aksi pengguna (filter/urut/area/cari/chip) Livewire menyelesaikan update:
            // server sudah me-reset paging (resetPaging → halaman 1 × batch); daftar kembali ke
            // batch pertama; bila awal daftar sudah tergulir ke atas layar, gulir ke sana.
            if (window.Livewire && typeof window.Livewire.hook === 'function') {
                window.Livewire.hook('commit', ({ component, succeed }) => {
                    succeed(({ snapshot, effect }) => {
                        if (!component || !this.wire || component.id !== this.wire.id) return;
                        if (effect && effect.redirect) return; // navigasi ke alamat lain: halaman baru yang memulihkan
                        tagCards(this.root);
                        // Filter/urut/area/cari/chip direset oleh server ke halaman 1 (resetPaging).
                        // Tunggu sampai paging server benar-benar halaman 1 sebelum menggulir: satu
                        // commit lagi (mis. balasan more() yang sedang di jalan) bisa membawanya ke
                        // halaman 2; Livewire mengembalikan DOM lama dulu sebelum memorph hasil.
                        const finish = () => {
                            if (!this.root || !this.root.isConnected) return;
                            const d = (this.wire && this.wire.reactive) || {};
                            // Hanya commit filter/urut/area/cari/chip yang me-reset paging:
                            // querySig berubah (commit more()/gotoPage() tidak mengubahnya).
                            const q = this.querySig();
                            if (q === this.lastQuery) return;
                            // Tunggu sampai morph DOM selesai: properties daftar (page) sudah 1
                            // di snapshot tapi DOM lama masih tinggi (root data-shown belum
                            // diperbarui); reset ke batch pertama dulu (sembunyikan kartu
                            // berlebih, kunci muat-otomatis, gulir ke awal daftar hasil baru)
                            // lalu resetToFirst() mengunci sampai pengunjung menggulir.
                            // Sinkron dulu (sebelum kembalinya Livewire & sisa gulir halus): kunci
                            // muat-otomatis, sembunyikan kartu batch lanjutan. Morph DOM datang
                            // beberapa microtask kemudian; resetToFirst() menunggu root data-page=1
                            // (morph selesai) supaya posisi awal daftar diukur dari DOM baru.
                            if (Number(d.page) === 1) {
                                this.lastQuery = q;
                                this.prepareReset();
                                const settle = () => {
                                    if (!this.root || !this.root.isConnected) return;
                                    if (this.root.getAttribute('data-page') === '1') this.resetToFirst();
                                    else setTimeout(settle, 20);
                                };
                                setTimeout(settle, 0);
                            } else setTimeout(finish, 20);
                        };
                        // Sinkron (bukan setTimeout 0): prepareReset harus terjadi SEBELUM sisa
                        // gulir halus diproses / more() dipicu oleh respons ini.
                        finish();
                    });
                });
            }
        },

        /** State paging Livewire sekarang (dari properti reaktif). */
        stateOf() {
            const d = (this.wire && this.wire.reactive) || {};
            return {
                page: Math.max(1, Number(d.page) || 1),
                batch: Number(d.batch) || 12,
                shown: Number(d.shown) || 0,
                url: String(location.href),
            };
        },

        querySig() {
            const d = (this.wire && this.wire.reactive) || {};
            return [d.kategori, d.kapasitas, d.harga, d.tipe, d.cateringBebas, d.ruangTransit, d.parkir100, d.halal, d.av, d.bus, d.pkp, d.terverifikasi, d.urut, d.q, d.areaSel]
                .map((v) => String(v ?? '')).join('\u0001');
        },

        /** Halaman terakhir menurut batch klien. */
        lastPage() { return Math.max(1, Math.ceil(this.total / this.batch)); },

        // ---- chrome: skeleton, status, data-* ----
        setLoading(on) {
            if (!this.root || !this.root.isConnected) return;
            const skel = this.root.querySelector('[data-feed-skel]');
            const status = this.root.querySelector('[data-feed-status]');
            const noun = this.root.getAttribute('data-noun') || 'hasil';
            if (skel) skel.hidden = !on;
            if (status) status.textContent = on ? 'Memuat ' + noun + ' berikutnya…' : '';
            if (this.grid) this.grid.setAttribute('aria-busy', on ? 'true' : 'false');
            this.root.classList.toggle('is-loading', on);
        },

        syncChrome() {
            if (!this.root || !this.root.isConnected) return;
            const shown = Math.min(this.total, Math.max(0, this.shown));
            this.root.setAttribute('data-shown', String(shown));
            const more = this.root.querySelector('[data-feed-more]');
            if (more) {
                more.setAttribute('data-sisa', String(Math.max(0, this.total - shown)));
                more.setAttribute('data-next', String(Math.max(0, Math.min(this.batch, this.total - shown))));
            }
            const end = this.root.querySelector('[data-feed-end]');
            const atEnd = shown >= this.total;
            if (end) end.hidden = !atEnd;
            if (atEnd && this.obs) { this.obs.disconnect(); this.io = null; this.obsEl = null; }
        },

        // ---- muat-otomatis ----
        rawBottom() {
            if (this.grid) {
                const row = this.grid.querySelector(':scope > .row');
                if (row) {
                    // Kartu :not([hidden]) terakhir (livewire:key manual saja, bisa ada ^key ganda);
                    // kalau tidak ketemu jatuh ke tinggi baris.
                    const vis = row.querySelectorAll(':scope > .card:not([hidden])');
                    if (vis.length) return Math.round(vis[vis.length - 1].getBoundingClientRect().bottom + window.scrollY);
                    return Math.round(row.getBoundingClientRect().bottom + window.scrollY);
                }
            }
            if (!this.root) return 0;
            const s = this.root.querySelector('[data-feed-sentinel]');
            return s ? Math.round(s.getBoundingClientRect().top + window.scrollY) : Math.round(this.root.getBoundingClientRect().bottom + window.scrollY);
        },

        // Muat-otomatis berbasis scroll + IntersectionObserver cadangan.
        //  - Scroll (rAF-throttled): bila dasar daftar sudah mendekati viewport (≤ 1.3 layar di
        //    bawahnya) → muat batch berikutnya. Paling andal di semua browser untuk daftar
        //    panjang (gambar lazy yang menggeser tinggi daftar tidak mengganggu).
        //  - IO: observer pada penanda di bawah daftar (dilepas di akhir daftar) sebagai jalur
        //    utama saat pengguna berhenti menggulir tepat di batas bawah (tanpa event scroll).
        isNearBottom(px = 600) {
            if (!this.root || !this.root.isConnected) return false;
            // Atas daftar masih di bawah layar (mis. halaman dijangkarkan ke #daftar atau posisi
            // pulih dari gulir lama): jangan memicu muat-otomatis — pengunjung belum melihat kartu.
            if (this.grid && this.grid.getBoundingClientRect().top >= window.innerHeight) return false;
            return this.rawBottom() - (window.scrollY + window.innerHeight) <= px;
        },

        observe() {
            if (!this.root || !this.root.isConnected) return;
            if (this.shown >= this.total) {
                if (this.obs) { this.obs.disconnect(); this.io = null; this.obsEl = null; }
                return;
            }
            // IO cadangan (dibuat sekali; penanda sudah diarahkan ke elemen yang ada).
            if (!this.obs && 'IntersectionObserver' in window) {
                this.obs = new IntersectionObserver((entries) => {
                    if (entries.some((e) => e.isIntersecting) && this.isNearBottom(40) && !this.resetHold && Date.now() >= this.guardUntil) this.loadMore();
                }, { rootMargin: '0px 0px 300px 0px' });
                this.io = this.obs;
            }
            const sentinel = this.root.querySelector('[data-feed-sentinel]');
            if (this.obs && sentinel && this.obsEl !== sentinel) {
                if (this.obsEl) this.obs.unobserve(this.obsEl);
                this.obs.observe(sentinel);
                this.obsEl = sentinel;
            }
            // Pengguna mungkin sudah berada dekat bawah (mis. halaman pendek / setelah batch).
            if (this.isNearBottom() && this.ready && !this.resetHold && Date.now() >= this.guardUntil) {
                requestAnimationFrame(() => { if (this.isNearBottom() && !this.resetHold && Date.now() >= this.guardUntil) this.loadMore(); });
            }
        },

        loadMore() {
            if (!this.root || !this.root.isConnected || !this.ready || this.busy) return;
            if (Date.now() < this.guardUntil || this.resetHold || this.shown >= this.total) return;
            // Sedang berpindah halaman (wire:navigate / Livewire.navigate sudah dimulai): jangan
            // mulai permintaan more() — balasannya akan memorph daftar lama yang sudah dilepas dari
            // dokumen setelah penukaran halaman (morph.added → closestComponent melempar).
            if (this.navigating) return;
            this.busy = true;
            this.setLoading(true);
            // Satu batch per pemicu: setelah balasan datang, pengguna tetap di dekat bawah
            // (mis. masih menempel di dasar halaman), jadi jeda singkat sebelum boleh memicu
            // lagi — muat berikutnya tetap otomatis saat pengguna menggulir mendekati bawah.
            const p = feedWire.call('more', this.batch);
            p.catch(() => {}).then(() => {
                this.busy = false;
                if (!this.root || !this.root.isConnected) return;
                this.setLoading(false);
                this.afterCommit();
                this.guardUntil = Date.now() + 350;
                this.observe();
            });
            return p;
        },

        // ---- setelah setiap commit Livewire (more / toggle / gotoPage / filter) ----
        afterCommit() {
            if (!this.root || !this.root.isConnected) return;
            // DOM sudah dirender ulang oleh Livewire. Atribut data-total bisa berubah (hasil
            // filter/pencarian) — baca ulang. Jumlah tampil mengikuti state server (halaman ×
            // batch klien). Observer TIDAK dipasang di sini: setelah daftar dipersempit filter,
            // scrollY lama (halaman panjang) bisa berada di dekat DASAR daftar baru (kartu
            // singkat) — muat-otomatis akan terpicu sebelum gulir ke awal hasil. resetToFirst()
            // yang menggulir ke awal daftar lalu memasang observer (observe()).
            this.total = Number(this.root.getAttribute('data-total') || this.total || 0);
            const st = this.stateOf();
            this.lastQuery = this.querySig();
            this.lastState = st;
            this.batch = feedBatch();
            this.shown = Math.min(this.total, Math.max(0, st.page * this.batch));
            this.syncChrome();
            this.syncServer(st.page);
        },

        /** Jaga atribut data-page pada root sesuai halaman server (dibaca resetToFirst()). */
        setRootPage(page) {
            if (this.root && this.root.isConnected) this.root.setAttribute('data-page', String(Math.max(1, Number(page) || 1)));
        },

        /**
         * Setelah aksi filter (ganti filter/urut/area/cari/lepas chip): daftar kembali ke batch
         * pertama, gulir ke awal daftar (instan bila prefers-reduced-motion, tanpa smooth-scroll
         * di sini supaya posisi akhir langsung pasti), baru observer dipasang lagi.
         */
        /** Sembunyikan kartu batch lanjutan & kunci muat-otomatis segera setelah snapshot filter
         *  tiba (sebelum morph DOM selesai): mencegah sisa gulir memicu more() pada halaman 1. */
        prepareReset() {
            if (!this.root || !this.root.isConnected) return;
            this.resetHold = true;
            this.resetHoldY = this.resultsTop();
            const want = Math.min(cardCount(this.grid), this.total, this.batch);
            hideFrom(this.grid, want);
            this.shown = want;
            if (this.obs) this.obs.disconnect();
        },

        resetToFirst() {
            if (!this.root || !this.root.isConnected) return;
            if (this.restoring) return;
            this.total = Number(this.root.getAttribute('data-total') || this.total || 0);
            this.lastQuery = this.querySig();
            this.lastState = this.stateOf();
            this.shown = Math.min(this.total, this.batch);
            // gulir instan ke awal daftar DULU, baru chrome & observer: di dekat dasar daftar
            // pendek (hasil filter sedikit) muat-otomatis tidak boleh terpicu sebelum pengunjung
            // menggulir. Guard singkat menahan scroll-event sisa gulir lama.
            const y = this.resultsTop();
            if (Math.round(window.scrollY) > y + 1) scrollInstant(y);
            this.syncChrome();
            this.guardUntil = Date.now() + 350;
            // Penahan muat-otomatis: sampai pengunjung benar-benar menggulir turun dari awal daftar
            // (event scroll dengan scrollY > y + 40). Tanpa ini, setting pendek hasil filter di
            // desktop (12 kartu dari 1280×900 → dasar daftar masih < 1 layar dari posisi gulir
            // lama sebelum gulir halus skrip halaman/sisa gulir selesai, atau di dekat dasar
            // daftar baru) memicu batch 2 sebelum gulir ke awal daftar mendarat.
            this.resetHold = true;
            this.resetHoldY = y;
            remember(feedKey(), { keys: 1, id: null, y: Math.round(window.scrollY) });
            this.observe();
        },

        resultsTop() {
            if (!this.grid) return 0;
            // Atas daftar di dokumen (+ 12px ruang di atasnya). Tidak dikurangi margin/offset
            // gulir (html scroll-padding-top): scrollTo(y) mendarat tepat di y.
            
            return Math.max(0, Math.round(this.grid.getBoundingClientRect().top + window.scrollY));
        },

        // ---- restore (Back/Forward penuh atau wire:navigate, ?halaman=N, reload) ----
        restore() {
            const key = feedKey();
            const rec = feedStore.get(key);
            const came = nav.came && nav.came.key === key ? nav.came : null;
            nav.came = null;
            const n = navType();
            const fromUrl = urlPage();
            // TAMBAH (bukan timpa) batch dulu; status "kembali" & posisi gulir baru dihitung
            // setelah gulir browser dipulihkan (rAF berikutnya) — lihat finishRestore().
            let wantKeys = 1;
            if (fromUrl > 1) wantKeys = Math.max(wantKeys, fromUrl);
            if (rec && rec.keys) wantKeys = Math.max(wantKeys, rec.keys);
            if (came) wantKeys = Math.max(wantKeys, came.keys || 1);
            this.restoreCtx = { key, id: (came && came.id) || (rec && rec.id) || null, fromBack: n === 'back_forward' || !!came, keys: wantKeys };
            const wantShown = Math.min(this.total, wantKeys * this.batch);
            const have = cardCount(this.grid);
            const last = this.lastPage();
            const page = Math.min(last, Math.ceil(wantShown / this.batch));
            if (wantKeys > 1 && have < wantShown) {
                // Kurang (mis. Back dari vendor setelah muat-otomatis, atau ?halaman=N di HP):
                // minta server ke halaman setara dengan batch klien (9/12) → page × batch kartu.
                this.restoring = true;
                showAll(this.grid);
                this.guardUntil = Date.now() + 1500;
                this.busy = true;
                this.setLoading(true);
                feedWire.call('gotoPage', page, this.batch)
                    .catch(() => {})
                    .finally(() => {
                        this.busy = false;
                        if (!this.root || !this.root.isConnected) return;
                        this.setLoading(false);
                        this.restoring = false;
                        this.afterCommit();
                        this.finishRestore();
                    });
                return;
            }
            // Cukup: sembunyikan dulu kartu berlebih; jumlah akhir (minimal wantShown, maksimal
            // semua kartu yang tersedia di DOM) diputuskan finishRestore setelah gulir pulih.
            const have2 = cardCount(this.grid);
            showAll(this.grid);
            hideFrom(this.grid, Math.min(have2, this.total, wantShown));
            this.shown = Math.min(have2, this.total, wantShown);
            this.syncChrome();
            this.syncServer(page);
            this.finishRestore();
        },

        /**
         * Akhir restore: jalankan di rAF berikutnya (setelah browser/bfcache/Livewire memulihkan
         * gulir). Tampilkan jumlah kartu = maksimal dari jumlah batch yang sudah benar-benar
         * dirender (DOM) dan minimal sebelum pergi; gulir ke vendor/posisi hanya bila memang
         * kembali (Back/Forward), bukan saat muat baru.
         */
        finishRestore() {
            const ctx = this.restoreCtx || { key: feedKey(), id: null, fromBack: false, keys: 1 };
            this.restoreCtx = null;
            const apply = () => {
                if (!this.root || !this.root.isConnected) return;
                const have = cardCount(this.grid);
                // Tampilkan minimal sebanyak sebelum pergi (ctx.keys × batch klien, atau semua
                // kartu yang dirender bila lebih) — Back tidak boleh kehilangan kartu.
                const floor = Math.min(this.total, (ctx.keys || 1) * this.batch);
                const wantShown = Math.min(have, this.total, Math.max(floor, 0));
                hideFrom(this.grid, wantShown);
                this.shown = wantShown;
                this.syncChrome();
                this.syncServer(Math.max(1, Math.ceil(wantShown / this.batch)));
                const back = ctx.fromBack || navType() === 'back_forward';
                // Posisi: bila kartu vendor diketahui & ada → ke kartu itu. Bila browser sudah
                // memulihkan gulir (Back penuh), biarkan. Bila belum dan ada posisi simpanan → pakai.
                requestAnimationFrame(() => {
                    if (!this.root || !this.root.isConnected) return;
                    const rec = feedStore.get(ctx.key) || {};
                    let done = false;
                    if (ctx.id) done = this.scrollToCard(ctx.id);
                    if (!done && back && window.scrollY === 0 && rec.y > 0) { scrollInstant(rec.y); done = true; }
                    this.guardUntil = Date.now() + 450;
                    remember(ctx.key, {
                        keys: Math.max(1, Math.ceil(this.shown / this.batch)),
                        id: done ? null : ctx.id,
                        y: Math.round(window.scrollY),
                    });
                    this.observe();
                });
            };
            requestAnimationFrame(() => requestAnimationFrame(apply));
        },

        /**
         * Samakan state paging Livewire (page × batch = kartu tampil) tanpa mengubah DOM. Catatan
         * card #14 + #23: page/batch/shown tidak ada di URL_MAP (bukan parameter yang dibagikan),
         * jadi gotoPage tidak pernah menulis history.
         */
        syncServer(page) {
            this.setRootPage(page);
            const d = this.wire && this.wire.reactive;
            if (!d) return;
            if (Number(d.page) === page && Number(d.batch) === this.batch) return;
            this.restoring = true;
            this.busy = true;
            feedWire.call('gotoPage', page, this.batch)
                .catch(() => {})
                .finally(() => {
                    this.busy = false;
                    if (!this.root || !this.root.isConnected) return;
                    this.restoring = false;
                    this.afterCommit();
                });
        },

        scrollToCard(id) {
            if (!this.grid || !id) return false;
            let el = null;
            try { el = this.grid.querySelector('.row > [data-restore-id="' + CSS.escape(id) + '"]'); } catch (e) { el = null; }
            if (!el || el.hidden) return false;
            const offset = isDesktop() ? 96 : 84;
            scrollInstant(el.getBoundingClientRect().top + window.scrollY - offset);
            return true;
        },
    };
}

/**
 * Daftarkan komponen Alpine `listingFeed` (dipanggil dari blade.js sebelum Livewire.start) +
 * hook tingkat dokumen. Modul hidup sekali per dokumen; hook dipasang sekali walau pohon diganti
 * wire:navigate.
 */
export function registerListingFeed(Alpine) {
    Alpine.data('listingFeed', () => listingFeedDef());

    // ---------- Hook dokumen (sekali per dokumen) ----------
    if (window.__kamalanListingFeed) return;
    window.__kamalanListingFeed = true;

    const dataOf = (root) => (window.Alpine && root ? Alpine.$data(root) : null);

    // Jaring pengaman untuk morph komponen daftar yang sudah ditinggalkan (card #14 + #23):
    // saat halaman daftar ditukar oleh wire:navigate, commit Livewire yang masih berjalan
    // (mis. more()/gotoPage() terpicu gulir tepat sebelum klik) bisa selesai SETELAH halaman
    // ditukar. Livewire lalu memorph komponen lama yang `el`-nya sudah lepas dari dokumen —
    // morph.added → closestComponent melempar "Could not find Livewire component in DOM tree"
    // dan inisialisasi Alpine halaman baru ikut gagal (sering di WebKit, lolos di Chromium).
    // Penangkalnya: callback `updating` morph Livewire memanggil skip() untuk root daftar yang
    // sudah tidak terpasang (atau sudah diganti root daftar halaman baru di DOM) → seluruh anak
    // dilewati → tidak ada morph.added. Root daftar yang terpasang (filter, more() normal)
    // tidak terpengaruh.
    document.addEventListener('livewire:init', () => {
        if (!window.Livewire || typeof window.Livewire.hook !== 'function') return;
        window.Livewire.hook('morph.updating', ({ el, skip }) => {
            if (!el || !el.matches || !el.matches('.lv[data-feed-root]')) return;
            const live = document.querySelector('.lv[data-feed-root][wire\\:id]');
            if (!el.isConnected || (live && live !== el)) skip();
        });
    });

    const currentKeys = (root) => {
        const d = dataOf(root);
        if (d && typeof d.shown === 'number' && typeof d.batch === 'number') return Math.max(1, Math.ceil(d.shown / d.batch));
        return 1;
    };

    // Klik kartu vendor: ingat vendor yang dibuka untuk alamat daftar ini (tanpa history).
    document.addEventListener('click', (e) => {
        const t = e.target;
        if (!t || typeof t.closest !== 'function') return;
        const a = t.closest('.lv .lresults a[href]');
        if (!a) return;
        if (a.matches('[data-wa], .go, .save, [download]')) return;
        const card = a.closest('[data-restore-id]');
        const root = a.closest('.lv[data-feed-root]');
        if (!card || !root) return;
        const id = card.getAttribute('data-restore-id');
        const key = feedKey();
        remember(key, { keys: currentKeys(root), id, y: Math.round(window.scrollY) });
        if (nav.leaving && nav.leaving.key === key) nav.leaving.id = id;
    }, true);

    // wire:navigate: catat asal (daftar) & tujuan sebelum Livewire menukar halaman.
    document.addEventListener('livewire:navigate', (e) => {
        const root = document.querySelector('.lv[data-feed-root]');
        if (!root) return;
        const key = feedKey();
        const target = e.detail && e.detail.url ? e.detail.url : '';
        nav.leaving = { key, keys: currentKeys(root), id: (feedStore.get(key) || {}).id || null, href: location.href, target };
    });

    document.addEventListener('livewire:navigating', () => {
        const root = document.querySelector('.lv[data-feed-root]');
        if (!root) return;
        const key = feedKey();
        const prev = nav.leaving && nav.leaving.key === key ? nav.leaving : null;
        const id = (prev && prev.id) || (feedStore.get(key) || {}).id || null;
        const keys = Math.max(currentKeys(root), (prev && prev.keys) || 1);
        nav.leaving = { key, keys, id, href: location.href, target: (prev && prev.target) || '' };
        remember(key, { keys, id, y: Math.round(window.scrollY) });
    });

    document.addEventListener('livewire:navigated', () => {
        const lv = nav.leaving;
        nav.leaving = null;
        if (!lv) return;
        if (lv.key !== feedKey()) return; // pindah ke daftar lain: restore() di tujuan membaca sesi sendiri
        // Kembali ke daftar yang sama lewat wire:navigate (mis. filter tidak berubah): pulihkan.
        const root = document.querySelector('.lv[data-feed-root]');
        const d = dataOf(root);
        if (d && d.root) { nav.came = lv; d.restore(); nav.came = null; }
    });

    // bfcache: halaman dibekukan saat ditinggalkan; segarkan observer & status.
    window.addEventListener('pageshow', (e) => {
        if (!e.persisted) return;
        const d = dataOf(document.querySelector('.lv[data-feed-root]'));
        if (d && d.root) d.observe();
    });

    // Scroll: "↑ Ke atas" muncul setelah ±2 layar gulir; daftar tanpa batas memuat batch
    // berikutnya saat dasar daftar mendekati viewport. Satu listener per event scroll
    // (rAF-throttled), TIDAK menulis history.
    let ticking = false;
    window.addEventListener('scroll', () => {
        if (ticking) return;
        ticking = true;
        requestAnimationFrame(() => {
            ticking = false;
            const show = window.scrollY > window.innerHeight * 1.8;
            document.querySelectorAll('.lv [data-to-top]').forEach((b) => {
                if (b.classList.contains('show') !== show) b.classList.toggle('show', show);
            });
            const root = document.querySelector('.lv[data-feed-root]');
            if (!root || !window.Alpine) return;
            const d = Alpine.$data(root);
            if (d && typeof d.isNearBottom === 'function' && typeof d.loadMore === 'function') {
                // Setelah reset filter: pengunjung menggulir turun melewati awal daftar → lepas
                // penahan, baru boleh muat-otomatis.
                if (d.resetHold && window.scrollY > d.resetHoldY + 40) d.resetHold = false;
                if (d.ready && d.isNearBottom() && Date.now() >= d.guardUntil) d.loadMore();
            }
        });
    }, { passive: true });

    document.addEventListener('click', (e) => {
        const t = e.target;
        if (!t || typeof t.closest !== 'function') return;
        const b = t.closest('.lv [data-to-top]');
        if (!b) return;
        const root = b.closest('.lv');
        const top = root ? Math.max(0, Math.round(root.getBoundingClientRect().top + window.scrollY) - 12) : 0;
        scrollSmooth(top);
    });

    // Setiap morph Livewire (wire:navigate / panel) bisa membawa kartu tanpa data-restore-id.
    document.addEventListener('livewire:init', () => {
        if (window.Livewire) window.Livewire.hook('morphed', () => tagCards());
    });
    document.addEventListener('livewire:navigated', () => tagCards());
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', markJs, { once: true });
    else markJs();
}

/**
 * Sinkron filter listing → query string (kartu #23, pengganti #[Url] di App\Livewire\Listing).
 * Satu pengamat untuk semua properti URL_MAP, satu history.replaceState per perubahan, dan hanya
 * bila alamatnya benar-benar berubah — saat muat tidak ada panggilan (0). Nilai '' menghapus
 * kuncinya dari alamat (sama dengan #[Url(except: '')]).
 * Dipakai `listingUrl(map)` (root x-data halaman listing biasa) dan `listingRoot(map)` (root .lv
 * gabungan kartu #14 + #23; lihat makeListingRoot).
 */
export function makeListingUrl(map) {
    const entries = Object.entries(map || {});
    return {
        queued: false,
        navigating: false,
        init() {
            if (!entries.length || this.$el.__listingUrlWired) return;
            this.$el.__listingUrlWired = true;
            // Proxy $wire Livewire asli (magic $wire): __instance → komponen. Pada komponen
            // gabungan listingRoot, $wire tetap magic $wire karena elemen root memuat wire:id
            // Livewire; listingFeed menyimpan proxy-nya di properti wire sendiri (bukan $wire).
            const wire = this.$wire;
            entries.forEach(([prop]) => wire.$watch(prop, () => this.queue()));
            this.onNavStart = () => { this.navigating = true; };
            this.onNavEnd = () => { this.navigating = false; };
            document.addEventListener('livewire:navigate', this.onNavStart);
            document.addEventListener('livewire:navigated', this.onNavEnd);
            this.$el.__listingUrlCleanup = () => {
                document.removeEventListener('livewire:navigate', this.onNavStart);
                document.removeEventListener('livewire:navigated', this.onNavEnd);
            };
        },
        destroy() {
            this.$el.__listingUrlCleanup && this.$el.__listingUrlCleanup();
        },
        queue() {
            if (this.queued) return;
            this.queued = true;
            queueMicrotask(() => {
                this.queued = false;
                this.sync();
            });
        },
        sync() {
            // Sedang menuju halaman lain (redirect navigate / tautan wire:navigate): alamat akan
            // diganti navigasi itu, jangan sentuh entri riwayat yang sedang ditinggalkan.
            if (this.navigating) return;
            const url = new URL(location.href);
            let changed = false;
            entries.forEach(([prop, key]) => {
                const raw = this.$wire.get(prop);
                const value = raw === null || raw === undefined ? '' : String(raw);
                const cur = url.searchParams.get(key);
                if (value === '') {
                    if (cur !== null) { url.searchParams.delete(key); changed = true; }
                } else if (cur !== value) {
                    url.searchParams.set(key, value);
                    changed = true;
                }
            });
            if (!changed) return;
            const target = url.pathname + url.search + url.hash;
            if (target === location.pathname + location.search + location.hash) return;
            try {
                history.replaceState(history.state, '', target);
            } catch (e) {
                // Safari membatasi push/replaceState per 30 detik; jangan sampai navigasi ikut rusak.
                console.error(e);
            }
        },
    };
}

/**
 * Komponen Alpine gabungan untuk root `.lv` (kartu #14 + #23) — SATU atribut x-data, satu
 * komponen: semua prop/metode listingUrl (pengamat filter → satu replaceState per perubahan)
 * plus semua prop/metode listingFeed (boot, muat-otomatis, restore). `init()` menjalankan
 * listingUrl.init() dulu (pasang $watch pada properti URL_MAP), lalu listingFeed.boot($wire):
 * `$wire.__instance` → instance Livewire asli, sama seperti x-init lama.
 * Satu penulis history per peristiwa: perubahan filter/urut/area/cari → listingUrl (1
 * replaceState bila alamat berubah, 0 bila tidak); muat-otomatis more()/gotoPage() hanya mengubah
 * page/batch/shown yang BUKAN bagian URL_MAP → 0 panggilan history.
 */
export function makeListingRoot(map, makeUrl) {
    const url = makeUrl(map);
    const feed = listingFeedDef();
    const urlInit = url.init;
    const urlDestroy = url.destroy;
    return {
        ...url,
        ...feed,
        init() {
            urlInit.call(this);
            this.boot(this.$wire);
        },
        destroy() {
            urlDestroy.call(this);
        },
    };
}
