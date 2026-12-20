<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** A driver on the road in a van: from going on duty to going off, with where the van is now. */
class PsvDuty extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime', 'ended_at' => 'datetime', 'located_at' => 'datetime', 'off_route_since' => 'datetime', 'trail_at' => 'datetime',
            'lat' => 'float', 'lng' => 'float', 'speed_kmh' => 'float', 'max_speed_kmh' => 'float',
            'heading' => 'integer', 'offset_m' => 'integer', 'off_line_m' => 'integer', 'distance_m' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (PsvDuty $d) => $d->public_id ??= strtolower((string) Str::ulid()));
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function van(): BelongsTo
    {
        return $this->belongsTo(PsvVan::class, 'psv_van_id');
    }

    public function fleet(): BelongsTo
    {
        return $this->belongsTo(Fleet::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function route(): BelongsTo
    {
        return $this->belongsTo(PsvRoute::class, 'psv_route_id');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(PsvAlert::class);
    }

    public function scopeRunning($q)
    {
        return $q->whereNull('ended_at');
    }

    public function isRunning(): bool
    {
        return $this->ended_at === null;
    }
}
