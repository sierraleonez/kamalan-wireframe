<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Klik WhatsApp per hari × kode × jenis acara × tempat tombol (dari /go/{ref}). */
class WaClick extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['day' => 'date', 'clicks' => 'integer'];
    }
}
