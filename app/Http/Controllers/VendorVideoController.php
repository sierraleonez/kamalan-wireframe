<?php

namespace App\Http\Controllers;

use App\Models\Vendor;
use App\Models\VendorVideo;
use App\Support\VideoLimitException;
use App\Support\VendorVideoUploads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Endpoint unggahan video vendor V2 (admin). Semua rute di routes/web.php di bawah middleware
 * panel admin (auth → tamu 401, admin → is_admin true selain itu 403, CSRF):
 *   POST   /admin/videos/start                 mulai unggahan (vendor_id atau upload_token + mime + bytes;
 *                                              opsional duration, width, height, poster_mime → poster_url PUT)
 *   POST   /admin/videos/{video}/complete      CompleteMultipartUpload + HeadObject + job
 *   POST   /admin/videos/{video}/abort         AbortMultipartUpload + hapus baris
 *   POST   /admin/videos/{video}/attach        (halaman create) tandai selesai diunggah; ditautkan saat vendor dibuat
 *   PATCH  /admin/videos/{video}/caption       simpan keterangan
 *   DELETE /admin/videos/{video}               hapus video (boleh saat diproses)
 *   POST   /admin/videos/{video}/move          geser urutan (naik/turun)
 *
 * Otorisasi per baris: baris vendor_id terisi → milik vendor tersebut (semua admin boleh, karena
 * ini panel admin); baris vendor_id null (halaman create) → wajib upload_token formulir yang sama.
 * Akun pengunjung (is_admin false) sudah ditolak 403 oleh middleware 'admin' (EnsureAdmin) sebelum
 * controller ini dijalankan.
 */
class VendorVideoController extends Controller
{
    private const START_LIMIT = 20;   // mulai unggahan per menit per admin

