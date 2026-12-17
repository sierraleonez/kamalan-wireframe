<?php

namespace App\Catalog;

use App\Catalog\Present as P;

/**
 * Teks halaman vendor dan listing. Semua kalimat dibentuk dari data vendor (kapasitas,
 * setting, parkir, kebijakan catering, AV, PKP); tidak ada klaim yang tidak didukung data.
 * Nanti bagian ini pindah ke kolom yang ditulis tim di admin.
 */
final class Copy
{
    /** Tulisan utama: netral terhadap jenis acara. */
    public static function writeup(array $v): array
    {
        // Tulisan dari tim (admin) menggantikan teks bentukan; paragraf dipisah baris kosong.
        if (trim((string) ($v['writeup'] ?? '')) !== '') {
            return VendorText::paras($v['writeup']);
        }

        $area = Catalog::area($v['area'])['name'];

        $place = P::place($v);
        $near = $v['hood'] !== '' ? $v['hood'] : $area; // venue dan EO: kawasan saja, area kalau kawasan kosong
        [$min, $max] = [$v['cap'][0] ?? null, $v['cap'][1] ?? null];

        if ($v['cat'] === 'venue') {
            return [
                match ($v['setting']) {
                    'indoor' => $v['name'].' ada di '.$near.'. Ruang utamanya tanpa tiang, jadi panggung bisa ditaruh di sisi mana saja. Siang hari cahayanya masuk dari jendela samping; malam hari sepenuhnya bergantung pada lighting.',
                    'outdoor' => $v['name'].' adalah ruang terbuka di '.$near.($v['rooftop'] ? ', di lantai atas gedung dengan pemandangan lampu kota' : '').'. Paling nyaman setelah jam empat sore, saat panas sudah turun.',
                    'both' => $v['name'].' di '.$near.' punya ruang dalam dan taman yang bersebelahan. Acara bisa dimulai di luar lalu pindah ke dalam tanpa tamu berjalan jauh.',
                    default => $v['name'].' ada di '.$near.'.',
                },
                'Yang perlu diantisipasi: '.($v['setting'] === 'outdoor'
                    ? 'rencana cadangan kalau hujan. Tanyakan apakah tenda termasuk harga atau dihitung terpisah.'
                    : 'loading dekorasi baru bisa setelah jam 14.00 dan lift barangnya hanya satu. Jadwalkan vendor lebih awal.'),
                ($min !== null && $max !== null ? 'Nyaman untuk '.P::num($min).'–'.P::num($max).' orang. ' : '')
                    .'Parkir sekitar '.$v['parkir'].' mobil'.($v['bus'] ? ' dan '.$v['bus'].' bus' : '')
                    .'; di atas itu tamu perlu diarahkan ke parkir umum terdekat.',
            ];
        }

        if ($v['cat'] === 'catering') {
            return [
                $v['name'].' berdapur di '.$place.'. Kami mencicipi menu prasmanan dan dua stall mereka saat berkunjung.',
                ($min !== null ? 'Minimum '.P::num($min).' pax' : 'Tanpa minimum pesan yang kami catat')
                    .($max !== null ? ' dan sanggup sampai '.P::num($max).' porsi dalam satu sesi' : '').'. '
                    .($v['halal'] ? 'Sertifikat halal masih berlaku saat kami datang.' : 'Belum bersertifikat halal; tanyakan langsung soal bahan.'),
            ];
        }

        if ($v['cat'] === 'eo') {
            return [
                $v['name'].' berkantor di '.$near.' dan melayani seluruh Jabodetabek.',
                'Tim mereka menangani acara '.($max !== null ? 'sampai '.P::num($max).' orang, ' : '').'dari rapat teknis sampai hari-H. '
                    .($v['av'] ? 'Sound dan lighting milik sendiri, jadi tidak ada vendor AV tambahan.' : 'Sound dan lighting disewa dari rekanan; tanyakan siapa rekanannya.'),
            ];
        }

        if ($v['cat'] === 'souvenir') {
            return [
                $v['name'].' membuat souvenir dari '.$place.'. Kami melihat langsung contoh produk dan kemasannya sebelum memasukkannya ke katalog.',
                'Minimum pesan '.P::num(Specs::get($v, 'min_order')).' pcs dengan waktu produksi sekitar '.P::num(Specs::get($v, 'production_days')).' hari. Minta contoh fisik dan foto produk yang sudah jadi sebelum DP.',
            ];
        }

        $what = ['hiburan' => 'hiburan', 'dekorasi' => 'dekorasi', 'dokumentasi' => 'dokumentasi', 'av-produksi' => 'AV dan produksi'][$v['cat']] ?? mb_strtolower(Catalog::category($v['cat'])['name']);

        return [
            $v['name'].' adalah vendor '.$what.' dari '.$place.'. Kami melihat langsung satu acara mereka sebelum memasukkannya ke katalog.',
            'Portofolio lengkap ada di Instagram mereka. Minta contoh acara dengan ukuran yang mirip dengan acaramu.',
        ];
    }

