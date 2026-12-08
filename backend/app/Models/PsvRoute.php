<?php

namespace App\Models;

use App\Support\PsvGeometry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** A PSV route in one direction of travel. Riders only see published routes. */
class PsvRoute extends Model
{
    public const OPERATORS = ['transport_board' => 'Transport Board bus', 'minibus' => 'Minibus', 'zr' => 'ZR van'];

    public const COLORS = ['transport_board' => '#1d4ed8', 'minibus' => '#ca8a04', 'zr' => '#475569'];

    protected $fillable = [
        'service_area_id', 'operator', 'number', 'name', 'direction', 'fare', 'currency', 'color', 'hail_anywhere', 'path',
        'first_departure', 'last_departure', 'headway_minutes', 'speed_kmh', 'status', 'psv_recording_id', 'notes', 'source_description', 'source_ref', 'source_notes', 'timetable',
    ];

    protected $attributes = ['status' => 'draft', 'currency' => 'BBD', 'hail_anywhere' => true, 'fare' => 0];

    protected function casts(): array
    {
        return ['path' => 'array', 'timetable' => 'array', 'hail_anywhere' => 'boolean', 'fare' => 'decimal:2', 'speed_kmh' => 'float', 'headway_minutes' => 'integer', 'length_m' => 'integer'];
    }

    protected static function booted(): void
    {
        static::creating(fn (PsvRoute $r) => $r->public_id ??= strtolower((string) Str::ulid()));
        static::saving(function (PsvRoute $r) {
            $path = PsvGeometry::clean($r->path);
            $r->path = $path;
            $r->length_m = (int) round(PsvGeometry::length($path));
            [$r->min_lat, $r->max_lat, $r->min_lng, $r->max_lng] = PsvGeometry::bbox($path) ?? [null, null, null, null];
        });
        // Journey lookups work from a cached index of the published routes.
        static::saved(fn () => \App\Services\Psv\PsvIndex::forget());
        static::deleted(fn () => \App\Services\Psv\PsvIndex::forget());
        // Stops keep their place along the line when the line changes.
        static::saved(fn (PsvRoute $r) => $r->wasChanged('path') || $r->wasRecentlyCreated ? $r->placeStops() : null);
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function stops(): HasMany
    {
        return $this->hasMany(PsvStop::class)->orderBy('seq');
    }

    public function serviceArea(): BelongsTo
    {
        return $this->belongsTo(ServiceArea::class);
    }

    public function recording(): BelongsTo
    {
        return $this->belongsTo(PsvRecording::class, 'psv_recording_id');
    }

    public function scopePublished($q)
    {
        return $q->where('status', 'published');
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }

    public function operatorLabel(): string
    {
        return self::OPERATORS[$this->operator] ?? 'PSV';
    }

    public function displayColor(): string
    {
        return $this->color ?: (self::COLORS[$this->operator] ?? '#475569');
    }

    /** "11 · Bridgetown – Oistins" */
    public function label(): string
    {
        return trim($this->number.' · '.$this->name, ' ·');
    }

    /** What is missing before riders can be shown this route (empty = ready). @return list<string> */
    public function publishProblems(): array
    {
        $problems = [];
        if (count($this->path ?? []) < 2 || $this->length_m < 200) {
            $problems[] = 'Draw the route on the map (at least 200 m).';
        }
        if (! $this->hail_anywhere && $this->stops()->count() < 2) {
            $problems[] = 'Add at least two stops, or allow boarding anywhere along the route.';
        }

        return $problems;
    }

    /** Works out each stop's distance along the line and numbers the stops in travel order. */
    public function placeStops(): void
    {
        $path = $this->path ?? [];
        if (count($path) < 2) {
            return;
        }
        $cum = PsvGeometry::cumulative($path);
        $stops = $this->stops()->get()->each(function (PsvStop $s) use ($path, $cum) {
            $s->offset_m = (int) round(PsvGeometry::project($path, $cum, (float) $s->lat, (float) $s->lng)['offset']);
        })->sortBy('offset_m')->values();
        foreach ($stops as $i => $s) {
            $s->seq = $i + 1;
            $s->saveQuietly();
        }
        \App\Services\Psv\PsvIndex::forget();
    }

    /** Is the route running at this time of day? Unknown hours count as running. */
    public function runsAt(\DateTimeInterface $when): bool
    {
        if (! $this->first_departure || ! $this->last_departure) {
            return true;
        }
        $t = $when->format('H:i:s');
        $first = substr((string) $this->first_departure, 0, 8);
        $last = substr((string) $this->last_departure, 0, 8);

        // A service that ends after midnight (e.g. 05:00 → 00:30).
        return $first <= $last ? ($t >= $first && $t <= $last) : ($t >= $first || $t <= $last);
    }

    public function hasTimetable(): bool
    {
        return is_array($this->timetable) && array_filter($this->timetable) !== [];
    }

    /**
     * The timetable as riders read it: days with the same departures are shown together.
     *
     * @return list<array{days: string, times: list<string>}>
     */
    public function timetableGroups(): array
    {
        if (! $this->hasTimetable()) {
            return [];
        }
        $names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $groups = [];
        foreach ($names as $d => $label) {
            $times = array_values($this->timetable[$d] ?? $this->timetable[(string) $d] ?? []);
            $last = count($groups) - 1;
            if ($last >= 0 && $groups[$last]['_t'] === $times) {
                $groups[$last]['to'] = $label;
            } else {
                $groups[] = ['from' => $label, 'to' => $label, '_t' => $times];
            }
        }
        $clock = fn (int $s) => sprintf('%02d:%02d', intdiv($s % 86400, 3600), intdiv($s % 3600, 60));

        return array_values(array_map(fn (array $g) => [
            'days' => $g['from'] === $g['to'] ? $g['from'] : $g['from'].' – '.$g['to'],
            'times' => array_map($clock, $g['_t']),
        ], array_filter($groups, fn (array $g) => $g['_t'] !== [])));
    }

    public function timetableText(): string
    {
        return implode("\n", array_map(fn (array $g) => $g['days'].': '.implode('  ', $g['times']), $this->timetableGroups()));
    }

    public function hoursLabel(): ?string
    {
        if (! $this->first_departure || ! $this->last_departure) {
            return null;
        }
        $f = fn ($t) => date('g:i a', strtotime((string) $t));

        return $f($this->first_departure).' – '.$f($this->last_departure);
    }
}
