<?php

namespace App\Livewire;

use App\Catalog\Catalog;
use App\Catalog\EmptyState;
use App\Catalog\Filters;
use App\Catalog\Pages;
use App\Catalog\Present;
use App\Catalog\Search;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Listing kategori. Filter tersimpan di query string (lewat listingUrl di blade.js, lihat
 * URL_MAP; nilai query non-string diabaikan, bukan TypeError), jadi setiap keadaan, termasuk
 * hasil kosong, tetap bisa dibagikan.
 *
 * Area ikut alamat: satu area di /{type}/{cat}/{area} (halaman pendarat), beberapa area
 * di /{type}/{cat}?area=a,b; di halaman semua vendor semua area di ?area=. Karena alamat
 * bisa berubah bentuk (bukan sekadar query), perubahan area/kategori di halaman biasa
 * dinavigasi (navigate: true) — sama seperti halaman semua vendor.
 *
 * Pencarian (?q=) bukan filter: tidak masuk draf sheet, tidak jadi chip filter aktif, dan
 * tidak mengubah hitungan filter yang aktif — tapi selalu ikut di setiap navigasi.
 */
class Listing extends Component
{
    #[Locked]
    public string $type;

    /** Slug kategori, atau '' untuk halaman semua vendor /{type}/vendor. */
    #[Locked]
    public string $cat;

    /** Area halaman pendarat /{type}/{cat}/{area} (null di /{type}/{cat}). */
    #[Locked]
    public ?string $area = null;

    /**
     * Area terpilih (daftar dipisah koma, urut seperti katalog). Properti ini sengaja TIDAK
     * memakai sinkron URL (URL_MAP): di halaman pendarat /{type}/{cat}/{area} URL tidak boleh berubah menjadi
     * ?area= hanya karena mount; toggleArea/pickOpt/navigate menulis ?area= sendiri saat perlu.
     * (Atribut yang di-retrofit lewat SupportQueryString kehilangan alias `as` sehingga menulis
     * ?areaSel=, bukan ?area=.)
     */
    public string $areaSel = '';

    /**
     * Halaman pendarat /{type}/{cat}/{area} yang sedang menjawab ?area= lain (daftar query):
     * bentuk alamat & tautan internal memakai query (Present::listingPath asQuery), bukan segmen
     * area. Tanpa ?area= di permintaan tetap halaman pendarat biasa (centang area = toggleArea).
     */
    #[Locked]
    public bool $asQuery = false;

    /**
     * Kategori yang dipilih di halaman semua vendor ('' = Semua). Dibaca dari ?kategori= dan ditulis balik.
     *
     * Semua properti URL di bawah SENGAJA tanpa #[Url] (kartu #23). Tiap properti #[Url] memicu
     * Livewire (supportQueryString.js) memanggil history.replaceState dua kali saat mount: track()
     * mengganti state sekali, lalu efek Alpine-nya langsung jalan dan mengganti sekali lagi. Dengan
     * 14 properti itu 28 replaceState per muat halaman dan tiap kedatangan wire:navigate; Safari /
     * WebKit melempar SecurityError setelah 100 push/replace dalam 30 detik (navigasi putus).
     * Sebagai gantinya mount() membaca nilainya dari query string dan Alpine.data('listingUrl')
     * (resources/js/blade.js) menulis balik ke alamat dengan SATU replaceState, hanya bila alamat
     * benar-benar berubah — saat muat tidak ada yang berubah, jadi tidak ada replaceState sama sekali.
     * Peta properti → kunci query ada di URL_MAP.
     */
    public string $kategori = '';

    public string $kapasitas = '';

    public string $harga = '';

    public string $tipe = '';

    public string $cateringBebas = '';

    public string $ruangTransit = '';

    public string $parkir100 = '';

    public string $halal = '';

    public string $av = '';

    public string $bus = '';

    public string $pkp = '';

    public string $terverifikasi = '';

    public string $urut = '';

    /**
     * Pencarian di dalam daftar (?q=), sama di semua halaman daftar termasuk /{type}/vendor.
     * Masuk state Livewire seperti properti lain; disinkronkan ke ?q= oleh listingUrl (URL_MAP),
     * tidak dobel dengan query alamat (urlQuery() hanya untuk navigasi halaman semua vendor).
     */
    public string $q = '';

    /**
     * Isi kotak cari yang sedang diketik (wire:model.live.debounce.300ms). Bukan filter dan bukan
     * sumber kebenaran: setiap perubahan diteruskan ke $q, satu-satunya nilai pencarian.
     */
    public string $searchQ = '';

