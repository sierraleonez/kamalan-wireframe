<?php

namespace App\Filament\Resources\Categories;

use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Support\PhotoField;
use App\Models\Category;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use App\Support\HeroSlides;
use App\Support\ImageStore;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Kategori vendor. Daftarnya tetap: filter, satuan harga, dan tulisan per kategori ada di kode.
 * Judul H1 per jenis acara diatur di Jenis acara. Foto kotak kategori diatur di sini.
 */
class CategoryResource extends Resource
{
    protected static ?string $model = Category::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static string|\UnitEnum|null $navigationGroup = 'Data acuan';

    protected static ?string $modelLabel = 'kategori';

    protected static ?string $pluralModelLabel = 'Kategori';

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('Nama')->required()->maxLength(40),
            Section::make('Foto')
                ->description('Kotak kategori di beranda dan di beranda tiap jenis acara. Dipotong persegi panjang pendek, jadi pilih foto yang objeknya di tengah. Tanpa foto, tampil ikon.')
                ->components(PhotoField::make()),
            Section::make('Banner')
                ->description('Foto lebar di bagian atas halaman daftar vendor kategori ini (semua jenis acara). Satu foto tampil diam; lebih dari satu berganti otomatis dengan panah dan titik. Tanpa foto, tidak ada banner. Pilih foto landscape, minimal 1600 px lebarnya; sisi atas-bawah dipotong (rasio sekitar 21:7).')
                ->components([
                    Repeater::make('hero_slides')->label('Foto banner')
                        ->schema(PhotoField::make('', true))
                        ->reorderable()->collapsible()->maxItems(HeroSlides::MAX)->defaultItems(0)
                        ->itemLabel(fn (array $state) => filled($state['image_alt'] ?? null) ? $state['image_alt'] : 'Foto')
                        ->addActionLabel('Tambah foto'),
                    TextInput::make('hero_interval')->label('Ganti foto tiap')
                        ->numeric()->integer()->minValue(2)->maxValue(30)->suffix('detik')->default(HeroSlides::DEFAULT_INTERVAL)->required()
                        ->helperText('Carousel berhenti sebentar saat kursor di atas foto. Pengunjung yang mematikan animasi di perangkatnya tidak melihat pergantian otomatis.'),
                ]),
            Section::make('Pilihan Sorotan')
                ->description('Daftar pilihan untuk kolom bagian Sorotan di formulir vendor kategori ini. Kolom teks boleh diketik bebas; daftar ini muncul sebagai saran. Kosongkan untuk memakai bawaan.')
                ->collapsible()->collapsed()
                ->components(self::highlightInputs()),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->paginated(false)
            ->columns([
                ImageColumn::make('image')->label('Foto')->disk(fn () => config('media.disk'))->height(40)->width(64),
                TextColumn::make('name')->label('Nama'),
                TextColumn::make('slug'),
                TextColumn::make('code')->label('Kode ref'),
                TextColumn::make('unit')->label('Satuan harga')->formatStateUsing(fn ($state, Category $record) => $record->priceUnitLabel()),
                TextColumn::make('vendors_count')->label('Vendor')->counts('vendors'),
            ])
            ->recordActions([
                EditAction::make()
                    ->mutateRecordDataUsing(fn (array $data) => [
                        'hero_slides' => array_map(fn ($s) => ['image' => $s['image'], 'image_url' => null, 'image_alt' => $s['alt']], HeroSlides::fromJson($data['hero_slides'] ?? null)),
                        'hero_interval' => HeroSlides::clampInterval($data['hero_interval'] ?? null),
                    ] + $data)
                    ->mutateDataUsing(fn (array $data, Category $record) => self::saveCategory($data, $record))
                    ->after(fn () => self::pruneStale()),
            ]);
    }

    /** Kolom bagian Sorotan yang punya daftar pilihan: kunci JSON => [label, kolom di formulir vendor]. */
    private const HIGHLIGHT_FIELDS = [
        'dekorasi' => ['setting' => 'Tipe (Indoor / Outdoor / both)', 'service_area' => 'Area layanan'],
        'hiburan' => ['entertainment_type' => 'Tipe (Band, DJ, MC, Singer)', 'service_area' => 'Area layanan'],
        'beauty' => ['styling_type' => 'Tipe (MUA, Sewa pakaian, Salon)', 'service_area' => 'Area layanan'],
        'catering' => ['service_style' => 'Service style (Self service, Buffet, Full service, Stall)'],
        'dokumentasi' => ['doc_type' => 'Tipe (Photo, Video, Live streaming, Wedding content creator, Photo + Video)'],
        'av-produksi' => ['av_scope' => 'Layanan (Sound only, Lighting only, LED / visual, Staging / rigging, Full AV package)'],
        'souvenir' => ['souvenir_type' => 'Tipe (Souvenir Dikirim / Souvenir + Booth)'],
    ];

    /** @return list<TagsInput> */
    private static function highlightInputs(): array
    {
        $out = [];
        foreach (self::HIGHLIGHT_FIELDS as $slug => $fields) {
            foreach ($fields as $key => $label) {
                $out[] = TagsInput::make('highlights.'.$key)
                    ->label(Category::where('slug', $slug)->value('name').' · '.$label)
                    ->visible(fn () => Category::where('slug', $slug)->exists())
                    ->helperText('Tekan Enter setelah tiap pilihan.');
            }
        }

        return $out;
    }

    /** File lama yang boleh dihapus setelah rekaman tersimpan (diisi saveBanner, dipakai ->after()). */
    private static array $staleFiles = [];

    /**
     * Foto kategori + banner: yang sudah tersimpan tidak diproses ulang; unggahan atau link baru jadi WebP.
     * Tidak ada yang dihapus di sini: kalau salah satu foto gagal (Halt), file baru yang sudah dibuat dibuang
     * dan rekaman tetap menunjuk file lama yang utuh. File lama dihapus setelah simpan berhasil (pruneStale).
     */
    private static function saveCategory(array $data, Category $record): array
    {
        $oldMain = $record->image;
        $oldSlides = array_column(HeroSlides::fromJson($record->hero_slides), 'image');
        $created = [];
        try {
            $data = PhotoField::apply($data, 'kategori-'.$record->slug, 500, $oldMain, false);
            if ($data['image'] && $data['image'] !== $oldMain) {
                $created[] = $data['image'];
            }
            $slides = [];
            foreach ($data['hero_slides'] ?? [] as $item) {
                $path = PhotoField::path($item['image'] ?? null);
                $keep = in_array($path, $oldSlides, true) ? $path : null;
                $saved = PhotoField::apply($item, 'kategori-banner-'.$record->slug, 1600, $keep, false);
                if ($saved['image'] && $saved['image'] !== $keep) {
                    $created[] = $saved['image'];
                }
                if ($saved['image']) {
                    $slides[] = ['image' => $saved['image'], 'alt' => (string) $saved['image_alt']];
                }
            }
        } catch (\Throwable $e) {
            foreach (array_diff($created, [$oldMain], $oldSlides) as $new) {
                ImageStore::delete($new);
            }
            throw $e;
        }
        $data['hero_slides'] = $slides ?: null;
        $data['hero_interval'] = HeroSlides::clampInterval($data['hero_interval'] ?? null);
        // Pilihan Sorotan: array JSON berisi daftar teks per kolom; kosong = bawaan.
        $highlights = [];
        foreach ($data['highlights'] ?? [] as $key => $values) {
            $list = array_values(array_filter(array_map(fn ($v) => trim((string) $v), (array) $values), fn ($v) => $v !== ''));
            if ($list !== []) {
                $highlights[$key] = $list;
            }
        }
        $data['highlights'] = $highlights ?: null;
        // Berkas yang sama bisa dipakai beberapa foto (isi identik), jadi hapus hanya yang tak dipakai lagi.
        self::$staleFiles = array_values(array_diff(
            array_filter([$oldMain, ...$oldSlides]),
            array_filter([$data['image'], ...array_column($slides, 'image')]),
        ));

        return $data;
    }

    private static function pruneStale(): void
    {
        foreach (self::$staleFiles as $path) {
            ImageStore::delete($path);
        }
        self::$staleFiles = [];
    }

    public static function getPages(): array
    {
        return ['index' => ManageCategories::route('/')];
    }
}
