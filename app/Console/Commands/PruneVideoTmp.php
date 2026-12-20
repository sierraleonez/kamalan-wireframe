<?php

namespace App\Console\Commands;

use App\Models\VendorVideo;
use Illuminate\Console\Command;

/**
 * Hapus sisa unggahan video yang tidak pernah selesai: baris berstatus 'uploading' atau belum
 * tertaut ke vendor (vendor_id null) yang lebih tua dari config media.video.tmp_retention_hours,
 * beserta objeknya di r2_private (tmp_key, key, poster_key). Dijadwalkan harian.
 */
class PruneVideoTmp extends Command
{
    protected $signature = 'media:prune-video-tmp';

    protected $description = 'Hapus unggahan video sementara yang telantar beserta objeknya di r2_private';

    public function handle(): int
    {
        $hours = (int) config('media.video.tmp_retention_hours', 24);
        $cutoff = now()->subHours($hours);

        $stale = VendorVideo::query()
            ->unattached()
            ->where('created_at', '<', $cutoff)
            ->get();

        foreach ($stale as $video) {
            $video->delete();   // model event menghapus objek di r2_private
        }

        $this->info($stale->count().' unggahan video sementara dihapus.');

        return self::SUCCESS;
    }
}
