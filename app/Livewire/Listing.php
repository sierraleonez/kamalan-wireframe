<?php

namespace App\Livewire;

use App\Catalog\Catalog;
use App\Catalog\Filters;
use App\Catalog\Pages;
use App\Catalog\Present;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Listing kategori. Filter tersimpan di query string lewat #[Url],
 * jadi setiap keadaan, termasuk hasil kosong, tetap bisa dibagikan.
 *
 * Area ikut alamat: satu area di /{type}/{cat}/{area} (halaman pendarat), beberapa area
 * di /{type}/{cat}?area=a,b; di halaman semua vendor semua area di ?area=. Karena alamat
 * bisa berubah bentuk (bukan sekadar query), perubahan area/kategori di halaman biasa
 * dinavigasi (navigate: true) — sama seperti halaman semua vendor.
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
     * memakai #[Url]: di halaman pendarat /{type}/{cat}/{area} URL tidak boleh berubah menjadi
     * ?area= hanya karena mount; toggleArea/pickOpt/navigate menulis ?area= sendiri saat perlu.
     * (Atribut yang di-retrofit lewat SupportQueryString kehilangan alias `as` sehingga menulis
     * ?areaSel=, bukan ?area=.)
     */
    public string $areaSel = '';

    /** Kategori yang dipilih di halaman semua vendor ('' = Semua). Dibaca dari ?kategori= dan ditulis balik. */
    #[Url(as: 'kategori', except: '')]
    public string $kategori = '';

    #[Url(except: '')]
    public string $kapasitas = '';

    #[Url(except: '')]
    public string $harga = '';

    #[Url(except: '')]
    public string $tipe = '';

    #[Url(as: 'catering-bebas', except: '')]
    public string $cateringBebas = '';

    #[Url(as: 'ruang-transit', except: '')]
    public string $ruangTransit = '';

    #[Url(as: 'parkir-100', except: '')]
    public string $parkir100 = '';

    #[Url(except: '')]
    public string $halal = '';

    #[Url(except: '')]
    public string $av = '';

    #[Url(except: '')]
    public string $bus = '';

    #[Url(except: '')]
    public string $pkp = '';

    #[Url(except: '')]
    public string $terverifikasi = '';

    #[Url(except: '')]
    public string $urut = '';

    public int $shown = Pages::PER_PAGE;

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

        return $q;
    }

    /**
     * Filter aktif dengan nama properti (cateringBebas=1, …): sama dengan kunci yang ditulis
     * #[Url] di halaman biasa, jadi navigasi Livewire berperilaku sama.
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
     * Alamat lengkap untuk keadaan filter $q (nama properti/alias + area + urut), normalkan area:
     * satu area di halaman kategori = /{type}/{cat}/{area}; beberapa area = /{type}/{cat}?area=a,b.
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
        if ($this->isAll()) {
            $k = request()->query('kategori');
            $this->kategori = is_string($k) && Catalog::hasCategory($this->type, $k) ? $k : '';
        }
    }

    public function updated(string $name): void
    {
        if ($name === 'areaSel' && $this->needsAddress()) {
            // ?area= berubah lewat properti: tulis ulang alamat (bukan sekadar replace ?areaSel=).
            $this->shown = Pages::PER_PAGE;
            $this->navigate();

            return;
        }
        if ($name === 'kategori') {
            if (! Catalog::hasCategory($this->type, $this->kategori)) {
                $this->kategori = '';
            }
            // Kategori bisa sudah aktif lewat ?kategori=; pilih ulang di <select> (nilai sama)
            // tetap berarti pindah ke daftar kategori itu.
            if ($this->isAll()) {
                $this->shown = Pages::PER_PAGE;
                $this->navigate([], 'daftar');

                return;
            }
            $this->shown = Pages::PER_PAGE;
            $this->navigate();

            return;
        }
        if ($name === 'urut') {
            $this->shown = Pages::PER_PAGE;
            if ($this->urut === 'editor') {
                $this->urut = '';
            }
            if ($this->needsAddress()) {
                $this->navigate();
            }

            return;
        }
        if (in_array($name, self::PROPS, true)) {
            $this->shown = Pages::PER_PAGE;
            if ($this->needsAddress()) {
                $this->navigate();
            }
        }
    }

    /** Navigasi ke alamat listing dengan filter aktif ($q menimpa: nama properti/alias → nilai). */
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
        $this->shown = Pages::PER_PAGE;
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
        $this->shown = Pages::PER_PAGE;
        $this->{self::PROPS[$key]} = '';
        if ($this->needsAddress()) {
            $this->navigate();
        }
    }

    /**
     * Apakah halaman ini perlu alamat baru (navigasi) saat filter berubah? Halaman semua vendor
     * selalu (satu alamat, query string); halaman kategori hanya bila beberapa area terpilih
     * (bentuk /{type}/{cat}?area=a,b) atau halaman pendarat sedang menampilkan area lain di
     * alamat pendaratnya (/…/{area}?area=lain) — selain itu cukup query string biasa lewat #[Url].
     */
    private function needsAddress(): bool
    {
        if ($this->isAll()) {
            return true;
        }
        $areas = $this->areas();

        return count($areas) > 1 || ($this->area !== null && $areas !== [] && $areas !== [$this->area]);
    }

    /** Ganti area terpilih (daftar slug); dipakai sidebar, sheet, dan picker chip HP. */
    public function setAreas(array $areas): void
    {
        $this->shown = Pages::PER_PAGE;
        $want = Filters::areas($areas);
        if ($this->isAll()) {
            $this->areaSel = implode(',', $want);
            $this->shown = Pages::PER_PAGE;
            // Width-limit: target() membaca area dari $this->areaSel (sudah diisi di atas).
            $this->redirect($this->target($this->urlQuery()), navigate: true);

            return;
        }
        // Halaman kategori: satu area = halaman pendaratnya; beberapa area = query di /{type}/{cat};
        // alamat yang sudah benar bentuknya cukup hidup lewat #[Url] (tanpa navigasi).
        $wantAll = count($want) === 1 ? $want[0] : implode(',', $want);
        $current = $this->areas();
        $currentAll = count($current) === 1 ? $current[0] : implode(',', $current);
        if ($wantAll === $currentAll) {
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

    public function more(): void
    {
        $this->shown += Pages::PER_PAGE;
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
        $this->shown = Pages::PER_PAGE;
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
        $this->shown = Pages::PER_PAGE;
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
        $this->draft = $this->query();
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

    public function render()
    {
        $cat = $this->viewCat();
        $raw = $this->query();
        $picked = $this->isAll() ? (($this->sheet && $this->sheetPicked !== '' ? $this->sheetPicked : $this->kategori) ?: null) : $cat;
        // Halaman pendarat /{type}/{cat}/{area}: setiap ?area= dijawab di alamat pendarat itu
        // (tanpa lompatan); area dari path dipasang sendiri oleh mount() ke $raw['area'].
        $p = Pages::listing($this->type, $this->isAll() ? null : $this->cat, $this->area, $raw, $this->shown, $picked, asQuery: $this->area !== null, sheetPicked: $this->sheet ? $this->sheetPicked : '');
        $sheetCount = null;
        $draftQuery = null;
        if ($this->sheet) {
            $draftAreas = Filters::areas($this->draftArea);
            $dq = Filters::normalize(Filters::defs($this->type, $cat), $this->draft);
            $draftQuery = $dq + ($draftAreas ? ['area' => implode(',', $draftAreas)] : []);
            $sheetCount = Pages::countFor($this->type, $cat, $draftAreas ?: null, $dq);
        }

        return view('livewire.listing', ['p' => $p, 'props' => self::PROPS, 'sheetCount' => $sheetCount, 'draftQuery' => $draftQuery]);
    }
}