    public int $shown = Pages::PER_PAGE;

    /**
     * Halaman daftar yang ditampilkan (card #14), 1..lastPage; halaman N = N × batch kartu.
     * Muat-otomatis memakai halaman berikutnya (batch klien 9 HP / 12 desktop); tanpa JS
     * ?halaman=N dirender utuh di server (batch 12). Sengaja TIDAK memakai #[Url]: jumlah
     * batch yang tampil tidak ditulis ke alamat oleh Livewire (tidak ada push/replaceState
     * per batch — batas Safari 100/30 detik); posisi kembali disimpan komponen di
     * sessionStorage + history.state.
     */
    public int $page = 1;

    /**
     * Ukuran batch dari klien (9 HP, 12 desktop). Nilai lain dipaksa server ke 12 lewat
     * Pages::batchSize; tidak pernah dipercaya begitu saja.
     */
    #[Locked]
    public int $batch = Pages::BATCH_PHONE;

    /** Sheet filter HP: draf yang belum diterapkan. */
    public bool $sheet = false;

    public string $draftArea = '';

    /** Kategori yang dipilih di chip sheet HP ('' = ikut kategori di alamat). */
    public string $sheetPicked = '';

    public array $draft = [];

    /** Chip cepat yang sedang dibuka picker-nya ('' = tidak ada). */
    public string $pick = '';

    /** kunci query → nama properti */
    public const PROPS = [
        'kapasitas' => 'kapasitas', 'harga' => 'harga', 'tipe' => 'tipe',
        'catering-bebas' => 'cateringBebas', 'ruang-transit' => 'ruangTransit', 'parkir-100' => 'parkir100',
        'halal' => 'halal', 'av' => 'av', 'bus' => 'bus', 'pkp' => 'pkp', 'terverifikasi' => 'terverifikasi',
    ];

    /**
     * Properti yang hidup di query string → kunci query-nya (nama properti/alias). Dibaca dari
     * request di mount() dan disinkronkan balik ke alamat oleh listingUrl di blade.js; inilah
     * pengganti #[Url] (kartu #23, lihat catatan di atas $kategori).
     */
    public const URL_MAP = [
        'kategori' => 'kategori', 'kapasitas' => 'kapasitas', 'harga' => 'harga', 'tipe' => 'tipe',
        'cateringBebas' => 'catering-bebas', 'ruangTransit' => 'ruang-transit', 'parkir100' => 'parkir-100',
        'halal' => 'halal', 'av' => 'av', 'bus' => 'bus', 'pkp' => 'pkp', 'terverifikasi' => 'terverifikasi',
        'urut' => 'urut', 'q' => 'q',
    ];

    /** Filter aktif dengan nama query biasa (catering-bebas=1, …), tanpa area & urutan. */
    private function query(): array
    {
        $q = [];
        foreach (self::PROPS as $key => $prop) {
            if ($this->{$prop} !== '') {
                $q[$key] = $this->{$prop};
            }
        }
        // Area terpilih dikirim sebagai kunci `area` (Pages::listing membacanya), kecuali di halaman
        // semua vendor dalam mode sheet: di sana chip kategori sheet yang mempersempit kategori.
        $areas = $this->areas();
        if ($areas !== [] && ! ($this->isAll() && $this->sheet)) {
            $q['area'] = implode(',', $areas);
        }
        // Pencarian bukan filter, tapi ikut di query halaman (daftar, hitungan, tautan). Paling
        // akhir supaya urutan URL Present::path(): area dulu, q terakhir.
        if ($this->q !== '') {
            $q['q'] = $this->q;
        }
        // Urutan (card #37): bukan filter (tidak ada di PROPS / hitungan filter aktif), tapi
        // diteruskan ke Pages::listing lewat 'query' supaya daftar benar-benar terurut. Hanya
        // nilai di Filters::SORTS selain 'editor' yang sah (sama dengan Pages::listingQuery:
        // ?urut= asing jatuh ke editorial dan <select> tetap menampilkan "Pilihan editor").
        if ($this->urut !== '' && $this->urut !== 'editor' && isset(Filters::SORTS[$this->urut])) {
            $q['urut'] = $this->urut;
        }

        return $q;
    }

    /**
     * Filter aktif dengan nama properti (cateringBebas=1, …): sama dengan kunci yang ditulis
     * URL_MAP di halaman biasa, jadi navigasi Livewire berperilaku sama. Pencarian (q) selalu ikut
     * di setiap navigasi, paling akhir; area & kategori ditambahkan target().
     */
    private function urlQuery(): array
    {
        $q = [];
        foreach (self::PROPS as $prop) {
            if ($this->{$prop} !== '') {
                $q[$prop] = $this->{$prop};
            }
        }
        if ($this->urut !== '') {
            $q['urut'] = $this->urut;
        }
        if ($this->q !== '') {
            $q['q'] = $this->q;
        }

        return $q;
    }