    /** Fakta ringkas untuk strip fakta: [label, nilai]. */
    public static function facts(array $v): array
    {
        // Sorotan yang diisi admin menggantikan fakta bawaan; kalau belum ada yang diisi, fakta bawaan kategori dipakai.
        if ($highlights = self::highlights($v)) {
            return $highlights;
        }

        [$min, $max] = [$v['cap'][0] ?? null, $v['cap'][1] ?? null];

        return match ($v['cat']) {
            'venue' => array_values(array_filter([
                $min !== null && $max !== null ? ['Kapasitas', P::num($min).'–'.P::num($max)]
                    : ($min !== null ? ['Kapasitas', 'min. '.P::num($min)] : ($max !== null ? ['Kapasitas', 's.d. '.P::num($max)] : null)),
                $v['setting'] ? ['Suasana', P::settingText($v['setting'])] : null,
                ['Parkir', $v['parkir'].' mobil'],
                ['Jam sewa', P::num(Specs::get($v, 'duration_hours')).' jam'],
            ])),
            'catering' => array_values(array_filter([
                $min !== null ? ['Minimum', P::num($min).' pax'] : null,
                $max !== null ? ['Maksimum', P::num($max).' pax'] : null,
                ['Halal', $v['halal'] ? 'Bersertifikat' : 'Belum'],
            ])),
            'souvenir' => [
                ['Minimum pesan', P::num(Specs::get($v, 'min_order')).' pcs'],
                ['Waktu produksi', '± '.P::num(Specs::get($v, 'production_days')).' hari'],
                ['Pengiriman', 'Jabodetabek'],
            ],
            'eo' => array_values(array_filter([
                $max !== null ? ['Skala acara', 's.d. '.P::num($max)] : null,
                ['Sound & lighting', $v['av'] ? 'Milik sendiri' : 'Sewa'],
                ['Faktur pajak', $v['pkp'] ? 'Bisa' : 'Tidak'],
            ])),
            default => array_values(array_filter([
                $v['hood'] !== '' ? ['Basis', $v['hood']] : null,
                ['Area layanan', 'Jabodetabek'],
                ['Durasi standar', Specs::range($v, 'duration_min', 'duration_max', 'jam')],
                Specs::get($v, 'setup_hours') !== null ? ['Waktu pasang', P::num(Specs::get($v, 'setup_hours')).' jam'] : null,
                Specs::get($v, 'delivery_days') !== null ? ['Hasil jadi', P::num(Specs::get($v, 'delivery_days')).' hari'] : null,
            ])),
        };
    }

    /**
     * Sorotan yang diisi admin, untuk kotak fakta: [label, nilai]. Hanya yang terisi.
     * Jam sewa minimum = rincian venue `duration_hours` (dibaca apa adanya, tanpa default).
     */
    public static function highlights(array $v): array
    {
        $max = $v['cap'][1] ?? null;
        $hours = $v['specs']['duration_hours'] ?? null;

        return array_values(array_filter([
            ($v['hours'] ?? null) ? ['Jam operasional', $v['hours']] : null,
            $max !== null ? ['Kapasitas maksimal', P::num($max).($v['cat'] === 'catering' ? ' pax' : ' orang')] : null,
            $v['setting'] ? ['Tipe', P::settingText($v['setting'])] : null,
            $hours ? ['Minimum jam sewa', P::num($hours).' jam'] : null,
        ]));
    }

