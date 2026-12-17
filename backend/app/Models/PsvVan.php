<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * A fleet's van (ZR or minibus), fixed by its owner to one route number. Riders see it on the map while one of the
 * fleet's drivers is on the road in it. Checked by an admin before it can go on the road.
 */
class PsvVan extends Model
{
    public const OPERATORS = ['zr' => 'ZR van', 'minibus' => 'Minibus'];

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const SUSPENDED = 'suspended';

    protected $fillable = ['fleet_id', 'operator', 'number', 'plate', 'label', 'colour', 'seats'];

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return ['approved_at' => 'datetime', 'rating_avg' => 'float', 'rating_count' => 'integer', 'seats' => 'integer'];
    }

    protected static function booted(): void
    {
        static::creating(fn (PsvVan $v) => $v->public_id ??= strtolower((string) Str::ulid()));
        static::saving(fn (PsvVan $v) => $v->plate = self::cleanPlate($v->plate));
    }

    public static function cleanPlate(?string $plate): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', (string) $plate));
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function fleet(): BelongsTo
    {
        return $this->belongsTo(Fleet::class);
    }

    public function fleetDrivers(): BelongsToMany
    {
        return $this->belongsToMany(FleetDriver::class, 'fleet_driver_psv_van');
    }

    public function duties(): HasMany
    {
        return $this->hasMany(PsvDuty::class);
    }

    /** The duty running in this van now, if any. */
    public function duty(): HasOne
    {
        return $this->hasOne(PsvDuty::class)->whereNull('ended_at')->latestOfMany();
    }

    public function ratings(): HasMany
    {
        return $this->hasMany(PsvVanRating::class);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(PsvAlert::class);
    }

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    /** The published directions of the route this van runs. @return Collection<int, PsvRoute> */
    public function routes(): Collection
    {
        return PsvRoute::query()->published()->where('operator', $this->operator)->where('number', $this->number)->orderBy('id')->get();
    }

    /** "ZR 11" */
    public function line(): string
    {
        return ($this->operator === 'zr' ? 'ZR' : 'Minibus').' '.$this->number;
    }

    /** "ZR 11 · ZR123" */
    public function title(): string
    {
        return $this->line().' · '.$this->plate;
    }
}
