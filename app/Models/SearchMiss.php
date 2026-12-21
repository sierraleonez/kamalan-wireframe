<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Satu pencarian tanpa hasil (card P3c-1). Tanpa IP dan tanpa user id.
 *
 * @property int $id
 * @property string $query
 * @property string $scope
 * @property array|null $filters
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class SearchMiss extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['query', 'scope', 'filters'];

    protected function casts(): array
    {
        return ['filters' => 'array', 'created_at' => 'datetime'];
    }
}