    private function isAll(): bool
    {
        return $this->cat === '';
    }

    /** Area terpilih saat ini (daftar slug urut katalog). */
    private function areas(): array
    {
        return Filters::areas($this->areaSel);
    }

    private function viewCat(): ?string
    {
        if (! $this->isAll()) {
            return $this->cat;
        }
        // Saat sheet terbuka, chip kategori di sheet ($sheetPicked) yang menentukan hitungan & filter.
        $k = ($this->sheet && $this->sheetPicked !== '') ? $this->sheetPicked : $this->kategori;

        return ($k !== '' && Catalog::hasCategory($this->type, $k)) ? $k : null;
    }

    /** Nama properti/alias query untuk sebuah kunci filter (catering-bebas → cateringBebas, urut → urut). */
    private function urlKey(string $key): string
    {
        return self::PROPS[$key] ?? $key;
    }

    /**
     * Alamat lengkap untuk keadaan filter $q (nama properti/alias + area + urut + q), normalkan
     * area: satu area di halaman kategori = /{type}/{cat}/{area}; beberapa area =
     * /{type}/{cat}?area=a,b. Pencarian ($q['q']) selalu ikut (Present::path menaruhnya terakhir).
     * Kunci query memakai nama properti/alias (kategori, area, tipe, catering-bebas, …): sama
     * dengan URL_MAP di halaman biasa, jadi navigasi Livewire tidak berubah-ubah antara keduanya.
     */
    private function target(array $q, ?string $anchor = null): string
    {
        // Area eksplisit di $q (dari setAreas/applySheet) menggantikan area terpilih; tanpa `area`
        // di $q: area terpilih saat ini ($this->areaSel) yang menentukan alamat.
        $explicit = array_key_exists('area', $q);
        $areas = $explicit ? Filters::areas($q['area']) : $this->areas();
        unset($q['area']);
        $areaArg = $areas === [] ? null : (count($areas) === 1 && ! $this->isAll() ? $areas[0] : implode(',', $areas));
        if ($this->isAll()) {
            return Present::allVendorsPath($this->type, ['kategori' => $this->kategori ?: null, 'area' => $areaArg] + $q, $anchor);
        }

        return Present::listingPath($this->type, $this->cat, $areaArg, $q);
    }

    /**
     * Area & kategori dibaca dari query string (sama seperti tautan yang dibuat server di
     * Pages::listing), supaya URL yang dibagikan mengembalikan pilihan yang sama.
     */
    public function mount(): void
    {
        $fromQuery = Filters::areas(request()->query('area'));
        $path = Filters::areas($this->area);
        if ($this->isAll() || count($path) > 1) {
            // Halaman semua vendor & daftar beberapa area: ?area= menentukan; tanpa itu semua area.
            $areas = $fromQuery;
        } else {
            // Halaman kategori dengan 0–1 area di path: ?area= boleh menambah area lain.
            $areas = Filters::areas($path, ...array_values($fromQuery));
        }
        $this->areaSel = implode(',', $areas);
        // Pendarat dengan ?area= di permintaan → daftar query (tautan internal berbentuk query).
        $this->asQuery = ! $this->isAll() && $path !== [] && $fromQuery !== [];
        // Properti URL (pengganti #[Url], kartu #23): nilai query string yang berupa string mengisi
        // properti; array/bukan string (?tipe[]=1) diabaikan — daftar tanpa filter, bukan TypeError.
        foreach (self::URL_MAP as $prop => $key) {
            $v = request()->query($key);
            $this->{$prop} = is_string($v) ? $v : '';
        }
        if ($this->isAll()) {
            $this->kategori = Catalog::hasCategory($this->type, $this->kategori) ? $this->kategori : '';
        }
        // Pencarian dirapikan dengan aturan yang sama dengan Pages::listing.
        $this->q = Pages::searchQuery(['q' => $this->q]);
        $this->searchQ = $this->q;
        // Tanpa JS: ?halaman=N dirender utuh oleh server (SiteController::listingProps, kartu
        // 1..N×12). Hidrasi Livewire (snapshot pada respons pertama) memakai halaman yang sama
        // dengan yang dirender, supaya update Livewire pertama (filter/urut) menghitung paging
        // dari keadaan yang benar. Halaman & batch dari klien tidak pernah dipercaya begitu saja:
        // Pages::batchSize memaksa 9/12 dan nomor halaman dibatasi 1..last.
        $last = max(1, (int) ceil($this->total() / Pages::BATCH));
        $this->batch = Pages::BATCH;
        $this->page = Pages::pageParam(request()->query('halaman'), $last) ?? 1;
        $this->shown = min($this->total(), $this->page * $this->batch);
    }