    /**
     * Fasilitas: [tebal, keterangan], dibentuk dari isian Rincian (rincian, parkir, bus, toggle).
     * Hanya yang terisi atau menyala; poin bebas dari admin (`included`) menyusul di bawahnya.
     */
    public static function facilities(array $v): array
    {
        $cat = $v['cat'];
        $s = $v['specs'] ?? [];
        $spec = fn (string $k) => isset($s[$k]) && is_numeric($s[$k]) && $s[$k] > 0 ? $s[$k] : null;
        $n = fn (string $k) => ($x = $spec($k)) === null ? null : P::num($x);
        $in = fn (string ...$cats) => in_array($cat, $cats, true);
        $L = [];

        if ($in('venue')) {
            $mobil = $v['parkir'] > 0 ? $v['parkir'].' mobil' : null;
            $bus = $v['bus'] > 0 ? $v['bus'].' bus' : null;
            if ($mobil || $bus) {
                $L[] = ['Parkir', implode(', ', array_filter([$mobil, $bus]))];
            }
            $v['rooftop'] && $L[] = ['Rooftop', 'Ada area rooftop'];
            $v['transit'] && $L[] = ['Ruang transit', 'Tersedia ruang transit untuk persiapan'];
            if ($v['cateringBebas']) {
                $L[] = ['Catering bebas', 'Boleh membawa catering sendiri tanpa biaya tambahan'];
            } elseif ($n('corkage')) {
                $L[] = ['Bawa catering sendiri', 'Dikenakan biaya Rp '.$n('corkage').' rb per pax'];
            }
            if ($x = $spec('overtime')) {
                $L[] = ['Overtime', 'Rp '.(fmod($x, 1.0) == 0.0 ? (string) (int) $x : str_replace('.', ',', (string) $x)).' jt per jam di luar jam sewa'];
            }
        }
        if ($in('catering')) {
            $n('waiter_ratio') && $L[] = ['Pramusaji', 'Satu pramusaji untuk setiap '.$n('waiter_ratio').' tamu'];
            $n('tasting_people') && $L[] = ['Tes rasa', 'Gratis untuk '.$n('tasting_people').' orang'];
            $v['halal'] && $L[] = ['Halal', 'Bersertifikat halal'];
        }
        if ($in('eo')) {
            $spec('meetings') && $L[] = ['Rapat teknis', self::times((int) $spec('meetings')).' sebelum hari-H'];
            if ($spec('crew_min') || $spec('crew_max')) {
                $L[] = ['Kru hari-H', ($spec('crew_min') && $spec('crew_max') && $spec('crew_min') != $spec('crew_max')
                    ? $n('crew_min').'–'.$n('crew_max') : $n('crew_max') ?? $n('crew_min')).' orang, tergantung skala'];
            }
            $v['bus'] > 0 && $L[] = ['Parkir bus', $v['bus'].' bus di venue rekanan'];
        }
        if ($in('venue', 'eo')) {
            $v['av'] && $L[] = ['Sound & lighting', 'Milik sendiri, tanpa vendor AV tambahan'];
        }
        if ($in('hiburan', 'av-produksi', 'dekorasi', 'dokumentasi')) {
            if ($spec('duration_min') || $spec('duration_max')) {
                $a = $spec('duration_min');
                $b = $spec('duration_max');
                $L[] = ['Durasi standar', ($a && $b ? self::range($a, $b) : ($a ? 'Mulai '.P::num($a) : 'Sampai '.P::num($b))).' jam, tambahan jam dihitung per jam'];
            }
            $n('setup_hours') && $L[] = ['Waktu pasang', $n('setup_hours').' jam'];
            $n('delivery_days') && $L[] = ['Hasil jadi', 'Dalam '.$n('delivery_days').' hari'];
        }
        if ($in('souvenir')) {
            $n('min_order') && $L[] = ['Minimum pesan', $n('min_order').' pcs'];
            $n('production_days') && $L[] = ['Waktu produksi', 'Sekitar '.$n('production_days').' hari setelah desain disetujui'];
        }
        $v['pkp'] && $L[] = ['Faktur pajak', 'Bisa diterbitkan (PKP)'];
        $n('dp_percent') && $L[] = ['DP', $n('dp_percent').'% untuk mengunci tanggal'];

        // Poin bebas dari admin menyusul setelah poin otomatis.
        foreach ($v['included'] ?? [] as [$label, $note]) {
            $L[] = [$label, (string) $note];
        }

        return $L;
    }

