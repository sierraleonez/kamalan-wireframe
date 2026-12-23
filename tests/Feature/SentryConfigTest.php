<?php

namespace Tests\Feature;

use Illuminate\Support\Env;
use Tests\TestCase;

/** Konfigurasi Sentry: level log default dan transaksi yang diabaikan. */
class SentryConfigTest extends TestCase
{
    private const KEYS = ['SENTRY_LOG_LEVEL', 'SENTRY_LOGS_LEVEL', 'LOG_LEVEL'];

    /** @var array<string, string|false> */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (self::KEYS as $key) {
            $this->saved[$key] = getenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            $this->setEnv($key, $value === false ? null : $value);
        }
        parent::tearDown();
    }

    /** Atur (atau hapus bila null) env di semua adapter Laravel (putenv, $_ENV, $_SERVER). */
    private function setEnv(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        } else {
            putenv("$key=$value");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        // Repositori Env Immutable di-cache; buang supaya env() melihat perubahan di atas.
        (new \ReflectionProperty(Env::class, 'repository'))->setValue(null, null);
    }

    /** Kosongkan env Sentry/log, set LOG_LEVEL=debug, lalu muat ulang config/sentry.php. */
    private function loadRawConfig(?string $sentryLogLevel = null, ?string $sentryLogsLevel = null): array
    {
        foreach (self::KEYS as $key) {
            $this->setEnv($key, null);
        }
        $this->setEnv('LOG_LEVEL', 'debug');
        if ($sentryLogLevel !== null) {
            $this->setEnv('SENTRY_LOG_LEVEL', $sentryLogLevel);
        }
        if ($sentryLogsLevel !== null) {
            $this->setEnv('SENTRY_LOGS_LEVEL', $sentryLogsLevel);
        }

        return require config_path('sentry.php');
    }

    public function test_default_logs_channel_level_is_warning_even_when_log_level_is_debug(): void
    {
        $this->assertSame('warning', $this->loadRawConfig()['logs_channel_level']);
    }

    public function test_logs_channel_level_does_not_follow_sentry_logs_level(): void
    {
        $this->assertSame('warning', $this->loadRawConfig(sentryLogsLevel: 'debug')['logs_channel_level']);
    }

    public function test_logs_channel_level_can_be_overridden_with_sentry_log_level(): void
    {
        $this->assertSame('error', $this->loadRawConfig(sentryLogLevel: 'error')['logs_channel_level']);
    }

    public function test_media_routes_are_ignored_transactions(): void
    {
        $ignored = config('sentry.ignore_transactions');
        $this->assertContains('#^/media/#', $ignored);
        // Entri lama tetap ada.
        $this->assertContains('/up', $ignored);
    }

    public function test_loaded_sentry_config_has_warning_default(): void
    {
        // Konfigurasi yang dimuat aplikasi untuk suite tes (phpunit.xml tidak menyetel
        // SENTRY_LOG_LEVEL; app env APP_ENV=testing).
        $this->assertSame('warning', config('sentry.logs_channel_level'));
    }
}
