<?php

namespace App\Livewire;

use App\Catalog\Catalog;
use App\Catalog\Filters;
use App\Catalog\Pages;
use App\Catalog\Present;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Listing kategori. Filter tersimpan di query string lewat #[Url] (App\Livewire\Url: nilai
 * query non-string diabaikan, bukan TypeError), jadi setiap keadaan, termasuk hasil kosong,
 * tetap bisa dibagikan.
 */
class Listing extends Component
{
    #[Locked]
    public string $type;

    /** Slug kategori, atau '' untuk halaman semua vendor /{type}/vendor. */
    #[Locked]
    public string $cat;

    #[Locked]
    public ?string $area = null;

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

    /**
     * Pencarian di dalam daftar (?q=), sama di semua halaman daftar termasuk /{type}/vendor.
     * Dibaca lewat #[Url] supaya q masuk state Livewire (tidak dobel dengan query alamat:
     * urlQuery() hanya dipakai untuk navigasi halaman semua vendor dan filter biasa).
     */
    #[Url(except: '')]
    public string $q = '';

    public int $shown = Pages::PER_PAGE;

    /** Sheet filter mobile: draf yang belum diterapkan. */
    public bool $sheet = false;

    public ?string $draftArea = null;

    public array $draft = [];

    /** kunci query → nama properti */
    public const PROPS = [
        'kapasitas' => 'kapasitas', 'harga' => 'harga', 'tipe' => 'tipe',
        'catering-bebas' => 'cateringBebas', 'ruang-transit' => 'ruangTransit', 'parkir-100' => 'parkir100',
        'halal' => 'halal', 'av' => 'av', 'bus' => 'bus', 'pkp' => 'pkp', 'terverifikasi' => 'terverifikasi',
    ];