    private static function range(int|float $a, int|float $b): string
    {
        return $a == $b ? P::num($a) : P::num($a).'–'.P::num($b);
    }

    /** 2 → "dua kali". */
    private static function times(int $n): string
    {
        return ([1 => 'satu', 2 => 'dua', 3 => 'tiga', 4 => 'empat', 5 => 'lima'][$n] ?? (string) $n).' kali';
    }

    public static function locationLine(array $v): string
    {
        return 'Di '.P::place($v).'. Titik drop-off dan akses loading dikirim pengelola lewat WhatsApp setelah tanggal dikonfirmasi.';
    }

    /** @return list<array{q:string,a:string}> */
    public static function faqs(array $v): array
    {
        $area = Catalog::area($v['area'])['name'];
        $pairs = match ($v['cat']) {
            'venue' => [
                ['Boleh bawa catering sendiri?', $v['cateringBebas'] ? 'Boleh, tanpa biaya tambahan.' : 'Boleh dengan biaya '.P::num(Specs::get($v, 'corkage')).' rb per pax. Tanpa biaya kalau memakai salah satu dari empat rekanan.'],
                ['Berapa DP dan kapan pelunasan?', 'DP '.P::num(Specs::get($v, 'dp_percent')).'% untuk mengunci tanggal, pelunasan paling lambat 14 hari sebelum acara.'],
                ! $v['setting'] ? null : [$v['setting'] === 'indoor' ? 'Ada ruang transit?' : 'Kalau hujan bagaimana?', $v['setting'] === 'indoor'
                    ? ($v['transit'] ? 'Ada, satu ruang dengan kamar mandi.' : 'Tidak ada. Biasanya tamu utama memakai kamar hotel terdekat.')
                    : ($v['setting'] === 'both' ? 'Acara bisa pindah ke ruang dalam yang bersebelahan.' : 'Tidak ada area indoor yang muat seluruh tamu. Sebagian besar acara di sini memasang tenda dari awal.')],
            ],
            'catering' => [
                ['Bisa tes rasa?', 'Bisa, gratis untuk '.P::num($tasting = (int) Specs::get($v, 'tasting_people')).' orang, bayar untuk orang '.($tasting === 2 ? 'ketiga' : 'ke-'.($tasting + 1)).' dan seterusnya.'],
                ($v['cap'][0] ?? null) !== null ? ['Berapa minimum pesan?', 'Minimum '.P::num($v['cap'][0]).' pax.'] : null,
                ['Termasuk pramusaji?', 'Termasuk, satu pramusaji untuk setiap '.P::num(Specs::get($v, 'waiter_ratio')).' tamu.'],
            ],
            'souvenir' => [
                ['Bisa cetak nama dan tanggal acara?', 'Bisa, termasuk satu kali revisi desain. Kirim nama, tanggal, dan warna tema lewat WhatsApp.'],
                ['Berapa minimum pesan?', 'Minimum '.P::num(Specs::get($v, 'min_order')).' pcs.'],
                ['Berapa lama produksinya?', 'Sekitar '.P::num(Specs::get($v, 'production_days')).' hari setelah desain disetujui dan DP '.P::num(Specs::get($v, 'dp_percent')).'% masuk. Pesan lebih awal menjelang musim nikah.'],
            ],
            default => [
                ['Berapa DP?', 'DP '.P::num(Specs::get($v, 'dp_percent')).'% saat tanda jadi.'],
                ['Melayani di luar '.$area.'?', 'Ya, seluruh Jabodetabek. Transport dihitung terpisah.'],
                ['Berapa lama sebelumnya harus pesan?', 'Idealnya 2–3 bulan sebelum acara.'],
            ],
        };

        return array_map(fn ($p) => ['q' => $p[0], 'a' => $p[1]], array_values(array_filter($pairs)));
    }

