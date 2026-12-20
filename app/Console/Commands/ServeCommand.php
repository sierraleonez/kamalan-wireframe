<?php

namespace App\Console\Commands;

use Illuminate\Foundation\Console\ServeCommand as BaseServeCommand;

use function Illuminate\Support\php_binary;

/**
 * `php artisan serve` (dev server PHP CLI) dengan router public/caddy-router.php.
 *
 * Hanya berbeda dari bawaan di satu hal: bila public/caddy-router.php ada, ia dipakai sebagai router
 * (`php -S <host>:<port> -t public public/caddy-router.php`, lingkungan diteruskan Process bawaan
 * lewat $_ENV seperti biasa). Router itu menjawab panggilan hop-2 serah terima video Caddy tanpa
 * bootstrap Laravel. Di luar itu perilaku sama.
 *
 * Produksi hari ini: Caddy 2.11 → `artisan serve` 127.0.0.1:8125 (layanan kamalan.service), jadi
 * perintah ini yang dipakai produksi; `PHP_CLI_SERVER_WORKERS` (env, mis. 4) membuat server punya
 * beberapa worker sehingga panggilan Laravel dan hop-2 Caddy tidak saling menunggu.
 */
class ServeCommand extends BaseServeCommand
{
    #[\Override]
    protected function serverCommand()
    {
        $router = public_path('caddy-router.php');
        if (! is_file($router)) {
            return parent::serverCommand();
        }

        return [
            php_binary(),
            '-S',
            $this->host().':'.$this->port(),
            '-t',
            public_path(),
            $router,
        ];
    }
}
