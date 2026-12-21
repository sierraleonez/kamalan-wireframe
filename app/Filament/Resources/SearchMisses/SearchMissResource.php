<?php

namespace App\Filament\Resources\SearchMisses;

use App\Filament\Resources\SearchMisses\Pages\ManageSearchMisses;
use App\Models\SearchMiss;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Pencarian tanpa hasil" (card P3c-1): log read-only pencarian yang tidak mengembalikan hasil,
 * dikelompokkan per kueri + cakupan. Halaman (ManageSearchMisses) menyajikan tabel ringkasan
 * (jumlah, terakhir terlihat), bukan baris mentah: tidak ada tambah/ubah/hapus.
 */
class SearchMissResource extends Resource
{
    protected static ?string $model = SearchMiss::class;

    protected static ?string $slug = 'pencarian-tanpa-hasil';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMagnifyingGlass;

    protected static string|\UnitEnum|null $navigationGroup = 'Pengunjung';

    protected static ?string $modelLabel = 'pencarian tanpa hasil';

    protected static ?string $pluralModelLabel = 'Pencarian tanpa hasil';

    protected static ?int $navigationSort = 20;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(mixed $record): bool
    {
        return false;
    }

    public static function canDelete(mixed $record): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereRaw('1 = 0');
    }

    public static function getPages(): array
    {
        return ['index' => ManageSearchMisses::route('/')];
    }
}