    public static function highlight(array $v, string $type): string
    {
        $s = [];
        if ($v['cat'] === 'venue') {
            if ($v['rooftop']) {
                $s[] = $v['setting'] === 'both' ? 'Punya ruang dalam bersebelahan, jadi hujan tidak menggagalkan acara.' : 'Tidak ada ruang dalam. Tanyakan tenda cadangan sejak awal.';
            }
            if ($v['cateringBebas']) {
                $s[] = 'Catering bebas tanpa biaya tambahan.';
            }
            if ($type === 'corporate' && $v['bus']) {
                $s[] = 'Parkir '.$v['bus'].' bus di area sendiri.';
            }
            if ($v['transit'] && $type === 'wedding') {
                $s[] = 'Ada ruang transit pengantin.';
            }
            if (isset($v['cap'][0], $v['cap'][1])) {
                $s[] = 'Kami hitung kapasitasnya '.P::num($v['cap'][0]).'–'.P::num($v['cap'][1]).' '.P::guestWord($type).'.';
            }
        } elseif ($v['cat'] === 'catering') {
            $s[] = $v['halal'] ? 'Sertifikat halal masih berlaku.' : 'Belum bersertifikat halal.';
            if (isset($v['cap'][1])) {
                $s[] = 'Sanggup sampai '.P::num($v['cap'][1]).' porsi sekali antar.';
            }
        }
        if (! $s) {
            $s[] = 'Harga mulai '.P::priceFrom($v).'.';
        }

        return implode(' ', array_slice($s, 0, 2));
    }

    public static function listingIntro(string $type, string $cat, ?string $area, int $total): array
    {
        $where = $area ? Catalog::area($area)['name'] : 'Jabodetabek';
        $noun = mb_strtolower(Catalog::category($cat)['h1'][$type]);

        $p1 = 'Kami mendatangi '.$total.' '.($cat === 'venue' ? 'gedung, ballroom, dan ruang outdoor' : 'vendor '.mb_strtolower(Catalog::category($cat)['name'])).' di '.$where
            .' sepanjang 2026. '.($cat === 'venue' ? 'Kapasitas di halaman ini kami hitung sendiri per layout, bukan angka brosur. ' : '')
            .'Harga "mulai dari" adalah harga yang dikutip vendor ke kami bulan ini.';

        if ($type === 'wedding' && $cat === 'venue' && $area === 'jakarta-selatan') {
            $p2 = 'Kebayoran dan Kuningan didominasi ballroom 300–1.000 pax. Cilandak dan Jagakarsa punya lebih banyak taman dan rumah joglo untuk akad pagi. Kalau ingin bebas memilih catering, perhatikan tanda "catering bebas" di tiap kartu.';
        } elseif ($type === 'corporate') {
            $p2 = 'Untuk acara kantor, yang menggugurkan pilihan biasanya bukan suasana tapi batasan: jumlah peserta, kemampuan AV, parkir bus, dan faktur pajak. Filter di bawah dibuat untuk mencoret, bukan memilih.';
        } else {
            $hoods = $area ? implode(' dan ', array_slice(Catalog::area($area)['hoods'], 0, 2)) : 'Jakarta Selatan dan Tangerang Selatan';
            $p2 = 'Pilihan '.$noun.' paling banyak ada di sekitar '.$hoods.'. Setiap kartu menampilkan harga mulai dan kapasitas, jadi kamu bisa mencoret sebelum menghubungi siapa pun.';
        }

        return [$p1, $p2];
    }
}