    /** Total hasil untuk keadaan filter/urutan/pencarian sekarang. */
    private function total(): int
    {
        return Pages::countFor($this->type, $this->viewCat(), $this->areaSel !== '' ? $this->areas() : null, $this->query());
    }

    /**
     * Ganti ukuran batch (9 HP / 12 desktop) dari klien; nilai lain dipaksa 12 (Pages::batchSize)
     * dan jumlah kartu tampil dihitung ulang = halaman * batch (berhenti di total).
     */
    public function setBatch(int $size): void
    {
        $batch = Pages::batchSize($size);
        if ($batch === $this->batch) {
            return;
        }
        $this->batch = $batch;
        $this->shown = min($this->total(), $this->page * $batch);
    }

    /**
     * Pindah ke halaman ke-n (1-based) dengan batch klien (9/12; nilai lain dipaksa 12). Kartu
     * tampil = n × batch, berhenti di total. Dipakai komponen untuk memulihkan jumlah kartu
     * saat Back/Forward (termasuk ?halaman=N tanpa JS setelah hidrasi) dan lompat halaman.
     */
    public function gotoPage(int $n, int $batch = Pages::BATCH): void
    {
        $this->batch = Pages::batchSize($batch);
        $total = $this->total();
        $last = max(1, (int) ceil($total / $this->batch));
        $this->page = max(1, min($n, $last));
        $this->shown = min($total, $this->page * $this->batch);
    }

    /** Reset paging ke halaman/batch pertama (dipanggil setiap filter, urutan, area, atau pencarian berubah). */
    private function resetPaging(): void
    {
        $this->page = 1;
        $this->shown = $this->batch;
    }

    public function updated(string $name): void
    {
        if ($name === 'areaSel' && $this->needsAddress()) {
            // ?area= berubah lewat properti: tulis ulang alamat (bukan sekadar replace ?areaSel=).
            $this->resetPaging();
            $this->navigate();

            return;
        }
        // Kotak cari: isi yang diketik diteruskan ke $q (satu-satunya nilai pencarian), lalu $q
        // yang dirapikan / dinavigasi lewat cabang 'q' di bawah.
        if ($name === 'searchQ') {
            // Isi kotak (wire:model.live.debounce.300ms) → $q, lalu perlakukan seperti perubahan q
            // (rapikan, navigasi bila alamat berbentuk lain). Assignment langsung tidak memicu
            // updated('q') lagi.
            $this->q = $this->searchQ;
            $this->handleQChanged();

            return;
        }
        if ($name === 'q') {
            $this->handleQChanged();

            return;
        }
        if ($name === 'kategori') {
            if (! Catalog::hasCategory($this->type, $this->kategori)) {
                $this->kategori = '';
            }
            // Kategori bisa sudah aktif lewat ?kategori=; pilih ulang di <select> (nilai sama)
            // tetap berarti pindah ke daftar kategori itu.
            if ($this->isAll()) {
                $this->resetPaging();
                $this->navigate([], 'daftar');

                return;
            }
            $this->resetPaging();
            $this->navigate();

            return;
        }
        if ($name === 'urut') {
            $this->resetPaging();
            if ($this->urut === 'editor') {
                $this->urut = '';
            }
            if ($this->needsAddress()) {
                $this->navigate();
            }

            return;
        }
        if (in_array($name, self::PROPS, true)) {
            $this->resetPaging();
            if ($this->needsAddress()) {
                $this->navigate();
            }
        }
    }

    /**
     * Perubahan pencarian ($this->q sudah berisi nilai baru): rapikan; di halaman semua vendor
     * (satu alamat query string) dinavigasi; di halaman kategori q hidup lewat sinkron URL kecuali
     * alamatnya berbentuk lain (?area=a,b / pendarat + ?area=lain) yang perlu ditulis ulang.
     */
    private function handleQChanged(): void
    {
        $this->resetPaging();
        $this->q = Pages::searchQuery(['q' => $this->q]);
        if ($this->isAll()) {
            $this->navigate();

            return;
        }
        $this->syncSearchBox();
        if ($this->needsQAddress()) {
            $this->navigate();
        }
    }

