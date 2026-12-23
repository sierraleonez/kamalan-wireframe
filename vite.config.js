import { defineConfig, loadEnv } from 'vite';
import laravel from 'laravel-vite-plugin';
import { sentryVitePlugin } from '@sentry/vite-plugin';

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');
    // Source map hanya diunggah kalau SENTRY_AUTH_TOKEN ada saat build; tanpa token build persis seperti biasa.
    const sentryUpload = Boolean(env.SENTRY_AUTH_TOKEN);

    return {
        plugins: [
            laravel({
                input: ['resources/css/site.css', 'resources/js/blade.js'],
                refresh: true,
            }),
            // Harus paling akhir. File .map dihapus setelah diunggah, jadi tidak pernah ikut tersaji.
            ...(sentryUpload
                ? [
                      sentryVitePlugin({
                          org: 'kamalan',
                          project: 'kamalan-frontend',
                          authToken: env.SENTRY_AUTH_TOKEN,
                          // Domain ingest EU.
                          url: env.SENTRY_URL || 'https://de.sentry.io',
                          release: env.VITE_SENTRY_RELEASE ? { name: env.VITE_SENTRY_RELEASE } : undefined,
                          telemetry: false,
                          // Gagal unggah tidak boleh menggagalkan deploy; peringatan saja.
                          errorHandler: (err) => console.warn('[sentry] unggah source map gagal:', err.message),
                          sourcemaps: { filesToDeleteAfterUpload: ['public/build/**/*.map'] },
                      }),
                  ]
                : []),
        ],
        build: sentryUpload ? { sourcemap: 'hidden' } : {},
    };
});
