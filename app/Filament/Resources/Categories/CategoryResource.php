<?php

namespace App\Filament\Resources\Categories;

use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Filament\Support\PhotoField;
use App\Models\Category;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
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
                    ->mutateDataUsing(fn (array $data, Category $record) => self::saveBanner(PhotoField::apply($data, 'kategori-'.$record->slug, 500, $record->image), $record)),
            ]);
    }

    /** Foto banner: yang sudah tersimpan tidak diproses ulang; unggahan atau link baru jadi WebP; yang dibuang dihapus. */
    private static function saveBanner(array $data, Category $record): array
    {
        $old = array_column(HeroSlides::fromJson($record->hero_slides), 'image');
        $slides = [];
        foreach ($data['hero_slides'] ?? [] as $item) {
            $path = PhotoField::path($item['image'] ?? null);
            $saved = PhotoField::apply($item, 'kategori-banner-'.$record->slug, 1600, in_array($path, $old, true) ? $path : null);
            if ($saved['image']) {
                $slides[] = ['image' => $saved['image'], 'alt' => (string) $saved['image_alt']];
            }
        }
        foreach (array_diff($old, array_column($slides, 'image')) as $removed) {
            ImageStore::delete($removed);
        }
        $data['hero_slides'] = $slides ?: null;
        $data['hero_interval'] = HeroSlides::clampInterval($data['hero_interval'] ?? null);

        return $data;
    }

    public static function getPages(): array
    {
        return ['index' => ManageCategories::route('/')];
    }
}