    /**
     * Navigasi ke alamat listing dengan filter aktif ($q menimpa: nama properti/alias → nilai).
     * urlQuery() (dari properti) yang dipakai, bukan JSON request, jadi q/area/filter selalu
     * sesuai state terbaru.
     */
    private function navigate(array $q = [], ?string $anchor = null): void
    {
        $this->redirect($this->target(array_filter($q + $this->urlQuery(), fn ($v) => $v !== null && $v !== ''), $anchor), navigate: true);
    }

    public function toggle(string $key): void
    {
        if (! isset(self::PROPS[$key])) {
            return;
        }
        $prop = self::PROPS[$key];
        $val = $this->{$prop} === '1' ? '' : '1';
        $this->resetPaging();
        $this->{$prop} = $val;
        if ($this->needsAddress()) {
            // Alamat berubah bentuk/bukan query biasa: navigasi ulang ke alamat yang benar.
            $this->navigate();
        }
    }

    public function remove(string $key): void
    {
        if ($key === 'area') {
            $this->setAreas([]);

            return;
        }
        if (! isset(self::PROPS[$key])) {
            return;
        }
        $this->resetPaging();
        $this->{self::PROPS[$key]} = '';
        if ($this->needsAddress()) {
            $this->navigate();
        }
    }

    /**
     * Lepas SATU area dari daftar terpilih (chip "Jakarta Selatan ✕" saat dua area aktif): area
     * lain, filter lain, urutan & q tetap. Melepas area terakhir = daftar tanpa area (sama dengan
     * remove('area')). Alamat selalu ditulis ulang ke bentuk kanonis tujuan lewat setAreas().
     */
    public function removeArea(string $slug): void
    {
        $areas = $this->areas();
        if (! in_array($slug, $areas, true)) {
            return;
        }
        $this->setAreas(array_values(array_diff($areas, [$slug])));
    }

    /**
     * Apakah halaman ini perlu alamat baru (navigasi) saat filter berubah? Halaman semua vendor
     * selalu (satu alamat, query string); halaman kategori hanya bila beberapa area terpilih
     * (bentuk /{type}/{cat}?area=a,b) atau halaman pendarat sedang menampilkan area lain di
     * alamat pendaratnya (/…/{area}?area=lain) — selain itu cukup query string biasa lewat listingUrl.
     */
    private function needsAddress(): bool
    {
        if ($this->isAll()) {
            return true;
        }
        $areas = $this->areas();

        // Beberapa area (?area=a,b) & daftar area di halaman index: bentuk alamatnya query. Satu
        // area di pendarat & filter biasa cukup hidup lewat listingUrl — kecuali saat ada pencarian:
        // perubahan filter/urutan ditulis ulang ke alamat kanonis (Present::path: area, filter,
        // urut, q terakhir) supaya q tidak bergeser ke depan (?q=…&tipe=…).
        return count($areas) > 1 || ($this->area === null && $areas !== []) || $this->q !== '';
    }

    /** Perubahan pencarian (mengetik q): alamat hanya ditulis ulang bila bentuknya bukan query biasa. */
    private function needsQAddress(): bool
    {
        if ($this->isAll()) {
            return true;
        }
        $areas = $this->areas();

        return count($areas) > 1 || ($this->area === null && $areas !== []);
    }

    /** Ganti area terpilih (daftar slug); dipakai sidebar, sheet, dan picker chip HP. */
    public function setAreas(array $areas): void
    {
        $this->resetPaging();
        $want = Filters::areas($areas);
        if ($this->isAll()) {
            $this->areaSel = implode(',', $want);
            $this->resetPaging();
            // Width-limit: target() membaca area dari $this->areaSel (sudah diisi di atas).
            $this->redirect($this->target($this->urlQuery()), navigate: true);

            return;
        }
        // Halaman kategori: satu area = halaman pendaratnya; beberapa area = query di /{type}/{cat}.
        // Alamat yang sudah benar bentuknya (satu area di path, atau tanpa area) cukup hidup lewat
        // listingUrl (tanpa navigasi); ?area=… yang bukan bentuk kanonis (mis. satu area di daftar
        // index atau pendarat area lain) ditulis ulang ke alamat pendarat area itu.
        $wantAll = count($want) === 1 ? $want[0] : implode(',', $want);
        $current = $this->areas();
        $currentAll = count($current) === 1 ? $current[0] : implode(',', $current);
        if ($wantAll === $currentAll && ! $this->needsAddress()) {
            return;
        }
        $this->areaSel = $wantAll;
        $this->redirect($this->target($this->urlQuery() + ['area' => $wantAll]), navigate: true);
    }

