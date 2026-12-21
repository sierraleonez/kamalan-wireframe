<?php

namespace App\Console\Commands;

use App\Models\SearchMiss;
use Illuminate\Console\Command;

/**
 * Hapus log pencarian tanpa hasil (card P3c-1) yang lebih tua dari RETENTION_MONTHS bulan.
 * Dijadwalkan harian di routes/console.php.
 */
class PruneSearchMisses extends Command
{
    public const RETENTION_MONTHS = 12;

    protected $signature = 'search:prune-misses';

    protected $description = 'Hapus log pencarian tanpa hasil yang lebih tua dari 12 bulan';

    public function handle(): int
    {
        $deleted = SearchMiss::query()
            ->where('created_at', '<', now()->subMonths(self::RETENTION_MONTHS))
            ->delete();

        $this->info("{$deleted} log pencarian tanpa hasil dihapus.");

        return self::SUCCESS;
    }
}
