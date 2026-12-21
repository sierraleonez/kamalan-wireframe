<?php

namespace App\Filament\Resources\SearchMisses\Pages;

use App\Filament\Resources\SearchMisses\SearchMissResource;
use App\Models\SearchMiss;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

/**
 * Tabel ringkasan "Pencarian tanpa hasil" (card P3c-1): satu baris per kueri + cakupan,
 * kolom jumlah & terakhir terlihat, urut jumlah/terakhir, saring 7/30/90 hari (bawaan 30).
 * Read-only.
 */
class ManageSearchMisses extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string $resource = SearchMissResource::class;

    protected string $view = 'filament.resources.search-misses.pages.manage-search-misses';

    /** Rentang hari filter: 7, 30, atau 90 (bawaan 30). */
    #[Url(as: 'hari')]
    public int $days = 30;

    public function getTitle(): string
    {
        return 'Pencarian tanpa hasil';
    }

    public function getHeading(): string
    {
        return 'Pencarian tanpa hasil';
    }

    public function mount(): void
    {
        $this->days = self::range($this->days);
    }

    public static function range(int $days): int
    {
        return in_array($days, [7, 30, 90], true) ? $days : 30;
    }

    public function setDays(int $days): void
    {
        $this->days = self::range($days);
        $this->resetTable();
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    /** Kueri ringkasan per (query, scope): kolom turunan — portabel di SQLite & MySQL. */
    private function groupedQuery(): Builder
    {
        $since = now()->subDays($this->days);

        return SearchMiss::query()
            ->select(['query', 'scope'])
            ->selectRaw('MIN(id) as id')
            ->selectRaw('COUNT(*) as hits_count')
            ->selectRaw('MAX(created_at) as last_seen_at')
            // Ada baris (dalam rentang) yang membawa filter non-null → penanda "+filter".
            ->selectRaw('MAX(CASE WHEN filters IS NOT NULL THEN 1 ELSE 0 END) as has_filters')
            ->where('created_at', '>=', $since)
            ->groupBy('query', 'scope');
    }

    /** Kunci baris ringkasan: id = MIN(id) grup (unik per query+scope). */
    public function getTableRecordKey(\Illuminate\Database\Eloquent\Model|array $record): string
    {
        return 'miss-'.(is_array($record) ? ($record['id'] ?? '') : $record->getAttribute('id'));
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->groupedQuery())
            // Urut bawaan sebagai closure Builder: Filament menerapkan urut kolom pilihan admin
            // lebih dulu, lalu closure ini menambahkan tie-break hits_count desc → last_seen_at desc.
            // Parameter WAJIB bernama $query: Filament menyuntikkan kueri berdasarkan nama parameter.
            ->defaultSort(fn (Builder $query, string $direction) => $query->orderByDesc('hits_count')->orderByDesc('last_seen_at'))
            ->columns([
                // Penanda "+filter" (teks biasa) saat ada baris dalam rentang dengan filter non-null.
                TextColumn::make('query')->label('Pencarian')->searchable()->wrap()
                    ->formatStateUsing(fn (?string $state, $record) => trim((string) $state)
                        .((int) ($record->has_filters ?? 0) === 1 ? ' +filter' : '')),
                TextColumn::make('scope')->label('Cakupan')->badge()
                    ->formatStateUsing(fn (?string $state) => self::scopeLabel((string) $state)),
                TextColumn::make('hits_count')->label('Jumlah')->numeric()->sortable(),
                TextColumn::make('last_seen_at')->label('Terakhir terlihat')->dateTime('j M Y H:i')->sortable(),
            ])
            ->filters([])
            ->recordActions([])
            ->bulkActions([])
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading('Belum ada pencarian tanpa hasil dalam '.$this->days.' hari terakhir');
    }

    /** "global" | "{type}/{cat}" | "{type}/vendor" → label ramah untuk admin. */
    public static function scopeLabel(string $scope): string
    {
        if ($scope === 'global') {
            return 'Pencarian global';
        }
        [$type, $where] = array_pad(explode('/', $scope, 2), 2, '');
        $typeName = \App\Catalog\Catalog::type($type)['name'] ?? $type;

        return $where === 'vendor'
            ? "Semua vendor · {$typeName}"
            : "{$where} · {$typeName}";
    }
}
