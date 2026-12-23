// Replay dimuat terpisah (chunk sendiri) saat idle, supaya tidak membebani bundle utama.
// Rekaman sesi hanya dikirim saat ada error, dengan semua teks/input/media disamarkan.
import * as Sentry from '@sentry/browser';

export function replay() {
    return Sentry.replayIntegration({
        maskAllText: true,
        maskAllInputs: true,
        blockAllMedia: true,
        networkDetailAllowUrls: [],
    });
}
