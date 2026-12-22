<?php

namespace App\Console\Commands;

use App\Models\VendorVideo;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Hapus sisa unggahan video yang tidak pernah selesai: baris berstatus 'uploading' atau belum
 * tertaut ke vendor (vendor_id null), kecuali baris 'ready' yang sudah punya vendor_id, yang
 * lebih tua dari config media.video.tmp_retention_hours,
 * beserta objeknya di r2_private (tmp_key, key, poster_key). Dijadwalkan harian.
 *
 * Satu baris gagal (mis. R2 sedang error) tidak menghentikan sisanya: baris itu dilaporkan,
 * hitungan kegagalan dicetak, dan perintah keluar dengan status FAILURE.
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
            // Video siap milik vendor (mis. unggahan langsung 'ready' tanpa konversi) tidak pernah dihapus.
            ->where(fn (Builder $w) => $w->where('status', '!=', VendorVideo::READY)->orWhereNull('vendor_id'))
            ->where('created_at', '<', $cutoff)
            ->get();

        $deleted = 0;
        $failed = 0;

        foreach ($stale as $video) {
            try {
                $video->delete();   // model event menghapus objek di r2_private
                $deleted++;
            } catch (Throwable $e) {
                $failed++;
                $this->warn("Video #{$video->id} gagal dihapus: {$e->getMessage()}");
                report($e);
            }
        }

        $this->info("{$deleted} unggahan video sementara dihapus.");

        if ($failed > 0) {
            $this->error("{$failed} unggahan video sementara gagal dihapus.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
