<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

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

    /** Disk privat; tidak pernah punya URL publik. */
    public static function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk(config('media.video.disk', 'r2_private'));
    }
}
