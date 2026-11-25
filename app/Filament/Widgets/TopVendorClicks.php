<?php

namespace App\Filament\Widgets;

use App\Models\Vendor;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;
use Illuminate\Database\Eloquent\Builder;

/** Dasbor admin: vendor dengan klik WhatsApp terbanyak, 30 hari terakhir. */
class TopVendorClicks extends TableWidget
{
    protected static ?string $heading = 'Klik WhatsApp terbanyak (30 hari)';

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        $since = now()->subDays(30)->toDateString();

        return $table
            ->query(fn () => Vendor::query()->with('category')
                ->withSum(['waClicks as wa_30' => fn (Builder $q) => $q->where('day', '>', $since)], 'clicks')
                ->whereHas('waClicks', fn (Builder $q) => $q->where('day', '>', $since))
                ->orderByDesc('wa_30'))
            ->paginated([10])
            ->columns([
                TextColumn::make('name')->label('Vendor'),
                TextColumn::make('category.name')->label('Kategori')->badge(),
                TextColumn::make('wa_30')->label('Klik WA'),
            ])
            ->recordUrl(fn (Vendor $v) => route('filament.admin.resources.vendors.edit', $v))
            ->emptyStateHeading('Belum ada klik WhatsApp dalam 30 hari terakhir');
    }
}
