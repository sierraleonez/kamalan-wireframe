<?php

use App\Catalog\Catalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Daftar "Yang termasuk" lama diisi otomatis dari template (migrasi 2026_10_07_000003/4 dan formulir buat vendor).
 * Sekarang halaman membentuk Fasilitas dari isian Rincian, jadi daftar template yang tersimpan akan menggandakannya.
 * Migrasi ini mengosongkan (NULL) `included` yang PERSIS sama dengan keluaran template lama untuk baris vendornya;
 * daftar yang pernah diedit tangan tidak disentuh. Aman diulang: baris yang sudah NULL dilewati.
 *
 * Template lama disalin beku di sini (jangan diubah, jangan diganti dengan memanggil kelas aplikasi).
 */
return new class extends Migration
{
    /** Default rincian seperti di Specs lama. */
    private const DEFAULTS = [
        'duration_hours' => 6, 'corkage' => 25, 'waiter_ratio' => 25, 'tasting_people' => 2, 'meetings' => 2,
        'crew_min' => 4, 'crew_max' => 10, 'duration_min' => 3, 'duration_max' => 4, 'min_order' => 100,
        'production_days' => 14, 'dp_percent' => 30,
    ];

    public function up(): void
    {
        $cats = DB::table('categories')->pluck('slug', 'id');
        $areas = DB::table('areas')->pluck('name', 'id');
        $cleared = 0;

        foreach (DB::table('vendors')->whereNotNull('included')->orderBy('id')->get() as $row) {
            $stored = json_decode((string) $row->included, true);
            if (! is_array($stored)) {
                continue;
            }
            $v = [
                'cat' => $cats[$row->category_id] ?? '',
                'areaName' => $areas[$row->area_id] ?? '',
                'cap' => [$row->cap_min === null ? null : (int) $row->cap_min, $row->cap_max === null ? null : (int) $row->cap_max],
                'price' => (int) $row->price,
                'av' => (bool) $row->av, 'pkp' => (bool) $row->pkp, 'halal' => (bool) $row->halal,
                'cateringBebas' => (bool) $row->catering_bebas,
                'parkir' => (int) $row->parkir, 'bus' => (int) $row->bus,
                'specs' => $row->specs === null ? [] : (json_decode((string) $row->specs, true) ?: []),
            ];
            $template = array_map(fn ($i) => ['label' => (string) $i[0], 'note' => (string) $i[1]], $this->oldIncluded($v));
            $current = array_map(fn ($i) => ['label' => (string) ($i['label'] ?? ''), 'note' => (string) ($i['note'] ?? '')], array_values($stored));

            if ($stored !== [] && json_encode($current) === json_encode($template)) {
                DB::table('vendors')->where('id', $row->id)->update(['included' => null]);
                $cleared++;
            }
        }

        if ($cleared) {
            Catalog::flush();
        }
    }

    public function down(): void
    {
        // Daftar template bisa dibentuk ulang kapan saja; tidak ada yang perlu dikembalikan.
    }

    private function num(int|float $n): string
    {
        return number_format($n, 0, ',', '.');
    }

    /** Nilai rincian tersimpan, atau default (overtime: 8% harga). */
    private function spec(array $v, string $key): int|float|null
    {
        $value = $v['specs'][$key] ?? null;
        if ($value !== null) {
            return $value;
        }
        if ($key === 'overtime') {
            return round($v['price'] * 0.8) / 10;
        }

        return self::DEFAULTS[$key] ?? null;
    }

    private function range(array $v, string $min, string $max, string $unit): string
    {
        $a = $this->spec($v, $min);
        $b = $this->spec($v, $max);

        return $this->num($a).($b !== null && $b != $a ? '–'.$this->num($b) : '').' '.$unit;
    }

    private function times(int $n): string
    {
        return ([1 => 'satu', 2 => 'dua', 3 => 'tiga', 4 => 'empat', 5 => 'lima'][$n] ?? (string) $n).' kali';
    }

    /** Salinan beku Copy::included sebelum Fasilitas. */
    private function oldIncluded(array $v): array
    {
        $a = $v['cap'][0] ?? null;
        $b = $v['cap'][1] ?? null;
        $area = $v['areaName'];

        if ($v['cat'] === 'venue') {
            $hours = $this->num($this->spec($v, 'duration_hours'));
            $ot = $this->spec($v, 'overtime');
            $ot = fmod($ot, 1.0) == 0.0 ? (string) (int) $ot : str_replace('.', ',', (string) $ot);

            return array_values(array_filter([
                ['Sewa '.$hours.' jam', 'termasuk waktu loading dan bongkar'],
                $b !== null ? ['Kapasitas', $this->num(round($b * 0.6)).' round table · '.$this->num(round($b * 0.8)).' teater · '.$this->num($b).' berdiri'] : null,
                [$v['av'] ? 'Sound, layar LED, dan operator' : 'Sound system dan lighting dasar', $v['av'] ? 'cukup untuk presentasi dan live music akustik' : 'untuk band atau presentasi besar, bawa vendor AV'],
                ['Parkir '.$v['parkir'].' mobil', $v['bus'] ? 'ditambah '.$v['bus'].' bus' : 'tanpa area bus'],
                $v['cateringBebas'] ? ['Catering bebas', 'tanpa biaya tambahan'] : ['Catering dari 4 rekanan', 'atau bawa sendiri dengan biaya '.$this->num($this->spec($v, 'corkage')).' rb / pax'],
                ['Overtime Rp '.$ot.' jt / jam', 'di luar '.$hours.' jam sewa'],
            ]));
        }
        if ($v['cat'] === 'catering') {
            return array_values(array_filter([
                $a !== null ? ['Minimum '.$this->num($a).' pax', $b !== null ? 'maksimum '.$this->num($b).' pax per sesi' : 'harga per pax untuk menu standar'] : null,
                ['Alat saji dan pramusaji', 'satu pramusaji untuk setiap '.$this->num($this->spec($v, 'waiter_ratio')).' tamu'],
                [$v['halal'] ? 'Halal bersertifikat' : 'Belum bersertifikat halal', $v['halal'] ? 'sertifikat masih berlaku saat kami datang' : 'tanyakan bahan langsung ke vendor'],
                ['Tes rasa', 'gratis untuk '.$this->num($this->spec($v, 'tasting_people')).' orang'],
                ['Ongkos kirim', 'gratis dalam '.$area],
            ]));
        }
        if ($v['cat'] === 'souvenir') {
            return [
                ['Minimum '.$this->num($this->spec($v, 'min_order')).' pcs', 'harga per pcs turun untuk jumlah lebih besar'],
                ['Desain dan nama di kemasan', 'satu kali revisi desain'],
                ['Kemasan standar', 'kemasan khusus (box, pita, kartu) dihitung terpisah'],
                ['Produksi ± '.$this->num($this->spec($v, 'production_days')).' hari', 'setelah desain disetujui dan DP '.$this->num($this->spec($v, 'dp_percent')).'%'],
                ['Pengiriman', 'gratis dalam '.$area.', luar area dihitung ongkir'],
            ];
        }
        if ($v['cat'] === 'eo') {
            return [
                ['Rapat teknis dan rundown', $this->times((int) $this->spec($v, 'meetings')).' sebelum hari-H'],
                ['Kru hari-H', $this->range($v, 'crew_min', 'crew_max', 'orang').', tergantung skala'],
                [$v['av'] ? 'Sound dan lighting' : 'Koordinasi vendor AV', $v['av'] ? 'milik sendiri' : 'dari rekanan'],
                ['Faktur pajak', $v['pkp'] ? 'bisa diterbitkan' : 'tidak tersedia'],
            ];
        }

        return [
            ['Durasi standar '.$this->range($v, 'duration_min', 'duration_max', 'jam'), 'tambahan jam dihitung per jam'],
            ['Transport', 'gratis dalam '.$area],
            ['Kru dan peralatan', 'dibawa sendiri'],
            ['DP '.$this->num($this->spec($v, 'dp_percent')).'%', 'pelunasan H-7'],
        ];
    }
};
