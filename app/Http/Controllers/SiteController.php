<?php

namespace App\Http\Controllers;

use App\Catalog\Catalog;
use App\Catalog\Pages;
use App\Catalog\Present;
use App\Models\Lead;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class SiteController extends Controller
{
    private function page(string $view, array $props, int $status = 200): Response
    {
        return response()->view('pages.'.$view, ['p' => $props], $status);
    }

    public function home(): Response
    {
        return $this->page('home', Pages::home());
    }

    public function branch(string $type): Response
    {
        return $this->page('branch', Pages::branch($type));
    }

    public function listing(Request $request, string $type, string $cat, ?string $area = null): Response
    {
        abort_unless(Catalog::hasCategory($type, $cat), 404);

        // Halaman pendarat /{type}/{cat}/{area} dengan ?area= lain dijawab di alamatnya sendiri
        // (beberapa area tampil, judul & tulisan tetap milik halaman area itu; tanpa lompatan URL
        // yang bisa berputar). Tautan internal selalu menuju /{type}/{cat}?area=a,b.
        return $this->page('listing', $this->listingProps($type, $cat, $area, $request->query(), asQuery: $area !== null && $request->query->has('area')));
    }

    /** /{type}/vendor: semua vendor jenis acara ini; kategori & area lewat query string. */
    public function allVendors(Request $request, string $type): Response
    {
        return $this->page('listing', $this->listingProps($type, null, null, $request->query()));
    }

    /**
     * Props daftar + ?halaman=N (card #14): halaman N dihitung dengan ukuran batch server
     * (Pages::BATCH, 12) dan ditampilkan utuh di server tanpa JS (kartu 1..N*12, tautan
     * "Halaman berikutnya/sebelumnya"). Nilai tidak sah (0, negatif, huruf, di luar halaman
     * terakhir, array halaman[]=x) = halaman 1, tidak pernah 500.
     */
    private function listingProps(string $type, ?string $cat, ?string $area, \Symfony\Component\HttpFoundation\InputBag|array $query, bool $asQuery = false): array
    {
        $raw = $query instanceof \Symfony\Component\HttpFoundation\InputBag ? $query->all() : $query;
        // Daftar tanpa ?halaman: halaman 1 = 1 batch server (12) — sama dengan Pages::listing
        // tanpa argumen paging. ?halaman=N (2..last) = N × 12 kartu; N melewati halaman terakhir
        // dijepit ke halaman terakhir; nilai rusak (0, negatif, huruf, array) = halaman 1.
        // $emptySearch: false — komponen Livewire (Listing) merender keadaan kosong pencariannya
        // sendiri dari state komponen (satu kali per render), jadi Pages::listing tidak
        // menghitungnya lagi di sini.
        $first = Pages::listing($type, $cat, $area, $raw, Pages::BATCH, asQuery: $asQuery, page: 1, batch: Pages::BATCH, emptySearch: false);
        $page = Pages::pageParam($raw['halaman'] ?? null, $first['lastPage']) ?? 1;
        if ($page === 1) {
            return $first;
        }

        return Pages::listing($type, $cat, $area, $raw, Pages::BATCH, asQuery: $asQuery, page: $page, batch: Pages::BATCH, emptySearch: false);
    }

    /** /{type}/{cat}/{slug}: slug area menang atas slug vendor. */
    public function areaOrVendor(Request $request, string $type, string $cat, string $slug): Response
    {
        abort_unless(Catalog::hasCategory($type, $cat), 404);

        if (Catalog::area($slug)) {
            return $this->listing($request, $type, $cat, $slug);
        }

        $v = Catalog::vendor($slug);
        abort_unless($v && $v['cat'] === $cat && in_array($type, $v['types'], true), 404);

        return $this->page('detail', Pages::detail($type, $v));
    }


    public function bundles(?string $type = null): Response
    {
        return $this->page('bundles', Pages::bundles($type));
    }

    public function bundle(string $type, string $slug): Response
    {
        $b = Catalog::bundle($slug);
        abort_unless($b && $b['type'] === $type, 404);

        return $this->page('bundle', Pages::bundle($b));
    }

    public function collections(): Response
    {
        return $this->page('collections', Pages::collections());
    }

    public function collection(string $slug): Response
    {
        $c = Catalog::collection($slug);
        abort_unless($c, 404);

        return $this->page('collection', Pages::collection($c));
    }

    public function saved(): Response
    {
        return $this->page('saved', Pages::saved());
    }

    public function privacy(): Response
    {
        return $this->page('privacy', ['title' => 'Kebijakan privasi', 'page' => 'plain']);
    }

    /** Syarat & ketentuan (card #45): Markdown dari admin (Konten → Syarat & ketentuan). */
    public function terms(): Response
    {
        $body = Setting::value('terms_body') ?? '';
        $updated = Setting::value('terms_updated_at');

        return $this->page('terms', [
            'title' => 'Syarat & ketentuan',
            'page' => 'plain',
            'description' => 'Syarat & ketentuan penggunaan Kamalan Event Hub untuk pengguna dan vendor.',
            'body' => Str::markdown($body, ['html_input' => 'escape', 'allow_unsafe_links' => false]),
            'updated' => filled($updated) ? Carbon::parse($updated)->locale('id')->translatedFormat('d F Y') : null,
            'updated_iso' => filled($updated) ? Carbon::parse($updated)->toDateString() : null,
        ]);
    }

    public function savedData(Request $request): JsonResponse
    {
        $keys = array_filter(explode(',', (string) $request->query('keys', '')));

        return response()->json(['items' => Pages::savedItems($keys)]);
    }

    public function form(Request $request): Response
    {
        return $this->page('form', Pages::form($request->query()));
    }

    public function submit(Request $request): RedirectResponse
    {
        $request->merge(['wa' => preg_replace('/[\s.\-]/', '', (string) $request->input('wa'))]);

        $data = $request->validate([
            'jenis' => ['required', 'in:'.implode(',', array_keys(Catalog::types())).',lainnya'],
            'wa' => ['required', 'regex:/^(\+?62|0)8\d{7,11}$/'],
            'tanggal' => ['nullable', 'string', 'max:100'],
            'area' => ['nullable', 'string', 'max:60'],
            'tamu' => ['nullable', 'string', 'max:60'],
            'budget' => ['nullable', 'string', 'max:60'],
            'kategori' => ['nullable', 'string', 'max:40'],
            'cari' => ['nullable', 'string', 'max:2000'],
            'asal' => ['nullable', 'string', 'max:500'],
        ], [
            'jenis.required' => 'Pilih jenis acara.',
            'jenis.in' => 'Pilih jenis acara.',
            'wa.required' => 'Isi nomor WhatsApp.',
            'wa.regex' => 'Isi nomor WhatsApp yang diawali 08 atau 62, 10–13 digit.',
        ]);

        Lead::create($data);

        $due = Carbon::now()->locale('id');
        for ($n = 2; $n > 0;) {
            $due->addDay();
            if (! $due->isWeekend()) {
                $n--;
            }
        }

        $cat = Catalog::category($data['kategori'] ?? '');
        $area = Catalog::area($data['area'] ?? null);
        $summary = implode(' · ', array_filter([
            Catalog::type($data['jenis'])['name'] ?? 'Lainnya',
            $cat['name'] ?? null,
            $area['name'] ?? null,
            ! empty($data['tamu']) ? $data['tamu'].' tamu' : null,
            $data['budget'] ?? null,
            $data['tanggal'] ?? null,
        ]));

        $back = null;
        $origin = parse_url((string) ($data['asal'] ?? ''), PHP_URL_PATH) ?: '';
        $originQuery = [];
        parse_str((string) parse_url((string) ($data['asal'] ?? ''), PHP_URL_QUERY), $originQuery);
        $seg = array_values(array_filter(explode('/', $origin)));
        if (count($seg) >= 2 && Catalog::hasCategory($seg[0], $seg[1]) && (! isset($seg[2]) || Catalog::area($seg[2]))) {
            // Area: dari query ?area= (bisa beberapa) ditambah segmen area halaman pendarat.
            $areas = \App\Catalog\Filters::areas($originQuery['area'] ?? null, $seg[2] ?? null);
            $where = \App\Catalog\Filters::areaLabel($areas);
            $noun = Catalog::category($seg[1])['h1'][$seg[0]] ?? Catalog::category($seg[1])['name'];
            $back = [
                'href' => Present::listingPath($seg[0], $seg[1], $areas ?: null, $areas ? [] : [], asQuery: count($areas) > 1),
                'label' => 'Lanjut lihat '.mb_strtolower($noun).($areas ? ' di '.$where : ''),
            ];
        } elseif (Catalog::type($data['jenis'])) {
            $back = ['href' => '/'.$data['jenis'], 'label' => 'Lanjut menjelajah '.Catalog::type($data['jenis'])['name']];
        }

        return redirect('/kasih-tau-kami/terkirim')->with('sent', [
            'wa' => $data['wa'],
            'due' => $due->translatedFormat('l, j F'),
            'summary' => $summary,
            'back' => $back,
        ]);
    }

    public function success(Request $request): Response
    {
        return $this->page('success', Pages::success($request->session()->get('sent')));
    }

    /** Teruskan ke WhatsApp. Nanti di sini klik dicatat sebelum redirect. */
    public function go(Request $request, string $ref): RedirectResponse
    {
        $hit = Catalog::byRef($ref);
        abort_unless($hit, 404);
        [$kind, $item] = $hit;
        $type = $request->query('t');
        $placement = strtoupper((string) $request->query('p', 'LIST'));

        if ($kind === 'v') {
            $type = in_array($type, $item['types'], true) ? $type : $item['types'][0];
            \App\Support\Analytics::countClick($request, 'v', $item, $type, $placement);
            $url = Present::waUrl($item['wa'], Present::waMessage($item['name'], $type, $item['ref'], $placement));
        } else {
            \App\Support\Analytics::countClick($request, 'b', $item, $item['type'], $placement);
            $url = Present::waUrl($item['wa'], Present::waMessage($item['title'], $item['type'], $item['ref'], $placement));
        }

        return redirect()->away($url);
    }
}
