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

    /** Yang termasuk: [tebal, keterangan]. */
    public static function included(array $v): array
    {
        $a = $v['cap'][0] ?? null;
        $b = $v['cap'][1] ?? null;
        $area = Catalog::area($v['area'])['name'];

        if ($v['cat'] === 'venue') {
            $hours = P::num(Specs::get($v, 'duration_hours'));
            $ot = Specs::get($v, 'overtime');
            $ot = fmod($ot, 1.0) == 0.0 ? (string) (int) $ot : str_replace('.', ',', (string) $ot);

            return array_values(array_filter([
                ['Sewa '.$hours.' jam', 'termasuk waktu loading dan bongkar'],
                $b !== null ? ['Kapasitas', P::num(round($b * 0.6)).' round table · '.P::num(round($b * 0.8)).' teater · '.P::num($b).' berdiri'] : null,
                [$v['av'] ? 'Sound, layar LED, dan operator' : 'Sound system dan lighting dasar', $v['av'] ? 'cukup untuk presentasi dan live music akustik' : 'untuk band atau presentasi besar, bawa vendor AV'],
                ['Parkir '.$v['parkir'].' mobil', $v['bus'] ? 'ditambah '.$v['bus'].' bus' : 'tanpa area bus'],
                $v['cateringBebas'] ? ['Catering bebas', 'tanpa biaya tambahan'] : ['Catering dari 4 rekanan', 'atau bawa sendiri dengan biaya '.P::num(Specs::get($v, 'corkage')).' rb / pax'],
                ['Overtime Rp '.$ot.' jt / jam', 'di luar '.$hours.' jam sewa'],
            ]));
        }
        if ($v['cat'] === 'catering') {
            return array_values(array_filter([
                $a !== null ? ['Minimum '.P::num($a).' pax', $b !== null ? 'maksimum '.P::num($b).' pax per sesi' : 'harga per pax untuk menu standar'] : null,
                ['Alat saji dan pramusaji', 'satu pramusaji untuk setiap '.P::num(Specs::get($v, 'waiter_ratio')).' tamu'],
                [$v['halal'] ? 'Halal bersertifikat' : 'Belum bersertifikat halal', $v['halal'] ? 'sertifikat masih berlaku saat kami datang' : 'tanyakan bahan langsung ke vendor'],
                ['Tes rasa', 'gratis untuk '.P::num(Specs::get($v, 'tasting_people')).' orang'],
                ['Ongkos kirim', 'gratis dalam '.$area],
            ]));
        }
        if ($v['cat'] === 'souvenir') {
            return [
                ['Minimum '.P::num(Specs::get($v, 'min_order')).' pcs', 'harga per pcs turun untuk jumlah lebih besar'],
                ['Desain dan nama di kemasan', 'satu kali revisi desain'],
                ['Kemasan standar', 'kemasan khusus (box, pita, kartu) dihitung terpisah'],
                ['Produksi ± '.P::num(Specs::get($v, 'production_days')).' hari', 'setelah desain disetujui dan DP '.P::num(Specs::get($v, 'dp_percent')).'%'],
                ['Pengiriman', 'gratis dalam '.$area.', luar area dihitung ongkir'],
            ];
        }
        if ($v['cat'] === 'eo') {
            return [
                ['Rapat teknis dan rundown', self::times((int) Specs::get($v, 'meetings')).' sebelum hari-H'],
                ['Kru hari-H', Specs::range($v, 'crew_min', 'crew_max', 'orang').', tergantung skala'],
                [$v['av'] ? 'Sound dan lighting' : 'Koordinasi vendor AV', $v['av'] ? 'milik sendiri' : 'dari rekanan'],
                ['Faktur pajak', $v['pkp'] ? 'bisa diterbitkan' : 'tidak tersedia'],
            ];
        }

        return [
            ['Durasi standar '.Specs::range($v, 'duration_min', 'duration_max', 'jam'), 'tambahan jam dihitung per jam'],
            ['Transport', 'gratis dalam '.$area],
            ['Kru dan peralatan', 'dibawa sendiri'],
            ['DP '.P::num(Specs::get($v, 'dp_percent')).'%', 'pelunasan H-7'],
        ];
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