    /**
     * Filter aktif dengan nama query biasa (catering-bebas=1, …), untuk Pages::listing() dan
     * Filters::normalize().
     */
    private function query(): array
    {
        $q = [];
        foreach (self::PROPS as $key => $prop) {
            if ($this->{$prop} !== '') {
                $q[$key] = $this->{$prop};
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

    /**
     * Filter aktif dengan nama properti (cateringBebas=1, …): sama dengan kunci yang ditulis
     * #[Url] di halaman biasa, jadi navigasi Livewire di halaman semua vendor berperilaku sama.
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

    /**
     * Halaman semua vendor (/wedding/vendor): area & kategori dibaca dari query string, sama
     * seperti tautan yang dibuat server (Pages::listing), supaya pindah filter tidak membuang
     * area/kategori. Pilihan filter yang diketik sendiri lewat #[Url] tetap di properti biasa.
     */
    public function mount(): void
    {
        if ($this->isAll()) {
            $a = request()->query('area');
            $this->area = is_string($a) && Catalog::area($a) ? $a : null;
            $k = request()->query('kategori');
            $this->kategori = is_string($k) && Catalog::hasCategory($this->type, $k) ? $k : '';
        }
        // Pencarian dari URL (termasuk referer permintaan Livewire) dirapikan dengan aturan yang
        // sama dengan Pages::listing. Nilai pertama dari #[Url] menang saat mount.
        $this->q = Pages::searchQuery(['q' => $this->q !== '' ? $this->q : request()->query('q')]);
    }

    /**
     * Kategori yang sedang dilihat: $cat biasa, atau di halaman semua vendor kategori pilihan
     * (null = Semua). Saat sheet mobile terbuka, pilihan chip di sheet ($sheetPicked) yang
     * dipakai untuk hitungan & filter draf; di luar sheet, mount() membaca ?kategori=.
     */
    private function viewCat(): ?string
    {
        if (! $this->isAll()) {
            return $this->cat;
        }
        $k = ($this->sheet && $this->sheetPicked !== '') ? $this->sheetPicked : $this->kategori;

        return ($k !== '' && Catalog::hasCategory($this->type, $k)) ? $k : null;
    }

    public function updated(string $name): void
    {
        if ($this->isAll() && $name === 'kategori') {
            // Pilihan kategori -> alamat kategori itu (navigasi penuh, seperti <select> di fbar).
            if (! Catalog::hasCategory($this->type, $this->kategori)) {
                $this->kategori = '';
            }
            $this->shown = Pages::PER_PAGE;
            $this->navigate($this->urlQuery(), 'daftar');

            return;
        }
        if ($name === 'q') {
            $this->shown = Pages::PER_PAGE;
            if ($this->isAll()) {
                // Navigasi membawa $this->q (termasuk yang baru), apa adanya seperti #[Url] di
                // halaman biasa; q yang dirapikan akan dirapikan lagi di mount() tujuan.
                $this->navigate($this->urlQuery());

                return;
            }
            $this->q = Pages::searchQuery(['q' => $this->q]);

            return;
        }
        if (in_array($name, self::PROPS, true) || $name === 'urut') {
            $this->shown = Pages::PER_PAGE;
            if ($name === 'urut') {
                if ($this->urut === 'editor') {
                    $this->urut = '';
                }
                if ($this->isAll()) {
                    // Halaman semua vendor: alamat membawa area, kategori, dan filter (query string),
                    // jadi setiap perubahan dinavigasi ulang.
                    $this->navigate($this->urlQuery());
                }
                return;
            }
            if ($this->isAll()) {
                $this->navigate($this->urlQuery());
            }
        }
    }

    /**
     * Navigasi ke halaman semua vendor dengan filter $q (kategori & area dipertahankan).
     * Halaman ini satu alamat, jadi keadaan disimpan di query string alamat — sama seperti tautan
     * server: ?kategori=venue&area=jakarta-selatan&tipe=outdoor&urut=harga.
     */
    private function navigate(array $q, ?string $anchor = null): void
    {
        // kunci query memakai nama properti/alias (kategori, area, tipe, catering-bebas, …): sama
        // dengan #[Url] di halaman biasa, jadi navigasi Livewire tidak berubah-ubah antara keduanya.
        // q pencarian bukan filter PROPS: dipertahankan di setiap navigasi selama masih ada.
        $search = array_filter(['q' => $this->q]);
        $this->redirect(Present::allVendorsPath($this->type, ['area' => $this->area] + array_filter(['kategori' => $this->kategori]) + $search + $q, $anchor), navigate: true);
    }

    /** Pilihan kategori di sheet mobile ('' = belum); berlaku selama sheet terbuka. */
    #[Locked]
    public string $sheetPicked = '';

    public function toggle(string $key): void
    {
        if (isset(self::PROPS[$key])) {
            $prop = self::PROPS[$key];
            $val = $this->{$prop} === '1' ? '' : '1';
            $this->shown = Pages::PER_PAGE;
            if ($this->isAll()) {
                // Semua vendor: alamat berubah (area/kategori/filter di query string), jadi navigasi.
                $this->navigate(array_merge($this->urlQuery(), [$prop => $val]));

                return;
            }
            $this->{$prop} = $val;
        }
    }

    public function remove(string $key): void
    {
        if (isset(self::PROPS[$key])) {
            $this->shown = Pages::PER_PAGE;
            if ($this->isAll()) {
                // Kembalikan nilai dulu: chip ✕ adalah tautan server, dan navigate() menggabungkan
                // properti aktif dengan $q (filter terbaru menang).
                $this->{self::PROPS[$key]} = '';
                $this->navigate([]);

                return;
            }
            $this->{self::PROPS[$key]} = '';
        }
    }

    /** Hapus pencarian (✕ di "Hasil untuk '…'"): daftar kembali tanpa q. */
    public function clearSearch(): void
    {
        $this->shown = Pages::PER_PAGE;
        $this->q = '';
        if ($this->isAll()) {
            // urlQuery() sudah memuat filter (nama properti) dan urutan; area & kategori dibaca
            // dari properti sendiri di mount(), jadi ditambahkan eksplisit.
            $this->redirect(Present::allVendorsPath($this->type, ['kategori' => $this->kategori, 'area' => $this->area] + $this->urlQuery()), navigate: true);

            return;
        }
    }

    public function more(): void
    {
        $this->shown += Pages::PER_PAGE;
    }

    public function openSheet(): void
    {
        // Draf hanya filter: q bukan filter (draf q dibawa terpisah saat applySheet).
        $this->draft = array_diff_key($this->query(), ['urut' => 1, 'q' => 1]);
        $this->draftArea = $this->area;
        $this->sheetPicked = '';
        $this->sheet = true;
    }

    public function closeSheet(): void
    {
        if ($this->sheet) {
            // Pilihan chip di sheet dibuang; daftar kembali ke kategori di alamat.
            $this->sheetPicked = '';
        }
        $this->sheet = false;
    }

    public function sheetReset(): void
    {
        $this->draft = [];
        $this->draftArea = null;
    }

    public function sheetArea(string $slug): void
    {
        $this->draftArea = $this->draftArea === $slug || ! Catalog::area($slug) ? null : $slug;
    }

    /** Pilihan kategori di sheet mobile (halaman semua vendor): '' = Semua. */
    public function sheetCat(string $slug): void
    {
        if ($slug !== '' && ! Catalog::hasCategory($this->type, $slug)) {
            return;
        }
        $this->sheetPicked = $slug;
        // Buang draf filter yang tidak dikenal kategori baru.
        $this->draft = Filters::normalize(Filters::defs($this->type, $slug === '' ? null : $slug), $this->draft);
    }

    public function sheetBand(string $key, string $id): void
    {
        if (($this->draft[$key] ?? null) === $id) {
            unset($this->draft[$key]);
        } else {
            $this->draft[$key] = $id;
        }
    }

    public function sheetFlag(string $key): void
    {
        if (($this->draft[$key] ?? null) === '1') {
            unset($this->draft[$key]);
        } else {
            $this->draft[$key] = '1';
        }
    }

    public function applySheet(): void
    {
        $cat = $this->isAll() ? (($this->sheetPicked !== '' ? $this->sheetPicked : $this->kategori) ?: null) : $this->cat;
        $q = Filters::normalize(Filters::defs($this->type, $cat), $this->draft);
        if ($this->urut !== '') {
            $q['urut'] = $this->urut;
        }
        if ($this->q !== '') {
            $q['q'] = $this->q;
        }
        // Nama query = nama properti (alias #[Url]).
        $q = array_combine(array_map(fn ($k) => self::PROPS[$k] ?? $k, array_keys($q)), array_values($q));
        $this->sheet = false;
        // Sheet mobile selalu menerapkan ke alamat kategorinya: /{type}/{cat}?… atau
        // /{type}/vendor?kategori=&area=…&… (menukar area & kategori sekaligus).
        $url = $this->isAll()
            ? Present::allVendorsPath($this->type, ['kategori' => $this->sheetPicked !== '' ? $this->sheetPicked : $this->kategori, 'area' => $this->draftArea] + $q)
            : Present::listingPath($this->type, $this->cat, $this->draftArea, $q);
        // Sesudah navigasi alamat dibaca ulang (mount); pilihan sheet cukup untuk komponen ini saja.
        $this->sheetPicked = '';
        $this->redirect($url, navigate: true);
    }

    public function render()
    {
        $cat = $this->viewCat();
        // Halaman semua vendor: area & kategori terbaca di mount() dan disimpan di properti ini;
        // query() tidak membawa keduanya, jadi dikirim sebagai query mentah seperti halaman biasa.
        $raw = $this->query();
        if ($this->isAll()) {
            $raw += array_filter(['kategori' => $this->kategori, 'area' => $this->area]);
        }
        $p = Pages::listing($this->type, $this->isAll() ? null : $this->cat, $this->area, $raw, $this->shown, $cat ?? '');
        $draftQuery = Filters::normalize(Filters::defs($this->type, $cat), $this->draft);
        if ($this->q !== '') {
            $draftQuery['q'] = $this->q;
        }
        $sheetCount = $this->sheet
            ? Pages::countFor($this->type, $cat, $this->draftArea, $draftQuery)
            : null;

        return view('livewire.listing', ['p' => $p, 'props' => self::PROPS, 'sheetCount' => $sheetCount]);
    }
}