    /** Centang/buang satu area (sidebar; langsung berlaku). */
    public function toggleArea(string $slug): void
    {
        if (! Catalog::area($slug)) {
            return;
        }
        $areas = $this->areas();
        $areas = in_array($slug, $areas, true) ? array_diff($areas, [$slug]) : [...$areas, $slug];
        $this->setAreas($areas);
    }

    /** Hapus pencarian (✕ di "Hasil untuk '…'"): daftar kembali tanpa q. */
    public function clearSearch(): void
    {
        $this->resetPaging();
        $this->q = '';
        if ($this->isAll()) {
            // Semua vendor: satu alamat (query string) — target() membawa kategori, area terpilih
            // ($areaSel), filter, dan urutan; q sudah kosong jadi tidak ditulis.
            $this->redirect($this->target($this->urlQuery()), navigate: true);

            return;
        }
        // Halaman biasa: q hidup lewat listingUrl, jadi cukup dikosongkan — kecuali
        // alamatnya sedang berbentuk lain (?area=a,b / pendarat ?area=lain): tulis ulang alamatnya.
        $this->syncSearchBox();
        if ($this->needsQAddress()) {
            $this->navigate();
        }
    }

    /** Enter di kotak cari: tanpa JS, form GET biasa yang mengirim ?q=; dengan JS, sama dengan q. */
    public function submitSearch(): void
    {
        $this->q = $this->searchQ;
        $this->handleQChanged();
    }

    /** Samakan isi kotak cari dengan $q (setelah q dirapikan/dihapus/berubah dari navigasi). */
    private function syncSearchBox(): void
    {
        $this->searchQ = $this->q;
        $this->dispatch('q-updated', q: $this->q);
    }

    /**
     * Muat batch berikutnya (muat-otomatis / tombol rel=next tanpa JS). $size dari klien (9 HP /
     * 12 desktop) dipaksa ke salah satu nilai itu; tidak pernah > 12. Di halaman terakhir,
     * jumlah yang tampil berhenti di total.
     */
    public function more(?int $size = null): void
    {
        if ($size !== null) {
            $this->batch = Pages::batchSize($size);
        }
        $total = $this->total();
        if ($this->page * $this->batch >= $total) {
            $this->shown = $total;

            return;
        }
        $this->page++;
        $this->shown = min($total, $this->page * $this->batch);
    }

    /* ---------------- chip cepat HP (picker) ---------------- */

    /** Buka/tutup picker untuk chip cepat (area, kapasitas, harga, halal, …). */
    public function openPick(string $key): void
    {
        $this->pick = $this->pick === $key ? '' : $key;
        if ($this->pick !== '') {
            $this->sheet = false;
        }
    }

    public function closePick(): void
    {
        $this->pick = '';
    }

    /**
     * Filter sidebar + picker: centang/buang satu opsi, langsung berlaku. Band: pilih = ganti
     * (ke opsi itu, atau mati bila sama). Flag: balik. Dipakai sidebar desktop & picker chip HP.
     */
    public function sheetBand(string $key, string $id): void
    {
        if (! isset(self::PROPS[$key])) {
            return;
        }
        if ($this->sheet) {
            // Sheet HP: hanya mengubah draf; berlaku setelah Terapkan.
            $this->draftBand($key, $id);

            return;
        }
        $prop = self::PROPS[$key];
        $this->resetPaging();
        $this->pick = '';
        $def = collect(Filters::defs($this->type, $this->viewCat()))->firstWhere('key', $key);
        if (($def['kind'] ?? null) === 'flag') {
            if ($id === '1') {
                $this->{$prop} = $this->{$prop} === '1' ? '' : '1';
            }
        } elseif ($id === '' || $this->{$prop} === $id) {
            $this->{$prop} = '';
        } else {
            $this->{$prop} = $id;
        }
        if ($this->needsAddress()) {
            $this->navigate();
        }
    }

    /** Pilih opsi di picker: langsung berlaku. Band: pilih = ganti (ke opsi itu, atau mati bila sama). Flag: balik. */
    public function pickOpt(string $key, string $id): void
    {
        if ($key === 'area') {
            $areas = $this->areas();
            $areas = in_array($id, $areas, true) ? array_diff($areas, [$id]) : [...$areas, $id];
            $this->pick = '';
            $this->setAreas($areas);

            return;
        }
        if (! isset(self::PROPS[$key]) || ! in_array($key, array_column(Filters::defs($this->type, $this->viewCat()), 'key'), true)) {
            return;
        }
        $prop = self::PROPS[$key];
        $def = collect(Filters::defs($this->type, $this->viewCat()))->firstWhere('key', $key);
        $val = $def['kind'] === 'flag' ? ($this->{$prop} === '1' ? '' : '1') : ($this->{$prop} === $id ? '' : $id);
        $this->resetPaging();
        if ($this->isAll()) {
            $this->pick = '';
            $this->navigate([$prop => $val]);

            return;
        }
        $this->{$prop} = $val;
        // Picker langsung tertutup setelah memilih (pilihan berlaku seketika).
        $this->pick = '';
        if ($this->needsAddress()) {
            $this->navigate();
        }
    }

