{{-- Bagian "Video" di form vendor: unggah multipart bertanda tangan langsung ke R2 privat (V2).
     Komponen Alpine vendorVideos dipakai di dua halaman: buat vendor (upload_token, belum ada vendor) dan
     edit vendor (vendor_id). Tautan PUT untuk tiap bagian datang dari server; tidak pernah ada tautan GET. --}}
<script>
(() => {
    if (window.__vendorVideosRegistered) return;
    window.__vendorVideosRegistered = true;

    const fmtMb = (b) => { const mb = b / (1024 * 1024); return Math.round(mb) + ' MB'; };
    const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
    // Seretan membawa berkas? (types berisi 'Files'; sebagian browser memakai DOMStringList)
    const hasFiles = (e) => Array.from(e.dataTransfer?.types || []).includes('Files');

    // PUT satu bagian ke R2 dengan hingga 3 percobaan ulang (jaringan putus / 5xx). Mengembalikan ETag.
    async function putPart(url, blob, onProgress, signal) {
        let lastErr;
        for (let attempt = 0; attempt < 3; attempt++) {
            try {
                const etag = await new Promise((resolve, reject) => {
                    const xhr = new XMLHttpRequest();
                    xhr.open('PUT', url, true);
                    xhr.upload.onprogress = (e) => { if (e.lengthComputable) onProgress(e.loaded); };
                    xhr.onload = () => {
                        // ETag harus terbaca lewat ExposeHeaders CORS R2; kalau tidak, bagian dianggap gagal (tidak mengarang ETag).
                        let tag = null;
                        try { tag = xhr.getResponseHeader('ETag'); } catch (e) { tag = null; }
                        if (xhr.status >= 200 && xhr.status < 300 && tag) resolve(tag);
                        else reject(new Error(xhr.status >= 200 && xhr.status < 300 ? 'ETag tidak terbaca dari R2 (periksa ExposeHeaders CORS).' : 'Bagian gagal diunggah (HTTP ' + xhr.status + ').'));
                    };
                    xhr.onerror = () => reject(new Error('Jaringan terputus saat mengunggah.'));
                    xhr.onabort = () => reject(new DOMException('aborted', 'AbortError'));
                    if (signal) signal.addEventListener('abort', () => xhr.abort(), { once: true });
                    xhr.send(blob);
                });
                onProgress(blob.size);
                return etag;
            } catch (e) {
                lastErr = e;
                if (e && e.name === 'AbortError') throw e;
                onProgress(0);
                await sleep(400 * (attempt + 1));
            }
        }
        throw lastErr;
    }

    async function json(url, method, body, headers = {}) {
        const res = await fetch(url, {
            method,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '', ...headers },
            body: body === undefined ? undefined : JSON.stringify(body),
            credentials: 'same-origin',
        });
        let data = {};
        try { data = await res.json(); } catch (e) { /* bukan JSON */ }
        if (!res.ok) throw new Error(data.message || ('Permintaan gagal (' + res.status + ').'));
        return data;
    }

    // Pesan galat pemeriksaan browser (sama dengan yang diminta produk).
    const UNPLAYABLE = (name) => 'Video "' + name + '" tidak bisa diputar di browser. Ekspor ulang sebagai MP4 (H.264).';
    const TOO_LONG = (name, maxSeconds) => '"' + name + '" lebih dari ' + Math.round(maxSeconds / 60) + ' menit.';

    // PUT satu blob kecil (sampul) ke tautan PUT bertanda tangan; cukup 2xx, tanpa ETag (bukan UploadPart).
    async function putBlob(url, blob) {
        await new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.open('PUT', url, true);
            xhr.onload = () => {
                if (xhr.status >= 200 && xhr.status < 300) resolve();
                else reject(new Error('Sampul gagal diunggah (HTTP ' + xhr.status + ').'));
            };
            xhr.onerror = () => reject(new Error('Jaringan terputus saat mengunggah sampul.'));
            xhr.send(blob);
        });
    }

    // Periksa video di browser lewat <video preload="metadata"> tersembunyi: harus loadedmetadata dalam 10 dtk,
    // tanpa error, videoWidth > 0. Mengembalikan { duration, width, height, video, release } ; elemen
    // TETAP hidup (src + di DOM) supaya makePoster bisa menggambar bingkainya; pemanggil wajib memanggil
    // release() setelah selesai. (Bug lama: cleanup() menghapus src + load() sebelum sampul dibuat, sehingga
    // drawImage menggambar elemen kosong = canvas transparan penuh = sampul kosong.)
    function probeVideo(file, maxSeconds) {
        return new Promise((resolve, reject) => {
            const url = URL.createObjectURL(file);
            const video = document.createElement('video');
            video.preload = 'auto';
            video.muted = true;
            video.defaultMuted = true;
            video.setAttribute('muted', '');
            video.playsInline = true;
            video.setAttribute('playsinline', '');
            // Tersembunyi di luar layar tapi tetap dirender (display:none membuat sebagian browser tidak
            // menggambar bingkai ke canvas).
            video.style.position = 'fixed';
            video.style.left = '-9999px';
            video.style.top = '0';
            video.style.width = '1px';
            video.style.height = '1px';
            video.style.opacity = '0';
            video.style.pointerEvents = 'none';
            let done = false;
            let timer = null;
            const unlisten = () => {
                done = true;
                clearTimeout(timer);
                video.removeEventListener('loadedmetadata', onMeta);
                video.removeEventListener('error', onError);
            };
            const release = () => {
                video.removeAttribute('src');
                video.load();
                if (video.parentNode) video.parentNode.removeChild(video);
                URL.revokeObjectURL(url);
            };
            const fail = (message) => { unlisten(); release(); reject(new Error(message)); };
            const onError = () => fail(UNPLAYABLE(file.name));
            const onMeta = () => {
                if (done) return;
                const duration = Number.isFinite(video.duration) ? video.duration : 0;
                const width = video.videoWidth || 0;
                const height = video.videoHeight || 0;
                if (width === 0 || height === 0) { fail(UNPLAYABLE(file.name)); return; }
                if (duration > maxSeconds) { fail(TOO_LONG(file.name, maxSeconds)); return; }
                unlisten();
                resolve({ video, duration, width, height, release });
            };
            video.addEventListener('loadedmetadata', onMeta);
            video.addEventListener('error', onError);
            video.src = url;
            document.body.appendChild(video);
            video.load();
            timer = setTimeout(() => fail(UNPLAYABLE(file.name)), 10000);   // 10 dtk: metadata tidak pernah datang
        });
    }

    // Tunggu satu bingkai benar-benar sudah dipresentasikan: requestVideoFrameCallback bila ada (dengan batas
    // waktu karena elemen tersembunyi bisa tidak memicunya), kalau tidak dua kali rAF.
    const frameReady = (video) => new Promise((resolve) => {
        let finished = false;
        const finish = () => { if (!finished) { finished = true; resolve(); } };
        if (typeof video.requestVideoFrameCallback === 'function') {
            try { video.requestVideoFrameCallback(() => finish()); } catch (e) { /* lanjut ke batas waktu */ }
            setTimeout(finish, 700);
        } else {
            requestAnimationFrame(() => requestAnimationFrame(finish));
            setTimeout(finish, 700);
        }
    });

    // Seek ke detik tertentu; selesai saat 'seeked' DAN readyState >= 2 (ada data bingkai), lalu satu bingkai.
    async function seekTo(video, t) {
        await new Promise((resolve) => {
            let finished = false;
            const finish = () => { if (finished) return; finished = true; video.removeEventListener('seeked', onSeeked); video.removeEventListener('error', finish); clearTimeout(guard); resolve(); };
            const onSeeked = () => finish();
            const guard = setTimeout(finish, 5000);   // jangan menggantung bila seek tidak pernah selesai
            video.addEventListener('seeked', onSeeked);
            video.addEventListener('error', finish);
            if (Math.abs((video.currentTime || 0) - t) < 0.001 && video.readyState >= 2 && !video.seeking) { finish(); return; }
            try { video.currentTime = t; } catch (e) { finish(); }
        });
        for (let i = 0; i < 30 && video.readyState < 2; i++) await sleep(100);   // data bingkai belum didekode
        await frameReady(video);
    }

    // Kosong? Sampel canvas 32x18: semua piksel transparan, atau hampir seragam hitam (rata-rata luma rendah
    // dan sebaran sangat kecil). Bingkai hitam sah (fade-in) juga dianggap kosong → dicoba di waktu lain.
    function isBlankCanvas(canvas) {
        try {
            const probe = document.createElement('canvas');
            probe.width = 32; probe.height = 18;
            const ctx = probe.getContext('2d', { willReadFrequently: true });
            ctx.drawImage(canvas, 0, 0, probe.width, probe.height);
            const d = ctx.getImageData(0, 0, probe.width, probe.height).data;
            let n = 0, sum = 0, sumSq = 0, opaque = 0;
            for (let i = 0; i < d.length; i += 4) {
                n++;
                if (d[i + 3] > 8) opaque++;
                const luma = 0.299 * d[i] + 0.587 * d[i + 1] + 0.114 * d[i + 2];
                sum += luma; sumSq += luma * luma;
            }
            if (opaque / n < 0.02) return true;                       // transparan penuh
            const mean = sum / n;
            const sd = Math.sqrt(Math.max(0, sumSq / n - mean * mean));
            return mean < 12 && sd < 4;                                 // hampir seragam hitam
        } catch (e) {
            return false;   // tidak bisa membaca piksel: jangan membuang sampul karena itu
        }
    }

    // Satu percobaan: seek ke t, gambar ke canvas maks. lebar 1280 (rasio tetap). null bila kosong.
    async function grabFrame(probe, t) {
        const { video, width, height } = probe;
        await seekTo(video, t);
        const scale = Math.min(1, 1280 / width);
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(width * scale));
        canvas.height = Math.max(1, Math.round(height * scale));
        canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
        return isBlankCanvas(canvas) ? null : canvas;
    }

    // Sampul dibuat di browser: bingkai di min(1, durasi/2); bila kosong dicoba sekali lagi di max(0.1, 25% durasi)
    // (atau 0.1 dtk bila itu waktu yang sama); tetap kosong → null (tanpa sampul, bukan gambar kosong).
    // toBlob image/webp kualitas 0.8; bila hasilnya bukan webp (browser tanpa encoder WebP) pakai JPEG.
    async function makePoster(probe) {
        const { duration } = probe;
        if (document.readyState !== 'complete') {
            await new Promise((r) => window.addEventListener('load', r, { once: true }));
        }
        const first = Math.max(0, Math.min(1, duration / 2));
        let second = Math.max(0.1, duration * 0.25);
        if (Math.abs(second - first) < 0.05) second = Math.min(duration, 0.1);
        let canvas = await grabFrame(probe, first);
        if (!canvas && Math.abs(second - first) >= 0.05) canvas = await grabFrame(probe, second);
        if (!canvas) return null;
        const blobOf = (mime) => new Promise((resolve) => {
            try { canvas.toBlob((b) => resolve(b), mime, 0.8); } catch (e) { resolve(null); }
        });
        let blob = await blobOf('image/webp');
        if (!blob || blob.type !== 'image/webp') blob = await blobOf('image/jpeg');
        return blob && (blob.type === 'image/webp' || blob.type === 'image/jpeg') ? blob : null;
    }

    const component = (cfg) => ({
        mode: cfg.mode,               // 'create' | 'edit'
        vendorId: cfg.vendorId || null,
        uploadToken: cfg.uploadToken || '',
        accept: cfg.accept || ['video/mp4', 'video/webm'],
        maxBytes: cfg.maxBytes || 150 * 1024 * 1024,
        maxPerVendor: cfg.maxPerVendor || 3,
        maxSeconds: cfg.maxSeconds || 180,
        partSize: cfg.partSize || 16 * 1024 * 1024,
        existing: cfg.existing || [], // baris yang sudah ada (edit) / selesai diunggah (create)
        uploads: [],                  // unggahan yang sedang berjalan di browser ini
        error: '',
        confirmingId: null,           // id video yang sedang menunggu konfirmasi Hapus
        dragging: false,             // berkas sedang diseret di atas kotak unggah
        poller: null,
        beforeUnload: null,
        windowDragOver: null,
        windowDrop: null,

        init() {
            this.beforeUnload = (e) => { if (this.uploadingCount > 0) { e.preventDefault(); e.returnValue = ''; return ''; } };
            window.addEventListener('beforeunload', this.beforeUnload);
            // Jaring pengaman: seretan berkas yang lolos dari kotak unggah (drop di luar kotak) tidak boleh
            // membuat browser membuka berkas video di tab. Hanya seretan yang membawa berkas yang ditahan.
            this.windowDragOver = (e) => { if (hasFiles(e)) e.preventDefault(); };
            this.windowDrop = (e) => { if (hasFiles(e)) e.preventDefault(); };
            window.addEventListener('dragover', this.windowDragOver);
            window.addEventListener('drop', this.windowDrop);
            this.schedulePoll();
            // Jaring pengaman: kirim form (Enter di input / Ctrl+S) tetap ditahan selama unggahan berjalan,
            // walau Alpine di tombol Filament sempat menimpa atribut disabled. Komponen ini bisa di-morph
            // ulang oleh Livewire (poll), jadi pendengar dipasang ulang bila <form> sudah diganti.
            this.submitGuard = (e) => {
                if (this.busy) { e.preventDefault(); e.stopImmediatePropagation(); this.syncBusy(); }
            };
            this.form = null;
            this.bindForm();
            // Render ulang Livewire (poll / aksi lain) mengganti markup atau menautkan ulang Alpine: jaga
            // status unggahan tetap terlihat dan tombol Simpan tetap tertahan selama unggahan berjalan.
            Livewire.hook('morph.updated', () => { this.bindForm(); this.syncBusy(); });
            this.$nextTick(() => this.syncBusy());
        },
        bindForm() {
            const form = this.$root.closest('form');
            if (form === this.form) return;
            if (this.form) this.form.removeEventListener('submit', this.submitGuard, true);
            this.form = form;
            if (form) form.addEventListener('submit', this.submitGuard, true);
        },
        destroy() {
            // Alpine memanggil destroy pada elemen yang dihapus (bukan morph ulang): bersihkan pendengar.
            window.removeEventListener('beforeunload', this.beforeUnload);
            window.removeEventListener('dragover', this.windowDragOver);
            window.removeEventListener('drop', this.windowDrop);
            if (this.form) this.form.removeEventListener('submit', this.submitGuard, true);
            if (this.poller) { clearInterval(this.poller); this.poller = null; }
            this.unbusy();
        },

        // 'checking' (pemeriksaan di browser) dan 'uploading' sama-sama menahan Simpan.
        get uploadingCount() { return this.uploads.filter((u) => u.status === 'uploading' || u.status === 'checking').length; },
        get maxPct() { return this.uploads.reduce((m, u) => Math.max(m, u.pct), 0); },
        get activeCount() { return this.existing.filter((v) => v.status !== 'failed').length + this.uploadingCount; },
        get busy() { return this.uploadingCount > 0; },
        get busyLabel() { return 'Tunggu unggahan video selesai'; },
        get busyMessage() { return 'Tunggu unggahan video selesai (' + this.maxPct + '%)'; },
        get anyProcessing() { return this.existing.some((v) => v.status === 'processing'); },

        // Tanda tangani tombol Simpan/Create Filament: selama ada unggahan berjalan, simpan diblokir.
        // Tombol form Filament ada di dalam <form> yang sama (x-data="filamentFormButton"); kita set
        // disabled di DOM + atribut data-video-busy, dan menyalakan ulang saat unggahan selesai. Pesan
        // "Tunggu unggahan video selesai (N%)" dicerminkan di samping tombol lewat [data-video-busy-msg].
        busyButtons() {
            const form = this.$root.closest('form');
            return form ? form.querySelectorAll('button[type="submit"]') : [];
        },
        syncBusy() {
            const form = this.$root.closest('form') || document;
            const busy = this.busy;
            this.busyButtons().forEach((b) => {
                if (busy) {
                    if (!b.hasAttribute('data-video-busy')) b.setAttribute('data-video-busy', b.disabled ? 'was' : '1');
                    b.disabled = true;
                    b.setAttribute('aria-disabled', 'true');
                } else if (b.hasAttribute('data-video-busy')) {
                    if (b.getAttribute('data-video-busy') !== 'was') b.disabled = false;
                    b.removeAttribute('aria-disabled');
                    b.removeAttribute('data-video-busy');
                }
            });
            form.querySelectorAll('[data-video-busy-msg]').forEach((el) => {
                el.textContent = busy ? this.busyMessage : '';
                el.style.display = busy ? '' : 'none';
            });
        },
        unbusy() { this.syncBusy(); },

        // Poll berkala (setara wire:poll) selama masih ada video yang diproses server (konversi aktif): perbarui status.
        schedulePoll() {
            if (this.poller) clearInterval(this.poller);
            this.poller = setInterval(() => { if (this.anyProcessing) this.poll(); }, 3000);
        },
        async poll() {
            if (!this.anyProcessing) return;
            try {
                if (this.mode === 'edit') {
                    await this.$wire.$refresh();
                    const rows = await this.$wire.videos();
                    this.existing = rows;
                } else if (this.mode === 'create') {
                    const rows = await this.$wire.pendingVideos();
                    this.existing = rows.filter((r) => r.status !== 'uploading');
                }
            } catch (e) { /* coba lagi di putaran berikutnya */ }
        },

        pick(e) {
            const files = [...e.target.files];
            e.target.value = '';
            return this.pickFiles(files);
        },
        enterDrag(e) {
            if (!hasFiles(e)) return;
            e.preventDefault();
            this.dragging = true;
        },
        leaveDrag(e) {
            // Hanya dilepas saat kursor keluar dari kotak (bukan saat berpindah ke anak kotak).
            if (e.relatedTarget && this.$root.querySelector('.kv-drop')?.contains(e.relatedTarget)) return;
            this.dragging = false;
        },
        dropFiles(e) {
            this.dragging = false;
            const files = [...(e.dataTransfer?.files || [])];
            return this.pickFiles(files);
        },
        async pickFiles(files) {
            this.error = '';
            // Validasi cepat (format/ukuran/jumlah) dulu; berkas yang lolos langsung mendapat baris
            // "Memeriksa video…" saat itu juga (sebelum pemeriksaan metadata/durasi/sampul yang butuh waktu).
            const queue = [];
            for (const file of files) {
                if (!this.accept.includes(file.type)) { this.error = 'Format "' + file.name + '" tidak didukung. Pakai MP4 atau WebM.'; continue; }
                if (file.size > this.maxBytes) { this.error = '"' + file.name + '" lebih dari ' + fmtMb(this.maxBytes) + '.'; continue; }
                if (this.activeCount >= this.maxPerVendor) { this.error = 'Maksimal ' + this.maxPerVendor + ' video per vendor.'; break; }
                this.uploads.push({ name: file.name, pct: 0, status: 'checking', localId: Math.random().toString(36).slice(2), controller: null, error: '', cancelled: false });
                queue.push([file, this.uploads[this.uploads.length - 1]]);
            }
            if (queue.length) this.syncBusy();
            for (const [file, item] of queue) await this.checkAndUpload(file, item);
        },

        // Pemeriksaan di browser (bisa diputar? durasi ≤ batas? sampul) sebelum /start: berkas yang tidak
        // lolos tidak pernah memulai unggahan; barisnya dibuang dan pesan galat ditampilkan.
        async checkAndUpload(file, item) {
            let probe, poster = null;
            try {
                probe = await probeVideo(file, this.maxSeconds);
            } catch (err) {
                this.uploads = this.uploads.filter((u) => u !== item);
                if (!item.cancelled) this.error = err.message || UNPLAYABLE(file.name);
                this.syncBusy();
                return;
            }
            try {
                if (!item.cancelled) poster = await makePoster(probe);
            } catch (err) {
                poster = null;   // sampul opsional: video tetap boleh diunggah
            } finally {
                probe.release();
            }
            if (item.cancelled) { this.uploads = this.uploads.filter((u) => u !== item); this.syncBusy(); return; }
            // Tidak di-await: unggahan berjalan paralel, sedangkan pemeriksaan berkas berikutnya tetap berurutan.
            this.startUpload(file, { duration: probe.duration, width: probe.width, height: probe.height, poster }, item);
        },

        async startUpload(file, meta = {}, existingItem = null) {
            let item = existingItem;
            if (!item) {
                this.uploads.push({ name: file.name, pct: 0, status: 'uploading', localId: Math.random().toString(36).slice(2), controller: null, error: '' });
                item = this.uploads[this.uploads.length - 1];
            } else {
                item.status = 'uploading';
            }
            this.syncBusy();
            try {
                const poster = meta.poster || null;
                const payload = { mime: file.type, bytes: file.size };
                if (meta.duration != null) payload.duration = Math.round(meta.duration * 1000) / 1000;
                if (meta.width) payload.width = meta.width;
                if (meta.height) payload.height = meta.height;
                if (poster) payload.poster_mime = poster.type;
                if (this.mode === 'edit') payload.vendor_id = this.vendorId; else payload.upload_token = this.uploadToken;
                const plan = await json('/admin/videos/start', 'POST', payload);
                item.id = plan.id;   // agar Batalkan bisa memanggil /abort selama bagian masih diunggah
                // Sampul (opsional) di-PUT lebih dulu ke tautan PUT bertanda tangan; gagal → tanpa sampul.
                if (poster && plan.poster_url) {
                    try { await putBlob(plan.poster_url, poster); } catch (e) { /* sampul opsional */ }
                }
                const partSize = plan.part_size;
                const parts = [];
                let sentBefore = 0;
                const progress = (loaded) => {
                    item.pct = Math.min(99, Math.round(((sentBefore + loaded) / file.size) * 100));
                };
                for (const p of plan.parts) {
                    const blob = file.slice((p.part - 1) * partSize, Math.min(file.size, p.part * partSize));
                    sentBefore = (p.part - 1) * partSize;
                    progress(0);
                    const etag = await putPart(p.url, blob, (n) => progress(Math.min(n, blob.size)), item.controller?.signal);
                    parts.push({ part: p.part, etag });
                    progress(blob.size);
                }
                const doneUrl = '/admin/videos/' + plan.id + (this.mode === 'edit' ? '/complete' : '/attach');
                const headers = this.mode === 'edit' ? {} : { 'X-Upload-Token': this.uploadToken };
                const row = await json(doneUrl, 'POST', { parts }, headers);
                // Selesai diunggah: baris resmi dari server masuk daftar, item unggahan dibuang.
                item.pct = 100;
                this.uploads = this.uploads.filter((u) => u !== item);
                if (!this.existing.some((v) => v.id === row.id)) this.existing.push(row);
                this.schedulePoll();
            } catch (e) {
                if (e && e.name === 'AbortError') { this.uploads = this.uploads.filter((u) => u !== item); }
                else { item.status = 'failed'; item.pct = 0; item.error = e.message || 'Unggahan gagal.'; this.error = e.message || 'Unggahan gagal.'; }
            } finally {
                this.syncBusy();
            }
        },

        cancel(item) {
            item.cancelled = true;
            item.controller?.abort();
            if (item.id) {
                const headers = this.mode === 'edit' ? {} : { 'X-Upload-Token': this.uploadToken };
                json('/admin/videos/' + item.id + '/abort', 'POST', {}, headers).catch(() => {});
            }
        },

        askRemove(id) {
            this.confirmingId = id;
            // Fokus ke tombol konfirmasi setelah Alpine menampilkannya (rAF: WebKit baru memfokus elemen yang sudah dirender).
            this.$nextTick(() => requestAnimationFrame(() => {
                this.$root.querySelector('[data-testid="video-row"][data-id="' + id + '"] [data-testid="video-delete-confirm"]')?.focus();
            }));
        },
        cancelRemove() { this.confirmingId = null; },
        async remove(id) {
            this.confirmingId = null;
            try {
                await json('/admin/videos/' + id, 'DELETE');
                this.existing = this.existing.filter((v) => v.id !== id);
            } catch (e) { this.error = e.message; }
        },
        async move(id, direction) {
            try {
                const res = await json('/admin/videos/' + id + '/move', 'POST', { direction });
                if (res.ids) this.existing.sort((a, b) => res.ids.indexOf(a.id) - res.ids.indexOf(b.id));
                else {
                    const i = this.existing.findIndex((v) => v.id === id), j = direction === 'up' ? i - 1 : i + 1;
                    if (j >= 0 && j < this.existing.length) [this.existing[i], this.existing[j]] = [this.existing[j], this.existing[i]];
                }
            } catch (e) { this.error = e.message; }
        },
        async saveCaption(row) {
            try {
                const res = await json('/admin/videos/' + row.id + '/caption', 'PATCH', { caption: row.caption || '' });
                row.caption = res.caption;
            } catch (e) { this.error = e.message; }
        },
        // Tanpa konversi server-side: baris unggahan hanya Mengunggah / Siap / Gagal (tanpa "Memproses").
        statusText(v) { return v.status_label || ({ uploading: 'Mengunggah', checking: 'Memeriksa video…', ready: 'Siap', failed: 'Gagal' }[v.status] || v.status); },
        statusClass(v) { return { uploading: 'vst-up', ready: 'vst-ready', failed: 'vst-failed' }[v.status] || ''; },
    });

    // Didaftarkan lewat Alpine.data saat alpine:init, seperti komponen bawaan Filament.
    document.addEventListener('alpine:init', () => window.Alpine.data('vendorVideos', component), { once: true });
})();
</script>
