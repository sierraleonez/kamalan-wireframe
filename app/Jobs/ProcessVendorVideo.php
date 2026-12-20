<?php

namespace App\Jobs;

use App\Models\VendorVideo;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Memproses video vendor yang sudah selesai diunggah ke r2_private: cek durasi/format, konversi
 * 720p H.264 + sampul (ffmpeg), lalu status siap. Dijalankan di antrean 'video' (database queue,
 * worker kamalan-queue.service).
 *
 * V2 hanya mengirim job ini setelah unggahan selesai (status processing); isi ffmpeg-nya datang di V3.
 */
class ProcessVendorVideo implements ShouldQueue
{
    use Queueable;

    public function __construct(public VendorVideo $video)
    {
        // Antrean terpisah dari job lain supaya unggahan ffmpeg tidak menahan job cepat.
        $this->onQueue('video');
    }

    /** Satu video tidak boleh diproses dua job sekaligus (mis. Complete dipanggil dua kali). */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('vendor-video-'.$this->video->id))->dontRelease()];
    }

    public function handle(): void
    {
        // TODO(V3): ffmpeg — baca $this->video->tmp_key di r2_private, cek durasi <= media.video.max_seconds,
        // transcode mp4 720p H.264 (key) + poster (poster_key), isi duration_s/width/height/bytes,
        // hapus tmp_key, status ready; kalau gagal status failed + error.
    }
}
