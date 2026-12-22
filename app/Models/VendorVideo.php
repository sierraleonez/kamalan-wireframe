<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use App\Support\VendorVideoUploads;
use RuntimeException;
use Throwable;

/**
 * Satu video vendor. File ada di disk r2_private (config media.video.disk): potongan unggahan sementara
 * (tmp_key), video final (key; mp4 720p hasil konversi atau unggahan asli bila konversi mati), dan
 * sampul (poster_key). Menghapus record = menghapus semua objeknya.
 * Status: uploading → processing → ready, atau uploading → ready (konversi mati), atau failed.
 */
class VendorVideo extends Model
{
    public const UPLOADING = 'uploading';

    public const PROCESSING = 'processing';

    public const READY = 'ready';

    public const FAILED = 'failed';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'duration_s' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'bytes' => 'integer',
            'sort' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // Foreign key cascade tidak menghapus file; hapus objeknya dulu baru barisnya.
        // PENTING: hapus per model (delete()), jangan query builder (VendorVideo::where(...)->delete()):
        // delete massal melewati model event, jadi objek video di r2_private tertinggal yatim (orphan).
        static::deleting(function (VendorVideo $video) {
            // Unggahan multipart yang belum selesai dibatalkan dulu (Complete/Abort tidak menghapus UploadId).
            // Best-effort: AbortMultipartUpload gagal (R2 error) tidak boleh menghalangi penghapusan baris;
            // galat sungguhan (mis. disk error saat menghapus objek) tetap dilempar ke pemanggil.
            if ($video->status === self::UPLOADING && filled($video->s3_upload_id)) {
                try {
                    VendorVideoUploads::abortMultipart($video);
                } catch (Throwable $e) {
                    report($e);
                }
            }
            $video->deleteObjects();
        });
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /** Objek yang dimiliki video ini di r2_private (yang terisi saja). @return list<string> */
    public function objectKeys(): array
    {
        return array_values(array_filter([$this->tmp_key, $this->key, $this->poster_key], fn ($k) => filled($k)));
    }

    /**
     * Hapus semua objek milik video ini di r2_private lewat lapisan disk.
     *
     * Sengaja TIDAK lewat klien S3 langsung: perintah prune video (V1) bergantung pada kegagalan
     * disk yang dilaporkan sebagai error, dan tes V1 menukar disk dengan Filesystem palsu.
     * Galat dari disk diteruskan ke pemanggil (controller & prune yang memutuskan).
     */
    public function deleteObjects(): void
    {
        $keys = array_values(array_unique($this->objectKeys()));
        if ($keys !== []) {
            static::disk()->delete($keys);
        }
    }

    public function isReady(): bool
    {
        return $this->status === self::READY;
    }

    public function isUploading(): bool
    {
        return $this->status === self::UPLOADING;
    }

    public function isProcessing(): bool
    {
        return $this->status === self::PROCESSING;
    }

    /** URL media lewat domain kita (V4; serah terima Caddy handle_response ke R2 privat). */
    public function videoUrl(): string
    {
        return url('/media/video/'.$this->id);
    }

    /** URL sampul (rute admin-only untuk vendor yang belum tampil di katalog); null kalau belum ada sampul. */
    public function posterUrl(): ?string
    {
        return $this->isReady() && filled($this->poster_key) ? url('/media/video/'.$this->id.'/poster') : null;
    }

    /** Label status di form admin. */
    public function statusLabel(): string
    {
        return match ($this->status) {
            self::UPLOADING => 'Mengunggah',
            self::PROCESSING => 'Memproses',
            self::READY => 'Siap',
            self::FAILED => 'Gagal',
            default => (string) $this->status,
        };
    }

    /** Label status untuk halaman buat vendor, di mana barisnya belum punya vendor_id. */
    public function scopePending(Builder $q): Builder
    {
        return $q->whereNull('vendor_id');
    }

    /** Video yang sudah jadi dan boleh dihitung terhadap batas per vendor. */
    public function scopeReady(Builder $q): Builder
    {
        return $q->where('status', self::READY);
    }

    /** Sisa unggahan: belum selesai diunggah atau belum tertaut ke vendor. */
    public function scopeUnattached(Builder $q): Builder
    {
        return $q->where(fn (Builder $w) => $w->where('status', self::UPLOADING)->orWhereNull('vendor_id'));
    }

    /**
     * Disk privat; tidak pernah punya URL publik.
     *
     * Menolak jalan kalau bucket r2_private kosong atau sama dengan bucket publik r2: video tidak boleh
     * pernah tertulis ke bucket yang bisa diakses publik.
     *
     * @throws \RuntimeException
     */
    public static function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        $name = config('media.video.disk', 'r2_private');
        $bucket = trim((string) config("filesystems.disks.{$name}.bucket", ''));

        if ($bucket === '') {
            throw new RuntimeException("Bucket untuk disk video \"{$name}\" (R2_PRIVATE_BUCKET) belum diisi; video vendor tidak boleh disimpan tanpa bucket privat.");
        }

        $public = trim((string) config('filesystems.disks.r2.bucket', ''));
        if ($public !== '' && $bucket === $public) {
            throw new RuntimeException("Bucket untuk disk video \"{$name}\" sama dengan bucket publik r2 ({$bucket}); video vendor tidak boleh disimpan di bucket publik.");
        }

        return Storage::disk($name);
    }
}