    /* ---------------- sheet "Filter" HP ---------------- */

    public function openSheet(): void
    {
        // Draf hanya filter: q bukan filter (tidak masuk draf; applySheet membawa q terpisah),
        // area terpilih dari $areaSel (termasuk beberapa area di ?area=a,b).
        $this->draft = array_diff_key($this->query(), ['urut' => 1, 'q' => 1]);
        $this->draftArea = implode(',', $this->areas());
        $this->sheetPicked = '';
        $this->pick = '';
        $this->sheet = true;
    }

    public function closeSheet(): void
    {
        $this->sheetPicked = '';
        $this->sheet = false;
    }

    public function sheetReset(): void
    {
        $this->draft = [];
        $this->draftArea = '';
    }

    /** Centang/buang satu area di sheet (berlaku setelah Terapkan). */
    public function sheetArea(string $slug): void
    {
        if (! Catalog::area($slug)) {
            return;
        }
        $areas = Filters::areas($this->draftArea);
        $areas = in_array($slug, $areas, true) ? array_diff($areas, [$slug]) : [...$areas, $slug];
        $this->draftArea = implode(',', Filters::areas($areas));
    }

    /** Pilihan kategori di sheet HP (halaman semua vendor): '' = Semua. */
    public function sheetCat(string $slug): void
    {
        if ($slug !== '' && ! Catalog::hasCategory($this->type, $slug)) {
            return;
        }
        $this->sheetPicked = $slug;
        // Draf filter yang tidak dikenal kategori baru dibuang.
        $this->draft = Filters::normalize(Filters::defs($this->type, $slug === '' ? null : $slug), $this->draft);
    }

    /** Pilihan band di sheet HP: mengubah draf (berlaku setelah Terapkan). */
    public function draftBand(string $key, string $id): void
    {
        $def = collect(Filters::defs($this->type, $this->viewCat()))->firstWhere('key', $key);
        if (($def['kind'] ?? null) === 'flag') {
            if ($id === '1') {
                unset($this->draft[$key]);
            } else {
                $this->draft[$key] = '1';
            }

            return;
        }
        if (($this->draft[$key] ?? null) === $id) {
            unset($this->draft[$key]);
        } else {
            $this->draft[$key] = $id;
        }
    }

    public function sheetFlag(string $key): void
    {
        if ($this->sheet) {
            // Sheet HP: hanya mengubah draf flag; berlaku setelah Terapkan.
            if (($this->draft[$key] ?? null) === '1') {
                unset($this->draft[$key]);
            } else {
                $this->draft[$key] = '1';
            }

            return;
        }
        // Sidebar desktop: flag langsung berlaku (centang = 1, lepas = kosong).
        $this->sheetBand($key, '1');
    }

    public function applySheet(): void
    {
        $cat = $this->viewCat();
        $q = Filters::normalize(Filters::defs($this->type, $cat), $this->draft);
        unset($q['area']); // area dibaca dari draftArea, bukan dari draf filter
        $q = array_combine(array_map(fn ($k) => $this->urlKey($k), array_keys($q)), array_values($q));
        if ($this->urut !== '') {
            $q['urut'] = $this->urut;
        }
        // Pencarian bukan bagian draf filter (q tidak ada di $this->draft), tapi dibawa terpisah
        // apa adanya; Present::path menaruhnya paling akhir di alamat.
        if ($this->q !== '') {
            $q['q'] = $this->q;
        }
        $this->sheet = false;
        $cur = $this->areas();
        $areas = Filters::areas($this->draftArea);
        if ($areas === $cur) {
            // Area tidak diubah di sheet: bentuk alamat sudah benar (halaman pendarat tetap bersih).
            $areaArg = count($cur) === 1 && ! $this->isAll() ? $cur[0] : implode(',', $cur);
        } else {
            $areaArg = $areas === [] ? null : (count($areas) === 1 && ! $this->isAll() ? $areas[0] : implode(',', $areas));
        }
        $picked = $this->isAll() ? ($this->sheetPicked !== '' ? $this->sheetPicked : $this->kategori) : '';
        $url = $this->isAll()
            ? Present::allVendorsPath($this->type, ['kategori' => $picked ?: null, 'area' => $areaArg] + $q)
            : Present::listingPath($this->type, $this->cat, $areaArg, $q);
        $this->sheetPicked = '';
        $this->redirect($url, navigate: true);
    }

