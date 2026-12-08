<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A named boarding point on a PSV route. */
class PsvStop extends Model
{
    protected $fillable = ['psv_route_id', 'seq', 'name', 'lat', 'lng', 'offset_m', 'time_s'];

    protected function casts(): array
    {
        return ['lat' => 'float', 'lng' => 'float', 'seq' => 'integer', 'offset_m' => 'integer', 'time_s' => 'integer'];
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(PsvRoute::class, 'psv_route_id');
    }
}
