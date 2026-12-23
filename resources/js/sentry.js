// Pemantauan error browser (Sentry). Mati kalau VITE_SENTRY_DSN kosong (lokal, tes, CI).
// Rekaman sesi (replay) hanya dikirim saat ada error, dengan semua teks/input/media disamarkan.
import * as Sentry from '@sentry/browser';

const dsn = import.meta.env.VITE_SENTRY_DSN;

if (dsn) {
    const override = parseFloat(import.meta.env.VITE_SENTRY_TRACES_SAMPLE_RATE);
    Sentry.init({
        dsn,
        environment: import.meta.env.VITE_SENTRY_ENVIRONMENT || import.meta.env.MODE,
        release: import.meta.env.VITE_SENTRY_RELEASE || undefined,
        sendDefaultPii: false,
        integrations: [
            Sentry.browserTracingIntegration(),
            Sentry.replayIntegration({ maskAllText: true, maskAllInputs: true, blockAllMedia: true }),
        ],
        tracesSampleRate: Number.isFinite(override) ? override : import.meta.env.DEV ? 1.0 : 0.1,
        replaysSessionSampleRate: 0,
        replaysOnErrorSampleRate: 1.0,
    });
}
