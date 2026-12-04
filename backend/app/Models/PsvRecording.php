<?php

namespace App\Models;

use App\Support\PsvGeometry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** A drive recorded with the route learner. An admin reviews it and turns it into a route. */
class PsvRecording extends Model
{
    /** A recording stops accepting points here (about 6 hours at one fix every 3 seconds). */
    public const MAX_POINTS = 8000;

    protected $fillable = ['user_id', 'operator', 'number', 'name', 'direction', 'status', 'started_at', 'finished_at'];

    protected $attributes = ['status' => 'recording', 'point_count' => 0, 'distance_m' => 0];

    protected function casts(): array
    {
        return ['points' => 'array', 'stops' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime', 'point_count' => 'integer', 'distance_m' => 'integer'];
    }

    protected static function booted(): void
    {
        static::creating(fn (PsvRecording $r) => $r->public_id ??= strtolower((string) Str::ulid()));
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function routes(): HasMany
    {
        return $this->hasMany(PsvRoute::class);
    }

    public function label(): string
    {
        return trim(($this->number ? $this->number.' · ' : '').($this->name ?: 'Recording '.$this->started_at?->format('j M H:i')));
    }

    /** The cleaned-up line of the drive. @return list<array{0: float, 1: float}> */
    public function cleanPath(): array
    {
        return PsvGeometry::fromFixes($this->points ?? []);
    }

    /** Average moving speed over the recording, km/h (null when it can't be told). */
    public function averageSpeedKmh(): ?float
    {
        $pts = $this->points ?? [];
        if (count($pts) < 2 || ! isset($pts[0][2])) {
            return null;
        }
        $seconds = (float) end($pts)[2] - (float) $pts[0][2];
        if ($seconds < 60 || $this->distance_m < 200) {
            return null;
        }

        return round(max(5.0, min(80.0, $this->distance_m / $seconds * 3.6)), 1);
    }

    /** Adds fixes, skipping any the phone already sent (a retried upload). Returns how many were new. */
    public function appendPoints(array $fixes, int $offset): int
    {
        $points = $this->points ?? [];
        $have = count($points);
        $new = array_slice($fixes, max(0, $have - $offset));
        if ($offset > $have) {
            $new = $fixes; // the phone is ahead of us (a lost upload): keep what we are given
        }
        $added = 0;
        $distance = (float) $this->distance_m;
        foreach ($new as $f) {
            if (count($points) >= self::MAX_POINTS) {
                break;
            }
            $fix = [round((float) $f['lat'], 6), round((float) $f['lng'], 6), (int) ($f['t'] ?? now()->timestamp), isset($f['accuracy']) ? round((float) $f['accuracy'], 1) : null];
            $last = end($points);
            if ($last && ($fix[3] ?? 0) <= 50) {
                $d = PsvGeometry::dist($last[0], $last[1], $fix[0], $fix[1]);
                $dt = max(1, $fix[2] - $last[2]);
                if ($d / $dt <= 45) {
                    $distance += $d;
                }
            }
            $points[] = $fix;
            $added++;
        }
        $this->points = $points;
        $this->point_count = count($points);
        $this->distance_m = (int) round($distance);
        $this->save();

        return $added;
    }

    /**
     * Makes a draft route from this recording: the cleaned line plus the stops that were marked during the drive.
     */
    public function toRoute(array $attributes = []): PsvRoute
    {
        $route = PsvRoute::query()->create(array_merge([
            'operator' => $this->operator ?: 'zr',
            'number' => $this->number ?: '?',
            'name' => $this->name ?: 'Recorded route',
            'direction' => $this->direction,
            'path' => $this->cleanPath(),
            'speed_kmh' => $this->averageSpeedKmh(),
            'status' => 'draft',
            'psv_recording_id' => $this->id,
        ], $attributes));

        foreach (array_values($this->stops ?? []) as $i => $s) {
            $route->stops()->create(['name' => ($s['name'] ?? null) ?: 'Stop '.($i + 1), 'lat' => $s['lat'], 'lng' => $s['lng'], 'seq' => $i + 1]);
        }
        $route->placeStops();

        return $route->fresh('stops');
    }
}
