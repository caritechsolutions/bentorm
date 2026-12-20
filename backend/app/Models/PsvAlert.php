<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A van going over the speed limit, or leaving its route. Open until the van is back within the limit. */
class PsvAlert extends Model
{
    public const SPEEDING = 'speeding';

    public const OFF_ROUTE = 'off_route';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime', 'peak' => 'float', 'threshold' => 'float', 'lat' => 'float', 'lng' => 'float', 'track' => 'array'];
    }

    public function van(): BelongsTo
    {
        return $this->belongsTo(PsvVan::class, 'psv_van_id');
    }

    public function duty(): BelongsTo
    {
        return $this->belongsTo(PsvDuty::class, 'psv_duty_id');
    }

    public function fleet(): BelongsTo
    {
        return $this->belongsTo(Fleet::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    /** "96 km/h (limit 80)" / "450 m off the route" */
    public function summary(): string
    {
        return $this->type === self::SPEEDING
            ? round($this->peak).' km/h (limit '.round($this->threshold).')'
            : round($this->peak).' m off the route';
    }
}
