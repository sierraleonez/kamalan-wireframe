<?php

namespace App\Filament\Resources\Vendors;

use App\Catalog\Present;
use App\Catalog\Specs;
use App\Filament\Resources\Vendors\Pages\CreateVendor;
use App\Filament\Resources\Vendors\Pages\EditVendor;
use App\Filament\Resources\Vendors\Pages\ListVendors;
use App\Models\Area;
use App\Models\Category;
use App\Models\Vendor;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ViewField;
use Filament\Resources\Resource;
use Filament\Support\RawJs;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class VendorResource extends Resource
{
    /**
     * Skrip pengisi slug dari Nama di browser (afterStateUpdatedJs), hanya dipasang di halaman create.
     * Dipanggil Filament sebagai eval(...) dengan $state (nama baru), $old (nama sebelumnya; Alpine
     * mengirim nilai awal field pada perubahan pertama, jadi sudah terisi), $get, dan $set.
     * Hanya mengisi kalau slug kosong atau masih slugify(nama sebelumnya); aturan Str::slug dipadankan
     * di slugify (aksen dibuang, '&' dibuang, '@' -> 'at', deret non [a-z0-9] jadi '-').
     */
    public static function slugFromNameJs(): string
    {
        $slugify = "v => String(v ?? '').normalize('NFD').replace(/[\\u0300-\\u036f]/g, '').toLowerCase().replace(/&/g, '').replace(/@/g, ' at ').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '')";

        return <<<JS
        (() => { const slugify = {$slugify}; const current = String(\$get('slug') ?? ''); const prev = \$old ?? ''; if (current === '' || current === slugify(prev)) \$set('slug', slugify(\$state)); })()
        JS;
    }

    protected static ?string $model = Vendor::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static string|\UnitEnum|null $navigationGroup = 'Katalog';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'vendor';

    protected static ?string $pluralModelLabel = 'Vendor';

    protected static ?string $recordTitleAttribute = 'name';

    /** Tautan halaman publik vendor, di jenis acara pertamanya. */
    public static function publicUrl(Vendor $v): ?string
    {
        $occ = $v->occasions->first();

        return $occ ? url('/'.$occ->slug.'/'.$v->category->slug.'/'.$v->slug) : null;
    }

    /**
     * Yang belum diisi dan perlu dilengkapi tim: alamat, foto, dan untuk venue Sorotan yang wajib
     * (vendor lama belum punya). Filter "Belum lengkap" (incompleteQuery) harus sejalan dengan ini.
     */
    public static function missing(Vendor $v): array
    {
        $venue = $v->category?->slug === 'venue';

        return array_values(array_filter([
            blank(trim((string) $v->address)) ? 'alamat' : null,
            ($v->vendor_photos_count ?? $v->vendorPhotos->count()) === 0 ? 'foto' : null,
            $venue && (blank($v->open_from) || blank($v->open_to)) ? 'jam operasional' : null,
            $venue && blank($v->cap_max) ? 'kapasitas maksimal' : null,
            $venue && blank($v->setting) ? 'tipe' : null,
            $venue && blank($v->specs['duration_hours'] ?? null) ? 'minimum jam sewa' : null,
        ]));
    }

    public static function incompleteQuery(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('address')->orWhere('address', '')->orWhereDoesntHave('vendorPhotos')
            ->orWhere(fn (Builder $w) => $w->whereHas('category', fn (Builder $c) => $c->where('slug', 'venue'))
                ->where(fn (Builder $x) => $x->whereNull('open_from')->orWhereNull('open_to')->orWhereNull('cap_max')
                    ->orWhereNull('setting')->orWhere('setting', '')->orWhereNull('specs->duration_hours'))));
    }

    /**
     * Pilihan tetap bagian Sorotan tiap kategori: [kolom => [label => opsi]]. Admin bisa menambah /
     * mengganti daftar per kategori di halaman Kategori (kolom JSON categories.highlights);
     * default di sini dipakai kalau daftar itu kosong.
     *
     * - venue: jam operasional, kapasitas, tipe (setting), minimum jam sewa.
     * - catering: halal, minimum order, service style (teks bebas + pilihan).
     * - hiburan: tipe Band / DJ / MC / Singer (teks bebas + pilihan) + minimal durasi + area layanan.
     * - dekorasi: area layanan + tipe Indoor / Outdoor / both (setting) +
     *   pemasangan termasuk / tidak (decor_installation) + kustomisasi ya / tidak (decor_customization).
     * - beauty: tipe MUA / sewa pakaian / Salon (styling_type, teks bebas + pilihan) + area layanan + home service.
     * - dokumentasi: tipe (photo/video/live streaming/wedding content creator/photo + video) + area layanan + minimal durasi.
     * - av-produksi: layanan (pilihan tetap) + kapasitas + tipe (setting) + operator.
     * - souvenir: tipe (Souvenir Dikirim / Souvenir + Booth) + minimum order + kustomisasi.
     */
    public const HIGHLIGHT_OPTIONS = [
        'dekorasi' => ['setting' => ['indoor' => 'Indoor', 'outdoor' => 'Outdoor', 'both' => 'Indoor + outdoor']],
        'hiburan' => ['entertainment_type' => ['Band', 'DJ', 'MC', 'Singer']],
        'beauty' => ['styling_type' => ['MUA', 'Sewa pakaian', 'Salon']],
        'catering' => ['service_style' => ['Self service', 'Buffet', 'Full service', 'Stall']],
        'dokumentasi' => ['doc_type' => ['Photo', 'Video', 'Live streaming', 'Wedding content creator', 'Photo + Video']],
        'av-produksi' => ['av_scope' => ['Sound only', 'Lighting only', 'LED / visual', 'Staging / rigging', 'Full AV package']],
        'souvenir' => ['souvenir_type' => ['Souvenir Dikirim', 'Souvenir + Booth']],
    ];

    /** Pilihan Sorotan untuk kategori terpilih: bawaan HIGHLIGHT_OPTIONS, ditimpa isian admin kalau ada. */
    public static function highlightOptions(?Category $category): array
    {
        $slug = $category?->slug;
        $default = self::HIGHLIGHT_OPTIONS[$slug] ?? [];
        $own = is_array($category?->highlights) ? $category->highlights : [];

        return array_replace($default, array_filter($own, fn ($v) => is_array($v) && $v !== []));
    }

    /**
     * Daftar opsi Layanan AV (pilihan tetap) sebagai pasangan nilai => label (Filament memakai KEY
     * array sebagai nilai opsi). Nilai lama yang tersimpan dan tidak ada di daftar (mis. data sebelum
     * pilihan dikunci) ikut dimasukkan supaya tidak terhapus saat form edit disimpan.
     *
     * @return array<string, string>
     */
    public static function avScopeOptions(?Category $category, ?string $legacy = null): array
    {
        $values = array_values(array_map('strval', (array) (self::highlightOptions($category)['av_scope']
            ?? ['Sound only', 'Lighting only', 'LED / visual', 'Staging / rigging', 'Full AV package'])));
        if (filled($legacy) && ! in_array($legacy, $values, true)) {
            $values[] = $legacy;
        }

        return array_combine($values, $values);
    }

    private static function cat(Get $get): ?string
    {
        return self::category($get)?->slug;
    }

    /** Isian rincian dari Specs: satu per kunci, tampil kalau kunci itu dipakai kategori terpilih. */
    private static function specInputs(): array
    {
        $keys = [];
        foreach (Category::pluck('slug') as $slug) {
            $keys += Specs::fields($slug);
        }
        unset($keys['duration_hours']); // "Minimum jam sewa" ada di Sorotan
        unset($keys['min_order']); // "Minimum order" souvenir ada di Sorotan
        unset($keys['takeout_max']); // "Takeout maksimal" tidak ditampilkan di form (dihapus dari Sorotan maupun Fasilitas)
        // "Minimal durasi" (hiburan, dokumentasi, AV) ada di Sorotan
        $keys += array_splice($keys, array_search('dp_percent', array_keys($keys), true), 1); // DP paling akhir

        return array_map(fn (string $key) => TextInput::make('specs.'.$key)
            ->numeric()->minValue(0)
            ->label(fn (Get $get) => Specs::fields(self::cat($get) ?? '')[$key]['label'] ?? $key)
            ->suffix(fn (Get $get) => Specs::fields(self::cat($get) ?? '')[$key]['unit'] ?? null)
            ->visible(fn (Get $get) => isset(Specs::fields(self::cat($get) ?? '')[$key])
                && ! ($key === 'duration_min' && in_array(self::cat($get), ['hiburan', 'dokumentasi', 'av-produksi'], true))
                && ! ($key === 'corkage' && $get('catering_bebas')))
            ->helperText(match ($key) {
                'overtime' => 'Kosongkan kalau tidak ditampilkan.',
                default => 'Kosongkan kalau tidak ditampilkan di Fasilitas.',
            }), array_keys($keys));
    }

    private static function category(Get $get): ?Category
    {
        return $get('category_id') ? Category::find($get('category_id')) : null;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            // 1. Dasar (termasuk kontak)
            Section::make('Dasar')->columns(2)->components([
                TextInput::make('name')->label('Nama')->required()->maxLength(120)
                    // Slug diisi di browser (tanpa request Livewire): nama tidak pernah ditulis balik dari server.
                    ->afterStateUpdatedJs(fn (string $operation): ?string => $operation === 'create' ? self::slugFromNameJs() : null),
                TextInput::make('slug')
                    // Saat membuat, slug kosong diisi Str::slug(nama) di server (CreateVendor) sebelum aturan validasi;
                    // slug tetap wajib bila nama juga kosong.
                    ->required(fn (Get $get, string $operation) => $operation !== 'create' || blank($get('name')))
                    ->maxLength(120)->unique(ignoreRecord: true)->regex('/^[a-z0-9-]+$/')
                    ->helperText(fn (string $operation) => $operation === 'create'
                        ? 'Bagian URL, terisi otomatis dari nama. Setelah dibuat, mengubahnya memutus tautan lama.'
                        : 'Bagian URL. Mengubahnya memutus tautan lama.'),
                Select::make('category_id')->label('Kategori')->relationship('category', 'name')->required()->live()
                    ->disabledOn('edit')->helperText(fn (string $operation) => $operation === 'edit' ? 'Kategori menentukan kode referral, jadi tidak bisa diganti.' : null),
                Select::make('area_id')->label('Area')->relationship('area', 'name', fn (Builder $query) => $query->orderBy('sort'))->required()->live(),
                TextInput::make('hood')->label('Kawasan')->maxLength(60)->dehydrateStateUsing(fn (?string $state) => (string) $state)
                    ->datalist(fn (Get $get) => $get('area_id') ? (Area::find($get('area_id'))?->hoods ?? []) : []),
                Textarea::make('address')->label('Alamat')->required()->rows(2)->maxLength(300)->columnSpanFull()
                    ->placeholder('Jl. …, nomor, kelurahan, kota')
                    ->helperText('Alamat lengkap (jalan dan nomor). Tampil di bagian Lokasi halaman vendor.'),
                CheckboxList::make('occasions')->label('Jenis acara')->required()->minItems(1)->columns(3)->columnSpanFull()
                    ->relationship('occasions', 'name', fn (Builder $query, Get $get) => $query->reorder()->orderBy('occasions.sort')
                        ->whereHas('categoryLinks', fn ($l) => $l->where('category_id', $get('category_id') ?: 0)))
                    ->helperText('Acara yang bisa ditangani vendor ini; tiap acara punya tautan vendor sendiri. Hanya jenis acara yang menampilkan kategori ini. Yang pertama dipakai sebagai default tautan WhatsApp.'),
                // Kontak sebagai sub-bagian
                Section::make('Kontak')->columns(3)->columnSpanFull()->compact()->components([
                    TextInput::make('wa')->label('WhatsApp')->required()->regex('/^62\d{8,13}$/')->helperText('Format 628…, tanpa + atau spasi.'),
                    TextInput::make('ig')->label('Instagram')->dehydrateStateUsing(fn (?string $state) => (string) $state)->maxLength(60)->placeholder('@nama'),
                    TextInput::make('web')->label('Situs web')->dehydrateStateUsing(fn (?string $state) => (string) $state)->maxLength(120),
                    TextInput::make('ref')->label('Kode referral')->disabled()->dehydrated(false)->visibleOn('edit')
                        ->helperText('Dipakai di pesan WhatsApp. Tetap selamanya.'),
                ]),
            ]),

            // 2. Sorotan
            Section::make('Sorotan')
                ->description(fn (Get $get) => 'Mengisi kotak fakta di bagian atas halaman vendor; hanya yang terisi yang tampil.'
                    .(self::cat($get) === 'venue' ? ' Untuk venue keempatnya wajib.' : ' Boleh dikosongkan; hanya field yang terisi yang tampil di kotak fakta.'))
                ->columns(3)->visible(fn (Get $get) => filled($get('category_id')))
                ->components([
                    // Kunci dinamis: saat kategori berganti di form hidup, Filament melihat komponennya berganti
                    // sehingga field kategori lama hilang dan field kategori baru muncul (bukan sekadar disembunyikan).
                    // Kunci tetap selama kategori sama supaya isian yang sudah diketik tidak ter-reset.
                    Grid::make(3)->columnSpanFull()
                        ->key(fn (Get $get) => 'sorotan-'.(self::cat($get) ?: 'kosong'), isInheritable: false)
                        ->components([
                        // ---- Venue ----
                        // Jam operasional hanya dipakai venue; kategori lain tidak menampilkannya.
                        Grid::make(2)->components([
                            TimePicker::make('open_from')->label('Jam buka')->seconds(false)
                                ->required(fn (Get $get) => self::cat($get) === 'venue' || filled($get('open_to'))),
                            TimePicker::make('open_to')->label('Jam tutup')->seconds(false)
                                ->required(fn (Get $get) => self::cat($get) === 'venue' || filled($get('open_from'))),
                        ])->columnSpan(1)->visible(fn (Get $get) => self::cat($get) === 'venue'),
                        TextInput::make('cap_max')->numeric()->minValue(1)
                            ->rules([fn (Get $get) => function (string $attribute, mixed $value, \Closure $fail) use ($get) {
                                // AV hanya punya satu kolom Kapasitas (cap_max); cap_min tidak dipakai.
                                if (self::cat($get) !== 'av-produksi' && filled($get('cap_min')) && filled($value) && (float) $value < (float) $get('cap_min')) {
                                    $fail('Kapasitas maksimal tidak boleh lebih kecil dari kapasitas minimum.');
                                }
                            }])
                            ->label(fn (Get $get) => self::cat($get) === 'av-produksi' ? 'Kapasitas' : 'Kapasitas maksimal')
                            ->suffix(fn (Get $get) => self::cat($get) === 'av-produksi' ? 'tamu' : null)
                            ->required(fn (Get $get) => self::cat($get) === 'venue')
                            ->visible(fn (Get $get) => in_array(self::cat($get), ['venue', 'av-produksi'], true)),
                        Select::make('setting')->label('Tipe')
                            ->options(fn (Get $get) => self::highlightOptions(self::category($get))['setting']
                                ?? ['indoor' => 'Indoor', 'outdoor' => 'Outdoor', 'both' => 'Indoor + outdoor'])
                            ->required(fn (Get $get) => self::cat($get) === 'venue')
                            ->visible(fn (Get $get) => in_array(self::cat($get), ['venue', 'dekorasi', 'av-produksi'], true)),
                        TextInput::make('specs.duration_hours')->label('Minimum jam sewa')->numeric()->minValue(1)->suffix('jam')
                            ->required()->visible(fn (Get $get) => self::cat($get) === 'venue')
                            ->helperText('Lama sewa dasar yang sudah termasuk di harga mulai.'),
                        TextInput::make('cap_min')->numeric()->minValue(1)
                            ->label(fn (Get $get) => match (self::cat($get)) {
                                'catering' => 'Minimum order', 'eo' => 'Skala acara dari', default => 'Kapasitas dari'
                            })
                            ->suffix(fn (Get $get) => match (self::cat($get)) {
                                'catering' => 'pax', 'eo' => 'orang', default => null
                            })
                            ->visible(fn (Get $get) => in_array(self::cat($get), ['venue', 'catering', 'eo'], true)),
                        // ---- Catering ----
                        Select::make('halal')->label('Halal')->options(['certified' => 'Certified', 'no' => 'No', 'unknown' => 'Unknown'])
                            ->dehydrateStateUsing(fn (?string $state) => $state ?: 'unknown')
                            ->visible(fn (Get $get) => self::cat($get) === 'catering'),
                        TextInput::make('service_style_text')->label('Service style')->maxLength(120)
                            ->datalist(fn (Get $get) => array_values(self::highlightOptions(self::category($get))['service_style'] ?? ['Self service', 'Buffet', 'Full service', 'Stall']))
                            ->placeholder('Pilih atau ketik, mis. Buffet')
                            ->visible(fn (Get $get) => self::cat($get) === 'catering'),
                        // ---- Hiburan ----
                        TextInput::make('entertainment_type')->label('Tipe')->maxLength(60)
                            ->datalist(fn (Get $get) => array_values(self::highlightOptions(self::category($get))['entertainment_type'] ?? ['Band', 'DJ', 'MC', 'Singer']))
                            ->placeholder('Pilih atau ketik, mis. Band')
                            ->visible(fn (Get $get) => self::cat($get) === 'hiburan'),
                        TextInput::make('specs.duration_min')->label('Minimal durasi')->numeric()->minValue(1)->suffix('jam')
                            ->visible(fn (Get $get) => in_array(self::cat($get), ['hiburan', 'dokumentasi', 'av-produksi'], true))
                            ->helperText(fn (Get $get) => match (self::cat($get)) {
                                'hiburan' => 'Durasi sewa minimum yang sudah termasuk di harga mulai.',
                                'dokumentasi' => 'Lama liputan minimum yang sudah termasuk di harga mulai.',
                                'av-produksi' => 'Lama sewa minimum yang sudah termasuk di harga mulai.',
                                default => null,
                            }),
                        TextInput::make('service_area')->label('Area layanan')->maxLength(120)
                            ->placeholder('mis. Jabodetabek, Bandung')
                            ->visible(fn (Get $get) => in_array(self::cat($get), ['hiburan', 'dekorasi', 'beauty', 'dokumentasi'], true)),
                        // ---- Dekorasi ----
                        Select::make('decor_installation')->label('Pemasangan')->options(['included' => 'Termasuk', 'excluded' => 'Tidak termasuk'])
                            ->placeholder('Pilih')
                            ->dehydrateStateUsing(fn ($state) => match ($state) { 'included' => true, 'excluded' => false, default => null })
                            ->formatStateUsing(fn ($state) => $state === null ? null : ((bool) $state ? 'included' : 'excluded'))
                            ->visible(fn (Get $get) => self::cat($get) === 'dekorasi'),
                        Select::make('decor_customization')->label('Kustomisasi')->options(['yes' => 'Ya', 'no' => 'Tidak'])
                            ->placeholder('Pilih')
                            ->dehydrateStateUsing(fn ($state) => $state === null || $state === '' ? null : ($state === 'yes' || $state === 1 || $state === true || $state === '1'))
                            ->formatStateUsing(fn ($state) => $state === null ? null : ((bool) $state ? 'yes' : 'no'))
                            ->visible(fn (Get $get) => self::cat($get) === 'dekorasi'),
                        // ---- Beauty and Styling ----
                        TextInput::make('styling_type')->label('Tipe')->maxLength(60)
                            ->datalist(fn (Get $get) => array_values(self::highlightOptions(self::category($get))['styling_type'] ?? ['MUA', 'Sewa pakaian', 'Salon']))
                            ->placeholder('Pilih atau ketik, mis. MUA')
                            ->visible(fn (Get $get) => self::cat($get) === 'beauty'),
                        Select::make('home_service')->label('Home service')->options(['yes' => 'Ya', 'no' => 'Tidak'])
                            ->placeholder('Pilih')
                            ->dehydrateStateUsing(fn ($state) => $state === null || $state === '' ? null : ($state === 'yes' || $state === 1 || $state === true || $state === '1'))
                            ->formatStateUsing(fn ($state) => $state === null ? null : ((bool) $state ? 'yes' : 'no'))
                            ->visible(fn (Get $get) => self::cat($get) === 'beauty'),
                        // ---- Dokumentasi ----
                        TextInput::make('doc_type')->label('Tipe')->maxLength(60)
                            ->datalist(fn (Get $get) => array_values(self::highlightOptions(self::category($get))['doc_type'] ?? ['Photo', 'Video', 'Live streaming', 'Wedding content creator', 'Photo + Video']))
                            ->placeholder('Pilih atau ketik, mis. Photo')
                            ->visible(fn (Get $get) => self::cat($get) === 'dokumentasi'),
                        // ---- Audio Visual ----
                        // Pilihan tetap (tanpa teks bebas). Nilai lama di luar daftar tetap dimasukkan sebagai
                        // opsi supaya membuka dan menyimpan form edit tidak menghapusnya (avScopeOptions).
                        Select::make('av_scope')->label('Layanan')
                            ->options(fn (Get $get, ?Vendor $record) => self::avScopeOptions(self::category($get), $record?->av_scope))
                            // Nilai lama di luar daftar tetap lolos validasi (selama masih sama dengan yang tersimpan).
                            ->in(fn (Get $get, ?Vendor $record) => array_keys(self::avScopeOptions(self::category($get), $record?->av_scope)))
                            ->dehydrateStateUsing(fn ($state) => $state ?: null)
                            ->visible(fn (Get $get) => self::cat($get) === 'av-produksi'),
                        Select::make('av_operator')->label('Operator')->options(['included' => 'Included', 'excluded' => 'Not included'])
                            ->placeholder('Pilih')
                            ->dehydrateStateUsing(fn ($state) => match ($state) { 'included' => true, 'excluded' => false, default => null })
                            ->formatStateUsing(fn ($state) => $state === null ? null : ((bool) $state ? 'included' : 'excluded'))
                            ->visible(fn (Get $get) => self::cat($get) === 'av-produksi'),
                        // ---- Souvenir ----
                        TextInput::make('souvenir_type')->label('Tipe')->maxLength(60)
                            ->datalist(fn (Get $get) => array_values(self::highlightOptions(self::category($get))['souvenir_type'] ?? ['Souvenir Dikirim', 'Souvenir + Booth']))
                            ->placeholder('Pilih atau ketik, mis. Souvenir Dikirim')
                            ->visible(fn (Get $get) => self::cat($get) === 'souvenir'),
                        TextInput::make('specs.min_order')->label('Minimum order')->numeric()->minValue(1)->suffix('pcs')
                            ->visible(fn (Get $get) => self::cat($get) === 'souvenir'),
                        Select::make('souvenir_customization')->label('Kustomisasi')->options(['yes' => 'Ya', 'no' => 'Tidak'])
                            ->placeholder('Pilih')
                            ->dehydrateStateUsing(fn ($state) => $state === null || $state === '' ? null : ($state === 'yes' || $state === 1 || $state === true || $state === '1'))
                            ->formatStateUsing(fn ($state) => $state === null ? null : ((bool) $state ? 'yes' : 'no'))
                            ->visible(fn (Get $get) => self::cat($get) === 'souvenir'),
                    ]),
                ]),

            // 2b. Harga (setelah Sorotan)
            Section::make('Harga')
                ->columns(3)->visible(fn (Get $get) => filled($get('category_id')))
                ->components([
                    TextInput::make('price')->label('Harga mulai')->required()
                        ->mask(RawJs::make(<<<'JS'
                            $input.replace(/[^0-9]/g, '').replace(/\B(?=(\d{3})+(?!\d))/g, '.')
                        JS))
                        ->dehydrateStateUsing(fn ($state) => (int) str_replace('.', '', $state))
                        ->formatStateUsing(fn ($state) => $state ? number_format((int) $state, 0, ',', '.') : ''),
                    TextInput::make('price_note')->label('Catatan harga')->maxLength(200)->columnSpanFull()
                        ->placeholder('mis. Belum termasuk catering dan dekorasi')
                        ->helperText('Tampil di bawah harga di halaman vendor. Kosongkan kalau tidak mau menampilkan catatan.'),
                ]),

            // 3. Teks halaman (deskripsi wajib)
            Section::make('Teks halaman')
                ->description('Semua teks di halaman vendor. Kolom yang dikosongkan saat membuat vendor tetap kosong di halaman (tidak diisi template); teks yang dikosongkan saat edit juga tidak diisi ulang. "Tulis ulang dari rincian" (di halaman edit) mengisi ulang semuanya dari rincian.')
                ->collapsible()
                ->components([
                    Textarea::make('writeup')->label('Deskripsi')->rows(6)
                        ->helperText('Paragraf pertama jadi pembuka. Pisahkan paragraf dengan baris kosong. Kosongkan kalau tidak mau menampilkan deskripsi.'),
                    Repeater::make('faqs')->label('Tanya jawab')
                        ->schema([
                            TextInput::make('q')->label('Pertanyaan')->required()->maxLength(160),
                            Textarea::make('a')->label('Jawaban')->required()->rows(2),
                        ])
                        ->reorderable()->collapsible()->defaultItems(0)->addActionLabel('Tambah pertanyaan')
                        ->itemLabel(fn (array $state) => $state['q'] ?? null),
                ]),

            // 4. Fasilitas (termasuk paket harga)
            Section::make('Fasilitas')
                ->heading(fn (Get $get) => 'Fasilitas '.(self::category($get)?->name ?? ''))
                ->description('Isian di bawah tampil otomatis sebagai poin Fasilitas di halaman vendor, tapi hanya yang terisi atau dinyalakan. Poin bebas ada di daftar paling bawah. Kalau semuanya kosong, bagian Fasilitas disembunyikan.')
                ->columns(3)
                ->visible(fn (Get $get) => filled($get('category_id')))
                ->components([
                    ...self::specInputs(),
                    TextInput::make('catering_type')->label('Tipe katering')->maxLength(60)
                        ->placeholder('mis. Prasmanan, Box, Buffet')
                        ->helperText('Tampil sebagai poin Fasilitas di halaman vendor.')
                        ->visible(fn (Get $get) => self::cat($get) === 'catering'),
                    TextInput::make('parkir')->label('Parkir mobil')->numeric()->default(0)->minValue(0)->helperText('0 = tidak ditampilkan.')
                        ->visible(fn (Get $get) => self::cat($get) === 'venue'),
                    TextInput::make('bus')->numeric()->default(0)->minValue(0)
                        ->label(fn (Get $get) => self::cat($get) === 'eo' ? 'Parkir bus di venue rekanan' : 'Parkir bus')
                        ->visible(fn (Get $get) => in_array(self::cat($get), ['venue', 'eo'], true)),
                    Grid::make(3)->columnSpanFull()->components([
                        Toggle::make('rooftop')->label('Rooftop')->visible(fn (Get $get) => self::cat($get) === 'venue'),
                        Toggle::make('transit')->label('Ada ruang transit')->visible(fn (Get $get) => self::cat($get) === 'venue'),
                        Toggle::make('catering_bebas')->label('Catering bebas')->live()->visible(fn (Get $get) => self::cat($get) === 'venue'),
                        Toggle::make('av')->label('Sound & lighting sendiri')->visible(fn (Get $get) => in_array(self::cat($get), ['venue', 'eo'], true)),
                        Toggle::make('pkp')->label('PKP (faktur pajak)'),
                    ]),
                    Repeater::make('included')->label('Poin fasilitas lain')->columnSpanFull()
                        ->helperText('Tampil di bawah poin otomatis, dengan format "poin — keterangan".')
                        ->schema([
                            TextInput::make('label')->label('Poin')->required()->maxLength(120),
                            TextInput::make('note')->label('Keterangan')->maxLength(160),
                        ])
                        ->columns(2)->reorderable()->defaultItems(0)->addActionLabel('Tambah poin'),
                    Section::make('Paket harga')
                        ->description('Gambar paket harga (paket pricing) vendor.')
                        ->collapsible()->collapsed()
                        ->columnSpanFull()
                        ->schema([
                            Grid::make(['default' => 1, 'lg' => 2])->schema([
                                FileUpload::make('new_package_photos')
                                    ->label('Tambah gambar paket')
                                    ->multiple()->image()->storeFiles(false)
                                    ->maxSize(15 * 1024)
                                    ->maxFiles(config('media.vendor_max_photos', 30))
                                    ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/avif'])
                                    ->helperText('Klik atau seret beberapa gambar paket (JPG, PNG, WebP; maks. 15 MB per gambar).'),
                                Group::make([
                                    Textarea::make('new_package_urls')
                                        ->label('Atau tempel link gambar')
                                        ->rows(3)
                                        ->placeholder("https://…\nhttps://…")
                                        ->helperText('Satu link per baris.'),
                                    Actions::make([
                                        Action::make('addPackageLinks')
                                            ->label('Tambah dari link')
                                            ->icon(Heroicon::OutlinedArrowDownTray)
                                            ->color('gray')
                                            ->visible(fn (string $operation) => $operation === 'edit')
                                            ->action(function (Get $get, Set $set, $livewire) {
                                                $livewire->addPackageLinks((string) $get('new_package_urls'));
                                                $set('new_package_urls', null);
                                            }),
                                    ])->key('package-link-actions'),
                                ]),
                            ]),
                            Repeater::make('vendorPackages')
                                ->visibleOn('edit')
                                ->hiddenLabel()
                                ->relationship()
                                ->orderColumn('sort')
                                ->reorderable()
                                ->addable(false)
                                ->grid(['default' => 1, 'md' => 2, 'xl' => 3])
                                ->itemLabel(fn (array $state) => filled($state['caption'] ?? null) ? $state['caption'] : 'Gambar paket')
                                ->schema([
                                    ViewField::make('preview')
                                        ->view('filament.vendor-package-preview')
                                        ->dehydrated(false),
                                    TextInput::make('caption')
                                        ->label('Keterangan')->maxLength(160)
                                        ->placeholder('mis. Paket Hemat, Paket Premium'),
                                ]),
                        ]),
                ]),

            // 5. Foto
            Section::make('Foto')
                ->description(fn (string $operation) => $operation === 'create'
                    ? 'Wajib minimal satu foto. Foto diunggah saat vendor dibuat; urutan dan keterangan bisa diatur setelahnya. Foto pertama jadi sampul di kartu vendor.'
                    : 'Foto langsung masuk begitu selesai diunggah. Foto pertama jadi sampul di kartu vendor; seret untuk mengubah urutan. Urutan, keterangan dan penghapusan berlaku setelah Simpan.')
                ->collapsible()
                ->components([
                    Grid::make(['default' => 1, 'lg' => 2])->components([
                        FileUpload::make('new_photos')
                            ->label('Tambah foto')
                            ->multiple()
                            ->image()
                            ->storeFiles(false)
                            ->maxSize(15 * 1024)
                            ->maxFiles(config('media.vendor_max_photos'))
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/avif'])
                            ->helperText('Klik atau seret beberapa foto sekaligus (JPG, PNG, WebP; maks. 15 MB per foto).')
                            ->required(fn (string $operation, Get $get) => $operation === 'create' && blank(trim((string) $get('new_photo_urls'))))
                            ->live()
                            ->afterStateUpdated(fn (FileUpload $component, $livewire, string $operation) => $operation === 'edit'
                                ? $livewire->addPhotoFiles((array) $component->getRawState()) : null)
                            ->extraAlpineAttributes(['x-on:vendor-photos-processed.window' => 'const keys = $event.detail.keys || []; const clean = () => pond && pond.getFiles().filter((f) => keys.includes(f.serverId) && f.status === 5).forEach((f) => pond.removeFile(f.id)); clean(); setTimeout(clean, 500); setTimeout(clean, 1500)']),
                        Group::make([
                            Textarea::make('new_photo_urls')
                                ->label('Atau tempel link gambar')
                                ->rows(3)
                                ->placeholder("https://…\nhttps://…")
                                ->helperText(fn (string $operation) => $operation === 'create' ? 'Satu link per baris; diunduh saat vendor dibuat.' : 'Satu link per baris.'),
                            Actions::make([
                                Action::make('addPhotoLinks')
                                    ->label('Tambah dari link')
                                    ->icon(Heroicon::OutlinedArrowDownTray)
                                    ->color('gray')
                                    ->visible(fn (string $operation) => $operation === 'edit')
                                    ->action(function (Get $get, Set $set, $livewire) {
                                        $livewire->addPhotoLinks((string) $get('new_photo_urls'));
                                        $set('new_photo_urls', null);
                                    }),
                            ])->key('photo-link-actions'),
                        ]),
                    ]),
                    Repeater::make('vendorPhotos')
                        ->visibleOn('edit')
                        ->minItems(fn (Get $get) => blank($get('new_photos')) && blank(trim((string) $get('new_photo_urls'))) ? 1 : 0)
                        ->validationAttribute('foto')
                        ->hiddenLabel()
                        ->relationship()
                        ->orderColumn('sort')
                        ->reorderable()
                        ->addable(false)
                        ->grid(['default' => 1, 'md' => 2, 'xl' => 4])
                        ->itemLabel(fn (array $state) => filled($state['caption'] ?? null) ? $state['caption'] : 'Foto')
                        ->extraItemActions([
                            Action::make('makeCover')
                                ->label('Jadikan sampul')
                                ->icon(Heroicon::OutlinedStar)
                                ->action(function (array $arguments, Repeater $component) {
                                    $items = $component->getState();
                                    $key = $arguments['item'];
                                    $component->state([$key => $items[$key]] + $items);
                                }),
                        ])
                        ->schema([
                            ViewField::make('preview')->view('filament.vendor-photo-preview')->dehydrated(false),
                            TextInput::make('caption')->label('Keterangan')->maxLength(160)->placeholder('mis. Ruang utama, setup round table'),
                        ]),
                ]),

            // 5b. Video (V2: unggah multipart bertanda tangan ke R2 privat; V3 memproses, V4 memutar)
            Section::make('Video')
                ->description('Video profil vendor (MP4, MOV, atau WebM; maks. '.\App\Support\VendorVideoUploads::mbLabel((int) config('media.video.max_bytes')).', '.config('media.video.max_per_vendor').' video per vendor). Setelah diunggah, video diproses di latar belakang dan bisa diputar setelah siap.')
                ->collapsible()
                ->components([
                    ViewField::make('videos_panel')
                        ->hiddenLabel()
                        ->view('filament.vendor-video-section')
                        ->dehydrated(false),
                ]),

            // 6. Verifikasi
            Section::make('Verifikasi')
                ->description('Badge Verified (centang setelah nama) tampil otomatis kalau keempat cek dicentang, berlaku 12 bulan sejak tanggal cek. NIB dan catatan tidak tampil di situs.')
                ->collapsible()
                ->columns(2)
                ->components([
                    Toggle::make('verify_visit')->label('Dikunjungi tim')->live(),
                    Toggle::make('verify_price')->label('Harga dikonfirmasi pengelola')->live(),
                    Toggle::make('verify_nib')->label('Usaha terdaftar (NIB dicek)')->live(),
                    Toggle::make('verify_wa')->label('WhatsApp resmi milik pengelola')->live(),
                    DatePicker::make('verified_on')->label('Tanggal cek')->native(false)->displayFormat('j M Y')->maxDate(now())->live()
                        ->required(fn (Get $get) => $get('verify_visit') && $get('verify_price') && $get('verify_nib') && $get('verify_wa'))
                        ->helperText(function (Get $get) {
                            $all = $get('verify_visit') && $get('verify_price') && $get('verify_nib') && $get('verify_wa');
                            if (! $all) {
                                return 'Belum Verified: centang keempat cek.';
                            }
                            if (! $get('verified_on')) {
                                return 'Isi tanggal cek untuk menyalakan badge.';
                            }
                            $until = Carbon::parse($get('verified_on'))->addMonths(Present::VERIFIED_MONTHS);

                            return ($until->isFuture() ? 'Verified, berlaku sampai ' : 'Kedaluwarsa sejak ').$until->locale('id')->translatedFormat('j F Y').'.';
                        }),
                    TextInput::make('verified_by')->label('Dicek oleh')->maxLength(80),
                    TextInput::make('nib')->label('NIB')->maxLength(40),
                    Textarea::make('verify_note')->label('Catatan internal')->rows(2)->columnSpanFull(),
                ]),

            // 7. Penempatan
            Section::make('Penempatan')->columns(3)->components([
                Toggle::make('promoted')->label('Dipromosikan')->helperText('Ditandai di kartu dan diutamakan di beranda.'),
                TextInput::make('rank')->label('Urutan editor')->numeric()->default(1)->minValue(0)
                    ->helperText('Makin kecil makin atas di listing.'),
                TextInput::make('photos')->label('Jumlah foto')->numeric()->default(0)->minValue(0),
            ]),

            // Statistik (hanya edit)
            Section::make('Statistik')
                ->description('Kunjungan halaman dan simpan dari Umami; klik WhatsApp dihitung di server (tetap akurat walau ada ad blocker). Admin tidak ikut dihitung.')
                ->visibleOn('edit')->collapsible()
                ->components([ViewField::make('stats')->view('filament.vendor-stats')->dehydrated(false)]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['category', 'area', 'occasions', 'vendorPhotos'])->withCount('vendorPhotos')
                ->withSum(['waClicks as wa_30' => fn (Builder $q) => $q->where('day', '>', now()->subDays(30)->toDateString())], 'clicks'))
            ->defaultSort('name')
            ->columns([
                ImageColumn::make('cover')->label('Sampul')
                    ->disk(fn () => config('media.disk'))
                    ->state(fn (Vendor $record) => $record->vendorPhotos->first()?->file('card'))
                    ->width(72)->height(48)->extraImgAttributes(['style' => 'object-fit:cover;border-radius:6px'])
                    ->placeholder('Belum ada'),
                TextColumn::make('name')->label('Nama')->searchable()->sortable(),
                TextColumn::make('category.name')->label('Kategori')->badge(),
                TextColumn::make('area.name')->label('Area')->sortable(),
                TextColumn::make('price')->label('Harga')->sortable()->numeric(),
                TextColumn::make('rank')->label('Urutan')->sortable()->toggleable(),
                TextColumn::make('vendor_photos_count')->label('Foto')->sortable()->formatStateUsing(fn ($state) => $state ? $state.' foto' : '—'),
                IconColumn::make('incomplete')->label('Lengkapi')
                    ->state(fn (Vendor $record) => self::missing($record) !== [])
                    ->icon(fn ($state) => $state ? Heroicon::OutlinedExclamationTriangle : null)->color('warning')
                    ->tooltip(fn (Vendor $record) => self::missing($record) ? 'Belum ada: '.implode(', ', self::missing($record)) : null),
                IconColumn::make('promoted')->label('Promo')->boolean(),
                TextColumn::make('wa_30')->label('Klik WA (30 hari)')->sortable()->placeholder('0'),
                TextColumn::make('verified_on')->label('Verified')->sortable()
                    ->state(fn (Vendor $record) => $record->verifiedUntil())
                    ->formatStateUsing(fn ($state) => ($state->isFuture() ? 's/d ' : 'habis ').$state->locale('id')->translatedFormat('j M Y'))
                    ->color(fn ($state) => $state && $state->isFuture() && $state->gt(now()->addDays(30)) ? 'success' : 'warning')
                    ->placeholder('—'),
                TextColumn::make('ref')->searchable()->toggleable(),
                TextColumn::make('updated_at')->label('Diubah')->since()->sortable()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('category')->label('Kategori')->relationship('category', 'name'),
                SelectFilter::make('area')->label('Area')->relationship('area', 'name'),
                SelectFilter::make('occasions')->label('Jenis acara')->relationship('occasions', 'name'),
                Filter::make('incomplete')->label('Belum lengkap')->toggle()
                    ->query(fn (Builder $query) => self::incompleteQuery($query)),
                TernaryFilter::make('promoted')->label('Dipromosikan'),
                SelectFilter::make('verification')->label('Verifikasi')
                    ->options(['active' => 'Verified', 'recheck' => 'Perlu dicek ulang (habis ≤ 30 hari)', 'none' => 'Belum Verified'])
                    ->query(function (Builder $query, array $data) {
                        $cut = now()->subMonths(Present::VERIFIED_MONTHS);

                        return match ($data['value'] ?? null) {
                            'active' => $query->fullyChecked()->where('verified_on', '>', $cut),
                            'recheck' => $query->fullyChecked()->where('verified_on', '<=', $cut->copy()->addDays(30)),
                            'none' => $query->where(fn (Builder $q) => $q->whereNot(fn (Builder $w) => $w->fullyChecked())->orWhere('verified_on', '<=', $cut)),
                            default => $query,
                        };
                    }),
                TernaryFilter::make('has_photos')->label('Foto')
                    ->trueLabel('Ada foto')->falseLabel('Belum ada foto')
                    ->queries(
                        true: fn (Builder $query) => $query->whereHas('vendorPhotos'),
                        false: fn (Builder $query) => $query->whereDoesntHave('vendorPhotos'),
                    ),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('site')->label('Lihat')->icon(Heroicon::OutlinedArrowTopRightOnSquare)
                    ->url(fn (Vendor $record) => self::publicUrl($record))->openUrlInNewTab(),
            ]);
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'slug', 'ref'];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVendors::route('/'),
            'create' => CreateVendor::route('/create'),
            'edit' => EditVendor::route('/{record}/edit'),
        ];
    }
}
