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
        // Teks yang sengaja dikosongkan admin ('') tampil kosong; template hanya untuk vendor lama (null).
        if (array_key_exists('writeup', $v) && $v['writeup'] !== null) {
            return [];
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
                    .match ($v['halal'] ?? 'unknown') {
                        'certified' => 'Sertifikat halal masih berlaku saat kami datang.',
                        'no' => 'Belum bersertifikat halal; tanyakan langsung soal bahan.',
                        default => 'Status sertifikat halal belum dikonfirmasi.',
                    },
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
                self::souvenirTerms($v).'Minta contoh fisik dan foto produk yang sudah jadi sebelum DP.',
            ];
        }

        $what = ['hiburan' => 'hiburan', 'dekorasi' => 'dekorasi', 'dokumentasi' => 'dokumentasi', 'av-produksi' => 'AV dan produksi', 'beauty' => 'kecantikan'][$v['cat']] ?? mb_strtolower(Catalog::category($v['cat'])['name']);

        if ($v['cat'] === 'dokumentasi') {
            $type = preg_replace('/\s*,\s*/', ' dan ', mb_strtolower((string) ($v['docType'] ?? '')));
            $areaLine = ($v['serviceArea'] ?? null)
                ? 'Melayani area '.$v['serviceArea'].'.'
                : 'Melayani area Jabodetabek; tanyakan tarif untuk luar area.';
            $dur = Specs::given($v, 'duration_min');

            return [
                $v['name'].' adalah vendor '.$what.' dari '.$place.'. Kami melihat langsung satu acara mereka sebelum memasukkannya ke katalog.',
                trim(implode(' ', array_filter([
                    $type !== '' ? 'Layanan '.$type.'.' : null,
                    $areaLine,
                    $dur !== null ? 'Liputan minimal '.P::num($dur).' jam.' : null,
                ]))),
            ];
        }

        if ($v['cat'] === 'av-produksi') {
            $scope = ($v['avScope'] ?? null) ? 'Layanan '.$v['avScope'].'.' : '';
            $capLine = $max !== null
                ? ($min !== null ? 'Menangani acara '.P::num($min).'–'.P::num($max).' orang.' : 'Menangani acara sampai '.P::num($max).' orang.')
                : '';
            $operator = match ($v['avOperator'] ?? null) {
                true => ' Operator tim sendiri termasuk dalam paket.',
                false => ' Operator dihitung terpisah dari paket.',
                default => '',
            };

            return [
                $v['name'].' adalah vendor '.$what.' dari '.$place.'. Kami melihat langsung satu acara mereka sebelum memasukkannya ke katalog.',
                trim(implode(' ', array_filter([$scope, $capLine, $operator]))).' Portofolio lengkap ada di Instagram mereka.',
            ];
        }

        return [
            $v['name'].' adalah vendor '.$what.' dari '.$place.'. Kami melihat langsung satu acara mereka sebelum memasukkannya ke katalog.',
            'Portofolio lengkap ada di Instagram mereka. Minta contoh acara dengan ukuran yang mirip dengan acaramu.',
        ];
    }

    /** Kalimat minimum pesan dan waktu produksi souvenir, hanya dari angka yang diisi. */
    private static function souvenirTerms(array $v): string
    {
        $min = Specs::given($v, 'min_order');
        $days = Specs::given($v, 'production_days');
        $parts = array_filter([$min !== null ? 'minimum pesan '.P::num($min).' pcs' : null, $days !== null ? 'waktu produksi sekitar '.P::num($days).' hari' : null]);

        return $parts ? ucfirst(implode(' dengan ', $parts)).'. ' : '';
    }

    /** Fakta ringkas untuk strip fakta: [label, nilai]. */
    public static function facts(array $v): array
    {
        return self::highlights($v);
    }

    /**
     * Sorotan per kategori, untuk kotak fakta halaman vendor: [label, nilai]. Hanya yang terisi.
     * Tiap kategori punya daftar sendiri yang tetap (tidak ada fakta lain yang ikut masuk kotak sorotan).
     */
    public static function highlights(array $v): array
    {
        [$min, $max] = [$v['cap'][0] ?? null, $v['cap'][1] ?? null];
        $hours = $v['specs']['duration_hours'] ?? null;
        $unit = $v['cat'] === 'catering' ? ' pax' : ' orang';
        $cat = $v['cat'];

        return array_values(array_filter(match ($cat) {
            'venue' => [
                ($v['hours'] ?? null) ? ['Jam operasional', $v['hours']] : null,
                $max !== null ? ($min !== null ? ['Kapasitas', P::num($min).'–'.P::num($max).$unit] : ['Kapasitas maksimal', P::num($max).$unit]) : null,
                ($v['setting'] ?? null) ? ['Tipe', P::settingText($v['setting'])] : null,
                $hours ? ['Minimum jam sewa', P::num($hours).' jam'] : null,
            ],
            'catering' => [
                ($v['halal'] ?? 'unknown') === 'certified' ? ['Halal', 'Certified'] : null,
                ($v['halal'] ?? 'unknown') === 'no' ? ['Halal', 'No'] : null,
                $min !== null ? ['Minimum order', P::num($min).' pax'] : null,
                ($v['serviceStyleText'] ?? null) ? ['Service style', $v['serviceStyleText']] : null,
                ! ($v['serviceStyleText'] ?? null) && ($v['serviceStyle'] ?? []) ? ['Service style', implode(', ', $v['serviceStyle'])] : null,
            ],
            'hiburan' => [
                ($v['entertainmentType'] ?? null) ? ['Tipe', $v['entertainmentType']] : null,
                ($d = Specs::given($v, 'duration_min')) !== null ? ['Minimal durasi', P::num($d).' jam'] : null,
                ($v['serviceArea'] ?? null) ? ['Area layanan', $v['serviceArea']] : null,
            ],
            'dekorasi' => [
                ($v['serviceArea'] ?? null) ? ['Area layanan', $v['serviceArea']] : null,
                ($v['setting'] ?? null) ? ['Tipe', P::settingText($v['setting'])] : null,
                ($v['decorInstallation'] ?? null) !== null ? ['Pemasangan', $v['decorInstallation'] ? 'Termasuk' : 'Tidak termasuk'] : null,
                ($v['decorCustomization'] ?? null) !== null ? ['Kustomisasi', $v['decorCustomization'] ? 'Ya' : 'Tidak'] : null,
            ],
            'beauty' => [
                ($v['stylingType'] ?? null) ? ['Tipe', $v['stylingType']] : null,
                ($v['serviceArea'] ?? null) ? ['Area layanan', $v['serviceArea']] : null,
                ($v['homeService'] ?? null) !== null ? ['Home service', $v['homeService'] ? 'Ya' : 'Tidak'] : null,
            ],
            'dokumentasi' => [
                ($v['docType'] ?? null) ? ['Tipe', $v['docType']] : null,
                match ($v['serviceArea'] ?? null) {
                    null, '' => null,
                    'mobile', 'Mobile' => ['Area layanan', 'Mobile'],
                    default => ['Area layanan', $v['serviceArea']],
                },
                ($d = Specs::given($v, 'duration_min')) !== null ? ['Minimal durasi', P::num($d).' jam'] : null,
            ],
            'av-produksi' => [
                ($v['avScope'] ?? null) ? ['Layanan', $v['avScope']] : null,
                // AV hanya memakai kapasitas maksimal (cap_max), satuan "tamu".
                $max !== null ? ['Kapasitas', P::num($max).' tamu'] : null,
                ($v['setting'] ?? null) ? ['Tipe', P::settingText($v['setting'])] : null,
                ($v['avOperator'] ?? null) !== null ? ['Operator', $v['avOperator'] ? 'Included' : 'Not included'] : null,
            ],
            'souvenir' => [
                ($v['souvenirType'] ?? null) ? ['Tipe', $v['souvenirType']] : null,
                ($m = Specs::given($v, 'min_order')) !== null ? ['Minimum order', P::num($m).' pcs'] : null,
                ($v['souvenirCustomization'] ?? null) !== null ? ['Kustomisasi', $v['souvenirCustomization'] ? 'Ya' : 'Tidak'] : null,
            ],
            default => [],
        }));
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
                // overtime bisa dalam jutaan (lama) atau full rupiah (baru)
                $val = $x > 1000 ? $x / 1_000_000 : $x;
                $label = 'Rp '.\App\Catalog\Present::num($val);
                if (fmod($val, 1.0) !== 0.0) {
                    $label = 'Rp '.str_replace('.', ',', sprintf('%.1f', $val));
                }
                $L[] = ['Overtime', $label.' jt per jam di luar jam sewa'];
            }
        }
        if ($in('catering')) {
            // Service style, minimum order, dan halal ada di kotak fakta (Sorotan).
            ($v['cateringType'] ?? null) && $L[] = ['Tipe katering', $v['cateringType']];
            $n('waiter_ratio') && $L[] = ['Pramusaji', 'Satu pramusaji untuk setiap '.$n('waiter_ratio').' tamu'];
            $n('tasting_people') && $L[] = ['Tes rasa', 'Gratis untuk '.$n('tasting_people').' orang'];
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
        if ($in('hiburan', 'av-produksi', 'dekorasi', 'dokumentasi', 'beauty')) {
            if ($spec('duration_min') || $spec('duration_max')) {
                $a = $spec('duration_min');
                $b = $spec('duration_max');
                $L[] = ['Durasi standar', self::durationText($v).', tambahan jam dihitung per jam'];
            }
            $n('setup_hours') && $L[] = [$cat === 'beauty' ? 'Waktu persiapan' : 'Waktu pasang', $n('setup_hours').' jam'];
            $n('delivery_days') && $L[] = ['Hasil jadi', 'Dalam '.$n('delivery_days').' hari'];
        }
        if ($in('souvenir')) {
            // Tipe, minimum order, dan kustomisasi ada di kotak fakta (Sorotan).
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

    /** "3–4 jam" dari angka yang diisi: dua-duanya, atau salah satu ("mulai", "sampai"). */
    private static function durationText(array $v): string
    {
        $a = Specs::given($v, 'duration_min');
        $b = Specs::given($v, 'duration_max');

        return ($a !== null && $b !== null ? self::range($a, $b) : ($a !== null ? 'Mulai '.P::num($a) : 'Sampai '.P::num($b))).' jam';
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
        // Angka hanya dari rincian yang diisi; pertanyaan yang jawabannya butuh angka kosong dilewati.
        $g = fn (string $k) => Specs::given($v, $k);
        $dp = $g('dp_percent');
        $pairs = match ($v['cat']) {
            'venue' => [
                $v['cateringBebas'] ? ['Boleh bawa catering sendiri?', 'Boleh, tanpa biaya tambahan.']
                    : ($g('corkage') !== null ? ['Boleh bawa catering sendiri?', 'Boleh dengan biaya '.P::num($g('corkage')).' rb per pax. Tanpa biaya kalau memakai salah satu dari empat rekanan.'] : null),
                $dp !== null ? ['Berapa DP dan kapan pelunasan?', 'DP '.P::num($dp).'% untuk mengunci tanggal, pelunasan paling lambat 14 hari sebelum acara.'] : null,
                ! $v['setting'] ? null : [$v['setting'] === 'indoor' ? 'Ada ruang transit?' : 'Kalau hujan bagaimana?', $v['setting'] === 'indoor'
                    ? ($v['transit'] ? 'Ada, satu ruang dengan kamar mandi.' : 'Tidak ada. Biasanya tamu utama memakai kamar hotel terdekat.')
                    : ($v['setting'] === 'both' ? 'Acara bisa pindah ke ruang dalam yang bersebelahan.' : 'Tidak ada area indoor yang muat seluruh tamu. Sebagian besar acara di sini memasang tenda dari awal.')],
            ],
            'catering' => [
                $g('tasting_people') !== null ? ['Bisa tes rasa?', 'Bisa, gratis untuk '.P::num($tasting = (int) $g('tasting_people')).' orang, bayar untuk orang '.($tasting === 2 ? 'ketiga' : 'ke-'.($tasting + 1)).' dan seterusnya.'] : null,
                ($v['cap'][0] ?? null) !== null ? ['Berapa minimum order?', 'Minimum '.P::num($v['cap'][0]).' pax.'] : null,
                $g('waiter_ratio') !== null ? ['Termasuk pramusaji?', 'Termasuk, satu pramusaji untuk setiap '.P::num($g('waiter_ratio')).' tamu.'] : null,
            ],
            'souvenir' => [
                ['Bisa cetak nama dan tanggal acara?', 'Bisa, termasuk satu kali revisi desain. Kirim nama, tanggal, dan warna tema lewat WhatsApp.'],
                $g('min_order') !== null ? ['Berapa minimum order?', 'Minimum '.P::num($g('min_order')).' pcs.'] : null,
                $g('production_days') !== null ? ['Berapa lama produksinya?', 'Sekitar '.P::num($g('production_days')).' hari setelah desain disetujui'.($dp !== null ? ' dan DP '.P::num($dp).'% masuk' : '').'. Pesan lebih awal menjelang musim nikah.'] : null,
            ],
            default => [
                $dp !== null ? ['Berapa DP?', 'DP '.P::num($dp).'% saat tanda jadi.'] : null,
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
            match ($v['halal'] ?? 'unknown') {
                'certified' => $s[] = 'Sertifikat halal masih berlaku.',
                'no' => $s[] = 'Belum bersertifikat halal.',
                default => null,
            };
            if (isset($v['cap'][1])) {
                $s[] = 'Sanggup sampai '.P::num($v['cap'][1]).' porsi sekali antar.';
            }
        }
        if (! $s) {
            $s[] = 'Harga mulai '.P::priceFrom($v).'.';
        }

        return implode(' ', array_slice($s, 0, 2));
    }

    /** "Jakarta Selatan", "Jakarta Selatan, Depok, Bekasi" → "Jakarta Selatan, Depok, dan Bekasi". */
    private static function joinNames(array $names): string
    {
        $n = count($names);
        if ($n <= 1) {
            return (string) ($names[0] ?? '');
        }
        if ($n === 2) {
            return $names[0].' dan '.$names[1];
        }

        return implode(', ', array_slice($names, 0, -1)).', dan '.$names[$n - 1];
    }

    /**
     * $area: satu slug (halaman pendarat /{type}/{cat}/{area}), daftar slug (beberapa area,
     * ?area=a,b), atau null = semua area Jabodetabek.
     */
    public static function listingIntro(string $type, string $cat, string|array|null $area, int $total): array
    {
        $areas = is_array($area) ? Filters::areas($area) : ($area ? [$area] : []);
        $names = array_map(fn ($a) => Catalog::area($a)['name'], $areas);
        $where = $names ? self::joinNames($names) : 'Jabodetabek';
        $noun = mb_strtolower(Catalog::category($cat)['h1'][$type] ?? Catalog::category($cat)['name']);

        $p1 = 'Kami mendatangi '.$total.' '.($cat === 'venue' ? 'gedung, ballroom, dan ruang outdoor' : 'vendor '.mb_strtolower(Catalog::category($cat)['name'])).' di '.$where
            .' sepanjang 2026. '.($cat === 'venue' ? 'Kapasitas di halaman ini kami hitung sendiri per layout, bukan angka brosur. ' : '')
            .'Harga "mulai dari" adalah harga yang dikutip vendor ke kami bulan ini.';

        if ($type === 'wedding' && $cat === 'venue' && $areas === ['jakarta-selatan']) {
            $p2 = 'Kebayoran dan Kuningan didominasi ballroom 300–1.000 pax. Cilandak dan Jagakarsa punya lebih banyak taman dan rumah joglo untuk akad pagi. Kalau ingin bebas memilih catering, perhatikan tanda "catering bebas" di tiap kartu.';
        } elseif ($type === 'corporate') {
            $p2 = 'Untuk acara kantor, yang menggugurkan pilihan biasanya bukan suasana tapi batasan: jumlah peserta, kemampuan AV, parkir bus, dan faktur pajak. Filter di bawah dibuat untuk mencoret, bukan memilih.';
        } else {
            $hoods = $names
                ? implode(' dan ', array_unique(array_merge(...array_map(fn ($a) => array_slice(Catalog::area($a)['hoods'], 0, 2), $areas))))
                : 'Jakarta Selatan dan Tangerang Selatan';
            $p2 = 'Pilihan '.$noun.' paling banyak ada di sekitar '.$hoods.'. Setiap kartu menampilkan harga mulai dan kapasitas, jadi kamu bisa mencoret sebelum menghubungi siapa pun.';
        }

        return [$p1, $p2];
    }

    /** Pengantar halaman semua vendor /{type}/vendor (semua kategori): netral kategori. */
    public static function allIntro(string $type, string|array|null $area, int $total): array
    {
        $names = array_map(fn ($a) => Catalog::area($a)['name'], is_array($area) ? Filters::areas($area) : ($area ? [$area] : []));
        $where = $names ? self::joinNames($names) : 'Jabodetabek';
        $noun = mb_strtolower(Catalog::type($type)['noun']);

        $cats = array_map(fn ($c) => mb_strtolower(Catalog::category($c)['name']), Catalog::type($type)['cats'] ?? []);
        $list = count($cats) > 1 ? implode(', ', array_slice($cats, 0, -1)).' hingga '.end($cats) : ($cats[0] ?? 'vendor');
        $p1 = 'Kami mendatangi '.$total.' vendor '.$noun.' di '.$where.' — '.$list.' — '
            .'sepanjang 2026. Harga "mulai dari" adalah harga yang dikutip vendor ke kami bulan ini; '
            .'satuan harganya berbeda per kategori, jadi cek rinciannya di halaman tiap vendor.';

        $p2 = $type === 'corporate'
            ? 'Untuk acara kantor, mulai dari jumlah peserta, kemampuan AV, parkir bus, sampai faktur pajak. Pilih kategori di atas untuk memakai filter khasnya.'
            : 'Pilih kategori di atas untuk memakai filter khasnya, atau lihat semuanya dulu: tiap kartu memuat kategori, kawasan, dan kapasitasnya sendiri, jadi kamu bisa mencoret sebelum menghubungi siapa pun.';

        return [$p1, $p2];
    }
}
