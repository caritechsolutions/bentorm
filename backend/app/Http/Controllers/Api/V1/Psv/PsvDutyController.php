<?php

namespace App\Http\Controllers\Api\V1\Psv;

use App\Http\Controllers\Controller;
use App\Models\PsvAlert;
use App\Models\PsvDuty;
use App\Models\PsvVan;
use App\Services\Psv\PsvPlanner;
use App\Services\Psv\PsvVanService;
use App\Support\Features;
use Illuminate\Http\Request;

/** Driver app: going on duty in a fleet's van and reporting where it is. */
class PsvDutyController extends Controller
{
    public function __construct(private readonly PsvVanService $vans) {}

    /** The vans this driver may take out, and the duty they are on (if any). */
    public function status(Request $request): array
    {
        $driver = $request->user();
        $duty = $this->vans->dutyOf($driver->id);

        return [
            'vans' => $this->vans->vansFor($driver)->map(fn (PsvVan $v) => self::van($v, $driver->id))->all(),
            'duty' => $duty ? $this->duty($duty) : null,
        ];
    }

    public function start(Request $request): array
    {
        $d = $request->validate(['van' => ['required', 'string', 'max:40']]);
        $van = PsvVan::query()->where('public_id', $d['van'])->firstOrFail();

        return ['duty' => $this->duty($this->vans->start($request->user(), $van))];
    }

    public function points(Request $request): array
    {
        $d = $request->validate([
            'points' => ['required', 'array', 'min:1', 'max:120'],
            'points.*.lat' => ['required', 'numeric', 'between:-90,90'], 'points.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'points.*.t' => ['required', 'integer', 'min:1'],
            'points.*.speed' => ['nullable', 'numeric'], 'points.*.heading' => ['nullable', 'numeric'], 'points.*.accuracy' => ['nullable', 'numeric', 'min:0'],
        ]);
        $duty = $this->vans->dutyOf($request->user()->id);
        abort_unless($duty, 409, 'You are off duty.');

        return ['duty' => $this->duty($this->vans->ping($duty, $d['points']))];
    }

    public function end(Request $request): array
    {
        if ($duty = $this->vans->dutyOf($request->user()->id)) {
            $this->vans->end($duty, 'driver');
        }

        return ['duty' => null];
    }

    private static function van(PsvVan $v, int $driverId): array
    {
        $routes = $v->routes();
        $with = $v->duty && $v->duty->driver_id !== $driverId ? $v->duty->driver?->firstName() : null;

        return [
            'id' => $v->public_id, 'plate' => $v->plate, 'label' => $v->label, 'operator' => $v->operator, 'number' => $v->number, 'line' => $v->line(),
            'fleet' => $v->fleet?->name, 'status' => $v->status,
            'route_name' => $routes->first()?->name,
            // Why it can't go out right now, in words for the driver; null when it can.
            'blocked' => match (true) {
                $v->status === PsvVan::PENDING => 'Being checked by Ride Coop',
                $v->status !== PsvVan::APPROVED => 'Not allowed on the road right now',
                $routes->isEmpty() => "Route {$v->number} isn't on Ride Coop yet",
                $with !== null => "On the road with {$with}",
                default => null,
            },
        ];
    }

    private function duty(PsvDuty $d): array
    {
        $d->loadMissing(['van.fleet', 'route']);
        $open = PsvAlert::query()->where('psv_duty_id', $d->id)->whereNull('ended_at')->pluck('type')->all();
        $routes = $d->van->routes();

        return [
            'id' => $d->public_id,
            'van' => ['id' => $d->van->public_id, 'plate' => $d->van->plate, 'line' => $d->van->line(), 'fleet' => $d->van->fleet?->name],
            'started_at' => $d->started_at->toIso8601String(),
            'route' => $d->route ? PsvPlanner::routeSummary($d->route) : null,
            // The line of each direction, for the driver's map.
            'routes' => $routes->map(fn ($r) => ['id' => $r->public_id, 'direction' => $r->direction, 'name' => $r->name, 'color' => $r->displayColor(), 'path' => $r->path])->all(),
            'speed_kmh' => $d->speed_kmh, 'speed_limit_kmh' => (int) Features::number('psv.speed_limit_kmh'),
            'speeding' => in_array(PsvAlert::SPEEDING, $open, true), 'off_route' => in_array(PsvAlert::OFF_ROUTE, $open, true),
            'distance_m' => $d->distance_m,
            'rating' => $d->van->rating_count ? round((float) $d->van->rating_avg, 1) : null, 'rating_count' => $d->van->rating_count,
        ];
    }
}
