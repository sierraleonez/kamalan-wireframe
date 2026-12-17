<?php

namespace App\Support;

/**
 * Kontak Kamalan di footer ("Hubungi kami"), diatur di admin → Konten beranda.
 * Disimpan di setting 'site.contact' sebagai JSON {wa, email, ig, address}; yang kosong tidak tampil.
 */
final class SiteContact
{
    public const FIELDS = ['wa', 'email', 'ig', 'address'];

    /** @return array{wa: string, email: string, ig: string, address: string} */
    public static function fromSettings($settings): array
    {
        $raw = json_decode($settings['site.contact'] ?? '[]', true) ?: [];

        return array_map(fn ($k) => trim((string) ($raw[$k] ?? '')), array_combine(self::FIELDS, self::FIELDS));
    }

    /**
     * Baris yang tampil: ['kind' => wa|email|ig|address, 'label' => teks (juga nama aksesibel), 'href' => url|null].
     * Alamat tidak punya tautan (href null) dan tampil sebagai teks.
     */
    public static function links(array $c): array
    {
        $digits = preg_replace('/\D/', '', $c['wa']);
        $ig = ltrim(preg_replace('#^https?://(www\.)?instagram\.com/#i', '', $c['ig']), '@/');

        return array_values(array_filter([
            $digits !== '' ? ['kind' => 'wa', 'label' => 'WhatsApp '.$c['wa'], 'href' => 'https://wa.me/'.preg_replace('/^0/', '62', $digits)] : null,
            $c['email'] !== '' ? ['kind' => 'email', 'label' => 'Email '.$c['email'], 'href' => 'mailto:'.$c['email']] : null,
            $ig !== '' ? ['kind' => 'ig', 'label' => 'Instagram @'.rtrim($ig, '/'), 'href' => 'https://instagram.com/'.rtrim($ig, '/')] : null,
            $c['address'] !== '' ? ['kind' => 'address', 'label' => $c['address'], 'href' => null] : null,
        ]));
    }

    /** Pecah baris menjadi [ikon (ada tautan), teks (alamat)] untuk dirender terpisah. @return array{0: array, 1: array} */
    public static function split(array $rows): array
    {
        return [
            array_values(array_filter($rows, fn ($r) => $r['href'] !== null)),
            array_values(array_filter($rows, fn ($r) => $r['href'] === null)),
        ];
    }
}