    public function start(Request $request): JsonResponse
    {
        $rules = [
            'vendor_id' => ['nullable', 'integer', 'required_without:upload_token'],
            'upload_token' => ['nullable', 'uuid', 'required_without:vendor_id'],
            'mime' => ['required', 'string', 'max:100'],
            'bytes' => ['required', 'integer', 'min:1'],
            'duration' => ['nullable', 'numeric', 'min:0'],
            'width' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'height' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'poster_mime' => ['nullable', 'string', Rule::in(array_keys(VendorVideoUploads::posterMimes()))],
        ];
        if ($request->filled('vendor_id')) {
            $rules['vendor_id'][] = 'exists:vendors,id';
        }
        $data = $request->validate($rules);
        // Kunci objek tidak pernah dipilih browser; abaikan saja kalau ada yang mencoba mengirimnya.
        unset($data['key'], $data['tmp_key'], $data['poster_key'], $data['s3_upload_id']);
        $hasVendor = $request->filled('vendor_id');
        $hasToken = $request->filled('upload_token');
        if ($hasVendor === $hasToken) {
            return response()->json(['message' => 'Isi salah satu: vendor_id atau upload_token.'], 422);
        }

        // Nilai dari browser dibulatkan ke bawah (floor), sama seperti yang dilakukan validator.
        $duration = isset($data['duration']) ? (int) floor((float) $data['duration']) : null;
        if ($duration !== null && $duration > VendorVideoUploads::maxSeconds()) {
            return response()->json(['message' => VendorVideoUploads::tooLongMessage()], 422);
        }

        $key = 'video-start:'.$request->user()->id;
        if (RateLimiter::tooManyAttempts($key, self::START_LIMIT)) {
            return response()->json(['message' => 'Terlalu banyak unggahan dimulai. Coba lagi sebentar lagi.'], 429)
                ->header('Retry-After', (string) RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 60);

        $meta = [
            'duration_s' => $duration,
            'width' => isset($data['width']) ? (int) $data['width'] : null,
            'height' => isset($data['height']) ? (int) $data['height'] : null,
            'poster_mime' => isset($data['poster_mime']) ? (string) $data['poster_mime'] : null,
        ];

        try {
            $plan = $hasVendor
                ? VendorVideoUploads::start(Vendor::findOrFail($data['vendor_id']), $data['mime'], (int) $data['bytes'], $duration, $meta)
                : VendorVideoUploads::startForToken((string) $data['upload_token'], $data['mime'], (int) $data['bytes'], $duration, $meta);
        } catch (VideoLimitException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $video = $plan['video'];

        return response()->json([
            'id' => $video->id,
            'token' => $video->upload_token,
            'part_size' => $plan['part_size'],
            'part_count' => $plan['part_count'],
            'parts' => $plan['parts'],
            'expires_at' => $plan['expires_at'],
            'poster_url' => $plan['poster_url'],
        ], 201);
    }

    /** Selesaikan unggahan setelah semua bagian selesai di PUT ke R2. */
    public function complete(Request $request, VendorVideo $video): JsonResponse
    {
        $this->authorizeRow($request, $video);
        $data = $request->validate([
            'parts' => ['required', 'array', 'min:1', 'max:'.VendorVideoUploads::maxParts()],
            'parts.*.part' => ['required', 'integer', 'min:1'],
            'parts.*.etag' => ['required', 'string', 'max:200'],
        ]);
        $pairs = array_map(fn ($p) => [(int) $p['part'], (string) $p['etag']], $data['parts']);
        usort($pairs, fn ($a, $b) => $a[0] <=> $b[0]);

        // 200 kalau sudah diproses sebelumnya (retry setelah respons hilang), tanpa mengulang S3.
        if ($video->status !== VendorVideo::UPLOADING) {
            return response()->json($this->row($video->fresh()));
        }

        try {
            $video = VendorVideoUploads::finish($video, $pairs);
        } catch (VideoLimitException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->row($video->fresh()));
    }

    /** Batalkan unggahan: AbortMultipartUpload + hapus baris. Tidak berlaku untuk video yang sudah selesai diunggah. */
    public function abort(Request $request, VendorVideo $video): JsonResponse
    {
        $this->authorizeRow($request, $video);
        if ($video->status !== VendorVideo::UPLOADING) {
            return response()->json(['message' => 'Video ini sudah selesai diunggah.'], 409);
        }
        VendorVideoUploads::abort($video);

        return response()->json(['ok' => true]);
    }

    /** Halaman create: tandai unggahan selesai; baris menunggu ditautkan ke vendor baru (processing bila konversi aktif, ready bila mati). */
    public function attach(Request $request, VendorVideo $video): JsonResponse
    {
        $this->authorizeRow($request, $video);
        $data = $request->validate([
            'parts' => ['required', 'array', 'min:1', 'max:'.VendorVideoUploads::maxParts()],
            'parts.*.part' => ['required', 'integer', 'min:1'],
            'parts.*.etag' => ['required', 'string', 'max:200'],
        ]);
        $pairs = array_map(fn ($p) => [(int) $p['part'], (string) $p['etag']], $data['parts']);
        usort($pairs, fn ($a, $b) => $a[0] <=> $b[0]);

        if ($video->status !== VendorVideo::UPLOADING) {
            return response()->json($this->row($video->fresh()));
        }
        if ($video->vendor_id !== null) {
            return response()->json(['message' => 'Video ini sudah milik vendor.'], 409);
        }

        try {
            $video = VendorVideoUploads::finish($video, $pairs);
        } catch (VideoLimitException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($this->row($video->fresh()));
    }

    public function caption(Request $request, VendorVideo $video): JsonResponse
    {
        $this->authorizeRow($request, $video);
        $data = $request->validate(['caption' => ['nullable', 'string', 'max:160']]);
        $video->forceFill(['caption' => filled($data['caption'] ?? null) ? trim($data['caption']) : null])->save();

        return response()->json($this->row($video));
    }

    /** Hapus video (baris + objeknya di r2_private). Boleh saat memproses; unggahan berjalan dibatalkan dulu. */
    public function destroy(Request $request, VendorVideo $video): JsonResponse
    {
        $this->authorizeRow($request, $video);
        $video->delete();

        return response()->json(['ok' => true]);
    }

    /** Geser urutan video di dalam vendor (edit) atau di dalam token (create). */
    public function move(Request $request, VendorVideo $video): JsonResponse
    {
        $this->authorizeRow($request, $video);
        $data = $request->validate(['direction' => ['required', 'in:up,down']]);

        $ids = VendorVideo::query()
            ->when($video->vendor_id, fn ($q) => $q->where('vendor_id', $video->vendor_id), fn ($q) => $q->whereNull('vendor_id')->where('upload_token', $video->upload_token))
            ->orderBy('sort')->orderBy('id')->pluck('id')->all();
        $i = array_search($video->id, $ids, true);
        $j = $data['direction'] === 'up' ? $i - 1 : $i + 1;
        if ($i === false || $j < 0 || $j >= count($ids)) {
            return response()->json(['ok' => true]);
        }
        [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]];
        foreach ($ids as $sort => $id) {
            VendorVideo::whereKey($id)->update(['sort' => $sort]);
        }

        return response()->json(['ids' => $ids]);
    }

    /** Baris milik vendor terlihat oleh admin mana pun; baris halaman create wajib cocok upload_token formulir. */
    private function authorizeRow(Request $request, VendorVideo $video): void
    {
        if ($video->vendor_id !== null) {
            return;
        }
        $token = (string) $request->header('X-Upload-Token', '');
        abort_unless($token !== '' && hash_equals((string) $video->upload_token, $token), 403, 'Unggahan ini milik formulir lain.');
    }

    /** @return array<string, mixed> */
    private function row(VendorVideo $video): array
    {
        return [
            'id' => $video->id,
            'token' => $video->upload_token,
            'vendor_id' => $video->vendor_id,
            'status' => $video->status,
            'status_label' => $video->statusLabel(),
            'error' => $video->error,
            'caption' => $video->caption,
            'bytes' => $video->bytes,
            'duration_s' => $video->duration_s,
            'width' => $video->width,
            'height' => $video->height,
            'poster_url' => $video->posterUrl(),
            'sort' => $video->sort,
        ];
    }
}
