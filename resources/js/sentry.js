// Pemantauan error browser (Sentry). Mati kalau VITE_SENTRY_DSN kosong (lokal, tes, CI).
// Rekaman sesi (replay) dimuat terpisah saat idle (lihat sentry-replay.js), hanya dikirim saat error.
// Query string URL pihak ketiga dibuang (lihat sentry-strip.js).
import * as Sentry from '@sentry/browser';
import { stripQuery, fixHttpClientSpan } from './sentry-strip';

const dsn = import.meta.env.VITE_SENTRY_DSN;

if (dsn) {
    const override = parseFloat(import.meta.env.VITE_SENTRY_TRACES_SAMPLE_RATE);
    Sentry.init({
        dsn,
        environment: import.meta.env.VITE_SENTRY_ENVIRONMENT || import.meta.env.MODE,
        release: import.meta.env.VITE_SENTRY_RELEASE || undefined,
        sendDefaultPii: false,
        integrations: [Sentry.browserTracingIntegration()],
        tracesSampleRate: Number.isFinite(override) ? override : import.meta.env.DEV ? 1.0 : 0.1,
        replaysSessionSampleRate: 0,
        replaysOnErrorSampleRate: 1.0,
        beforeBreadcrumb(b) {
            if ((b.category === 'xhr' || b.category === 'fetch') && b.data && typeof b.data.url === 'string') {
                b.data.url = stripQuery(b.data.url);
            }
            return b;
        },
        beforeSendSpan: fixHttpClientSpan,
        beforeSendTransaction(evt) {
            if (Array.isArray(evt.spans)) evt.spans.forEach(fixHttpClientSpan);
            return evt;
        },
    });

    const load = () =>
        import('./sentry-replay')
            .then((m) => Sentry.addIntegration(m.replay()))
            .catch(() => {});
    'requestIdleCallback' in window ? requestIdleCallback(load, { timeout: 3000 }) : setTimeout(load, 1500);
}