    /**
     * Keadaan kosong pencarian (card P3c-2) untuk keadaan Livewire sekarang, dihitung SEKALI
     * per render dari state komponen (q, filter, area, chip kategori sheet). Null bila tidak
     * mencari (q kosong tanpa kata) atau masih ada hasil. Hitungan jalan keluar & chip lewat
     * EmptyState (Pages::countFor / Search::filter) — tidak ada kueri per vendor.
     */
    private function emptyState(array $p, ?string $cat): ?array
    {
        if (Pages::searchQuery(['q' => $this->q]) === '' || $p['total'] > 0) {
            return null;
        }
        $areas = $this->areas();
        $defs = Filters::defs($this->type, $cat);
        // Filter yang dikenal kategori ini saja (normalize), area terpisah, lalu q paling akhir:
        // bentuk yang sama dengan 'query' dari Pages::listing. Urutan tidak ikut (tidak mengubah hitungan).
        $q = array_diff_key(Filters::normalize($defs, $this->urlQuery()), ['area' => 1]);
        unset($q['urut']);
        if ($areas !== []) {
            $q['area'] = implode(',', $areas);
        }
        $q['q'] = Pages::searchQuery(['q' => $this->q]);
        $prefill = Pages::prefill($this->type, $cat, $areas ?: null, $defs, $q);

        // Kategori yang dipilih di halaman semua vendor = viewCat() (sama dengan yang dipakai
        // Pages::listing untuk 'cat': ?kategori= atau chip sheet); di halaman kategori = $cat.
        return EmptyState::forListing(
            $this->type, $cat, $this->isAll(), $areas, $defs, $q, $prefill, (string) $p['catNoun'],
            $this->asQuery, $p['relaxations'] ?? [], $this->viewCat(),
        );
    }

    public function render()
    {
        $cat = $this->viewCat();
        $raw = $this->query();
        $picked = $this->isAll() ? (($this->sheet && $this->sheetPicked !== '' ? $this->sheetPicked : $this->kategori) ?: null) : $cat;
        // Halaman pendarat /{type}/{cat}/{area}: setiap ?area= dijawab di alamat pendarat itu
        // (tanpa lompatan); area dari path dipasang sendiri oleh mount() ke $raw['area'].
        // Halaman = nomor halaman tampil dengan batch klien (halaman N = N × batch kartu);
        // halaman pendarat area tetap tanpa kanonis ber-halaman (Pages::listing).
        // Keadaan kosong pencarian (card P3c-2) dihitung SEKALI per render di sini (dari state
        // komponen) — Pages::listing tidak menghitungnya lagi ($emptySearch: false).
        $p = Pages::listing($this->type, $this->isAll() ? null : $this->cat, $this->area, $raw, $this->shown, $picked, asQuery: $this->asQuery, sheetPicked: $this->sheet ? $this->sheetPicked : '', page: $this->page, batch: $this->batch, emptySearch: false);
        if ($this->q !== '' && ($p['total'] ?? 0) === 0) {
            // SearchMissLog::record membersihkan filters (hanya kunci & id opsi yang dikenal).
            \App\Search\SearchMissLog::record($this->q, $this->type.'/'.($this->isAll() ? 'vendor' : $this->cat), array_diff_key($raw, ['q' => 1]));
        }
        if ($p['zero'] && ($es = $this->emptyState($p, $cat)) !== null) { $p['emptySearch'] = $es; $p['prefill'] = $es['prefill']; }
        $sheetCount = null;
        $draftQuery = null;
        if ($this->sheet) {
            $draftAreas = Filters::areas($this->draftArea);
            $dq = Filters::normalize(Filters::defs($this->type, $cat), $this->draft);
            $draftQuery = $dq + ($draftAreas ? ['area' => implode(',', $draftAreas)] : []);
            // Hitungan draf sheet mengikuti pencarian aktif (q bukan filter, tapi menyaring daftar).
            $sheetCount = Pages::countFor($this->type, $cat, $draftAreas ?: null, $dq + ($this->q !== '' ? ['q' => $this->q] : []));
        }

        return view('livewire.listing', ['p' => $p, 'props' => self::PROPS, 'urlMap' => self::URL_MAP, 'sheetCount' => $sheetCount, 'draftQuery' => $draftQuery]);
    }
}
