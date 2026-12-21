<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Sisa unggahan video sementara (V1) dihapus sekali sehari. Butuh cron scheduler di server:
// * * * * * cd ~/kamalan-wireframe && php artisan schedule:run >> /dev/null 2>&1
Schedule::command('media:prune-video-tmp')->daily();

// Log pencarian tanpa hasil (P3c-1): simpan 12 bulan.
Schedule::command('search:prune-misses')->daily();
