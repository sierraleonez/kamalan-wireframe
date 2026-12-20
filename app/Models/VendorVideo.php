<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Satu video vendor. File ada di disk r2_private (config media.video.disk): potongan unggahan sementara
 * (tmp_key), mp4 final 720p (key), dan sampul (poster_key). Menghapus record = menghapus semua objeknya.
 * Status: uploading → processing → ready, atau failed (dengan pesan error).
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

    public function deleteObjects(): void
    {
        $keys = $this->objectKeys();
        if ($keys !== []) {
            static::disk()->delete($keys);
        }
    }

    public function isReady(): bool
    {
        return $this->status === self::READY;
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
