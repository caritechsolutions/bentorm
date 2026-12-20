<?php

namespace App\Services\Psv;

use App\Models\Fleet;
use App\Models\FleetDriver;
use App\Models\PsvAlert;
use App\Models\PsvDuty;
use App\Models\PsvRoute;
use App\Models\PsvVan;
use App\Models\PsvVanRating;
use App\Models\User;
use App\Services\PushService;
use App\Support\Features;
use App\Support\PsvGeometry as G;
use App\Support\PushMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Van tracking: a fleet's driver goes on duty in one of its vans, the phone reports where the van is, riders see it
 * on its route and can rate it when they are near, and the owner and admins are told about speeding and leaving the
 * route.
 */
class PsvVanService
{
    /** A fix worse than this (metres) still moves the van on the map but never raises an alert. */
    private const ALERT_ACCURACY_M = 40.0;

    /** The trail keeps a point this often (seconds); every point while an alert is open. */
    private const TRAIL_EVERY_S = 10;

    /** An alert's stretch of trail starts this long before it and runs this long after (seconds). */
    private const ALERT_MARGIN_S = 120;

    /** A van keeps its direction unless it moves this far the other way. */
    private const TURN_BACK_M = 150.0;

    /** @var array<int, array{path: array, cum: array}> */
    private array $geo = [];

    public function __construct(private readonly PushService $push) {}

    // ---------------------------------------------------------------- who may drive what

    /** The vans this driver may take out: given to them by an approved fleet they have joined. */
    public function vansFor(User $driver): Collection
    {
        return PsvVan::query()
            ->whereHas('fleet', fn ($q) => $q->where('status', 'approved'))
            ->whereHas('fleetDrivers', fn ($q) => $q->where('driver_id', $driver->id)->where('status', FleetDriver::ACTIVE))
            ->with(['fleet', 'duty.driver'])->orderBy('plate')->get();
    }

    public function canDrive(User $driver, PsvVan $van): bool
    {
        return $van->fleet?->isApproved() && $van->fleetDrivers()->where('driver_id', $driver->id)->where('status', FleetDriver::ACTIVE)->exists();
    }

    /** Which of the fleet's vans a driver may take; taking away the one they are in ends their duty. */
    public function setVans(FleetDriver $fd, array $vanIds): void
    {
        $fd->vans()->sync($fd->fleet->vans()->whereKey($vanIds)->pluck('id'));
        if ($fd->driver_id && ($duty = $this->dutyOf($fd->driver_id)) && ! $fd->vans()->whereKey($duty->psv_van_id)->exists()) {
            $this->end($duty, 'owner');
        }
    }

    // ---------------------------------------------------------------- duty

    public function dutyOf(int $driverId): ?PsvDuty
    {
        return PsvDuty::query()->running()->where('driver_id', $driverId)->latest('id')->first();
    }

    public function start(User $driver, PsvVan $van): PsvDuty
    {
        abort_unless($this->canDrive($driver, $van), 403, 'This van has not been given to you.');
        if (! $van->isApproved()) {
            abort(409, $van->status === PsvVan::PENDING ? "{$van->plate} is still being checked by Ride Coop." : "{$van->plate} can't go on the road right now.");
        }
        if ($driver->driverProfile?->is_online) {
            abort(409, 'Go offline from taxi rides before going on duty in a van.');
        }
        if ($van->routes()->isEmpty()) {
            abort(409, "Route {$van->number} isn't on Ride Coop yet. Ask the fleet owner to check the van's route.");
        }

        return DB::transaction(function () use ($driver, $van) {
            $van = PsvVan::query()->lockForUpdate()->findOrFail($van->id);
            $other = PsvDuty::query()->running()->where('psv_van_id', $van->id)->where('driver_id', '!=', $driver->id)->with('driver')->first();
            if ($other) {
                abort(409, "{$van->plate} is on the road with {$other->driver?->firstName()}. They need to go off duty first.");
            }
            // One van at a time: going on duty in another van ends the last one.
            PsvDuty::query()->running()->where('driver_id', $driver->id)->where('psv_van_id', '!=', $van->id)->get()->each(fn (PsvDuty $d) => $this->end($d, 'driver'));

            return PsvDuty::query()->running()->where('driver_id', $driver->id)->where('psv_van_id', $van->id)->first()
                ?? PsvDuty::query()->create(['psv_van_id' => $van->id, 'fleet_id' => $van->fleet_id, 'driver_id' => $driver->id, 'started_at' => now()]);
        });
    }

    public function end(PsvDuty $duty, string $reason = 'driver'): PsvDuty
    {
        if ($duty->isRunning()) {
            $duty->forceFill(['ended_at' => now(), 'ended_reason' => $reason, 'off_route_since' => null])->save();
            $duty->alerts()->whereNull('ended_at')->update(['ended_at' => now()]);
        }

        return $duty;
    }

    /** Vans whose phone went quiet are taken off duty (run every minute). @return int how many */
    public function endQuiet(): int
    {
        $cut = now()->subMinutes(max(1, (int) Features::number('psv.van_quiet_minutes')));
        $quiet = PsvDuty::query()->running()->where(fn ($q) => $q->where('located_at', '<', $cut)->orWhere(fn ($w) => $w->whereNull('located_at')->where('started_at', '<', $cut)))->get();
        $quiet->each(fn (PsvDuty $d) => $this->end($d, 'quiet'));

        return $quiet->count();
    }

    // ---------------------------------------------------------------- where the van is

    /**
     * Positions from the phone, oldest first: [{lat, lng, t (unix seconds), speed (m/s)?, heading?, accuracy (m)?}].
     * Moves the van, works out which way it is going along its route, and raises or clears alerts.
     */
    public function ping(PsvDuty $duty, array $points): PsvDuty
    {
        abort_unless($duty->isRunning(), 409, 'You are off duty.');
        usort($points, fn ($a, $b) => ($a['t'] ?? 0) <=> ($b['t'] ?? 0));
        $routes = $duty->van->routes();
        foreach ($points as $p) {
            $at = Carbon::createFromTimestamp((int) ($p['t'] ?? time()));
            if ($at->isAfter(now()->addMinutes(2)) || ($duty->located_at && $at->lessThanOrEqualTo($duty->located_at))) {
                continue; // a clock that is wrong, or a point already seen
            }
            $this->move($duty, $routes, (float) $p['lat'], (float) $p['lng'], $at,
                isset($p['speed']) && $p['speed'] >= 0 ? (float) $p['speed'] * 3.6 : null,
                isset($p['heading']) && $p['heading'] >= 0 ? (int) round($p['heading']) % 360 : null,
                isset($p['accuracy']) ? (float) $p['accuracy'] : null);
        }
        $duty->save();

        return $duty;
    }

    private function move(PsvDuty $duty, Collection $routes, float $lat, float $lng, Carbon $at, ?float $speed, ?int $heading, ?float $accuracy): void
    {
        $hadFix = $duty->lat !== null && $duty->located_at !== null;
        $step = $hadFix ? G::dist($duty->lat, $duty->lng, $lat, $lng) : 0.0;
        $dt = $hadFix ? $duty->located_at->diffInSeconds($at, true) : 0;
        // The phone's own speed when it gives one; otherwise from the distance covered since the last fix.
        if ($speed === null && $hadFix && $dt >= 2 && $dt <= 120) {
            $speed = $step / $dt * 3.6;
        }
        $speed = $speed === null ? null : min(250.0, round($speed, 1));

        [$route, $offset, $offLine] = $this->place($duty, $routes, $lat, $lng, $hadFix ? [$duty->lat, $duty->lng] : null);

        $duty->forceFill([
            'psv_route_id' => $route?->id, 'offset_m' => $offset === null ? null : (int) round($offset), 'off_line_m' => $offLine === null ? null : (int) round($offLine),
            'lat' => $lat, 'lng' => $lng, 'speed_kmh' => $speed, 'heading' => $heading ?? $duty->heading, 'located_at' => $at,
            'distance_m' => $duty->distance_m + ($hadFix && $dt <= 300 && $step < 5000 ? (int) round($step) : 0),
            'max_speed_kmh' => max((float) $duty->max_speed_kmh, (float) ($speed ?? 0)),
        ]);

        $trusted = $accuracy === null || $accuracy <= self::ALERT_ACCURACY_M;
        $alerting = false;
        $limit = Features::number('psv.speed_limit_kmh');
        if ($limit > 0 && $speed !== null) {
            $alerting = $this->alert($duty, PsvAlert::SPEEDING, $trusted && $speed > $limit, $speed, $limit, $speed <= $limit, $at) || $alerting;
        }
        $far = Features::number('psv.off_route_m');
        if ($far > 0 && $offLine !== null) {
            $off = $offLine > $far;
            if ($off && $trusted) {
                $duty->off_route_since ??= $at;
            } elseif (! $off) {
                $duty->off_route_since = null;
            }
            $long = $duty->off_route_since !== null && $duty->off_route_since->diffInSeconds($at, true) >= Features::number('psv.off_route_seconds');
            $alerting = $this->alert($duty, PsvAlert::OFF_ROUTE, $off && $long, $offLine, $far, ! $off, $at) || $alerting;
            // Off the route but not yet long enough for an alert: keep every point, so the alert shows where it left.
            $alerting = $alerting || $duty->off_route_since !== null;
        }

        // The trail: a point every few seconds, and every point while something is wrong.
        if ($duty->trail_at === null || $alerting || $duty->trail_at->diffInSeconds($at, true) >= self::TRAIL_EVERY_S) {
            DB::table('psv_duty_points')->insert(['psv_duty_id' => $duty->id, 'lat' => $lat, 'lng' => $lng, 'speed_kmh' => $speed, 'recorded_at' => $at]);
            $duty->trail_at = $at;
        }
    }

    // ---------------------------------------------------------------- trails (reviewing where a van went)

    /**
     * Where a van went on a duty, oldest first: [[lat, lng, unix time, km/h or null], …]. Optionally one stretch of it.
     *
     * @return array<int, array{0: float, 1: float, 2: int, 3: ?float}>
     */
    public function trail(PsvDuty $duty, ?Carbon $from = null, ?Carbon $to = null): array
    {
        return DB::table('psv_duty_points')->where('psv_duty_id', $duty->id)
            ->when($from, fn ($q) => $q->where('recorded_at', '>=', $from))->when($to, fn ($q) => $q->where('recorded_at', '<=', $to))
            ->orderBy('recorded_at')->orderBy('id')->limit(20000)->get(['lat', 'lng', 'speed_kmh', 'recorded_at'])
            ->map(fn ($p) => [(float) $p->lat, (float) $p->lng, Carbon::parse($p->recorded_at, 'UTC')->timestamp, $p->speed_kmh === null ? null : (float) $p->speed_kmh])->all();
    }

    /** An alert's stretch of trail: from a little before it to a little after (its own copy once the trail is gone). */
    public function alertTrail(PsvAlert $alert): array
    {
        if ($alert->track !== null) {
            return $alert->track;
        }

        return $this->trail($alert->duty, $alert->started_at->copy()->subSeconds(self::ALERT_MARGIN_S), ($alert->ended_at ?? now())->copy()->addSeconds(self::ALERT_MARGIN_S));
    }

    /**
     * Deletes trails older than the days set in App features. Each alert first keeps its own stretch, so it can
     * still be reviewed. Run daily. @return int points deleted
     */
    public function pruneTrails(): int
    {
        $cut = now()->subDays(max(1, (int) Features::number('psv.trail_days')));
        PsvAlert::query()->whereNull('track')->where('started_at', '<', $cut)->with('duty')->chunkById(200, function ($alerts) {
            foreach ($alerts as $alert) {
                $alert->forceFill(['track' => $alert->duty ? $this->alertTrail($alert) : []])->save();
            }
        });
        $deleted = 0;
        do {
            $ids = DB::table('psv_duty_points')->where('recorded_at', '<', $cut)->limit(5000)->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : DB::table('psv_duty_points')->whereIn('id', $ids)->delete();
        } while ($ids->count() === 5000);

        return $deleted;
    }

    /**
     * Which direction of its route the van is on, how far along, and how far from the line.
     * A van keeps its direction while it moves forward along it; it changes when it is clearly going the other way.
     *
     * @return array{0: ?PsvRoute, 1: ?float, 2: ?float}
     */
    private function place(PsvDuty $duty, Collection $routes, float $lat, float $lng, ?array $before): array
    {
        $best = null;
        foreach ($routes as $r) {
            $g = $this->geo[$r->id] ??= ['path' => $path = G::clean($r->path), 'cum' => G::cumulative($path)];
            $now = G::project($g['path'], $g['cum'], $lat, $lng);
            if ($now === null) {
                continue;
            }
            $was = $before ? G::project($g['path'], $g['cum'], $before[0], $before[1]) : null;
            $forward = $was ? $now['offset'] - $was['offset'] : 0.0;
            $current = $duty->psv_route_id === $r->id;
            // Nearest line first; among lines about as near, the one the van is moving forward along, then the one it was on.
            $score = $now['distance'] - max(-self::TURN_BACK_M, min(self::TURN_BACK_M, $forward)) - ($current ? 30.0 : 0.0);
            if ($best === null || $score < $best[3]) {
                $best = [$r, $now['offset'], $now['distance'], $score];
            }
        }

        return $best ? [$best[0], $best[1], $best[2]] : [null, null, null];
    }

    /** Opens, updates or closes an alert of one kind for the duty. @return bool is one open after this point? */
    private function alert(PsvDuty $duty, string $type, bool $raise, float $value, float $threshold, bool $clear, Carbon $at): bool
    {
        $open = PsvAlert::query()->where('psv_duty_id', $duty->id)->where('type', $type)->whereNull('ended_at')->first();
        if ($open) {
            if ($clear) {
                $open->forceFill(['ended_at' => $at])->save();
            } elseif ($value > $open->peak) {
                $open->forceFill(['peak' => round($value, 1)])->save();
            }

            return true; // the point that clears it belongs to the alert's stretch too
        }
        if (! $raise) {
            return false;
        }
        $alert = PsvAlert::query()->create([
            'psv_van_id' => $duty->psv_van_id, 'psv_duty_id' => $duty->id, 'fleet_id' => $duty->fleet_id, 'driver_id' => $duty->driver_id,
            'type' => $type, 'peak' => round($value, 1), 'threshold' => $threshold, 'lat' => $duty->lat, 'lng' => $duty->lng, 'started_at' => $at,
        ]);
        // Tell the fleet's owner and managers (they get it on their phone if they use a Ride Coop app).
        $van = $duty->van;
        $title = $type === PsvAlert::SPEEDING ? "{$van->title()} is speeding" : "{$van->title()} has left its route";
        foreach ($duty->fleet->users()->pluck('users.id') as $userId) {
            $this->push->notify($userId, new PushMessage($title, $alert->summary().' · '.($duty->driver?->name ?? 'driver'), ['type' => 'psv_alert']));
        }

        return true;
    }

    // ---------------------------------------------------------------- what riders see

    /** Vans on the road whose position is fresh. Narrow by route number, by fleet, or to those near a point. */
    public function live(?string $operator = null, ?string $number = null, ?Fleet $fleet = null, ?array $near = null, ?float $withinM = null, bool $fresh = true): array
    {
        $q = PsvDuty::query()->running()->whereNotNull('lat')->with(['van', 'route', 'driver']);
        if ($fresh) {
            $q->where('located_at', '>=', now()->subSeconds((int) Features::number('psv.van_fresh_seconds')));
        }
        if ($fleet) {
            $q->where('fleet_id', $fleet->id);
        }
        if ($number !== null) {
            $q->whereHas('van', fn ($v) => $v->where('number', $number)->when($operator, fn ($w) => $w->where('operator', $operator)));
        }
        $rows = [];
        foreach ($q->orderBy('id')->limit(500)->get() as $d) {
            $away = $near ? G::dist($near[0], $near[1], $d->lat, $d->lng) : null;
            if ($withinM !== null && $away !== null && $away > $withinM) {
                continue;
            }
            $rows[] = self::row($d) + ($away !== null ? ['away_m' => (int) round($away)] : []);
        }
        if ($near) {
            usort($rows, fn ($a, $b) => $a['away_m'] <=> $b['away_m']);
        }

        return $rows;
    }

    /**
     * Every van of a fleet for the portal's live map, in the shape of its cars: who is out in it and where.
     *
     * @return array<int, array<string, mixed>>
     */
    public function fleetLive(Fleet $fleet): array
    {
        $out = [];
        foreach ($fleet->vans()->with(['duty.driver', 'duty.route'])->orderBy('plate')->get() as $v) {
            $d = $v->duty;
            $out[] = ['id' => 'van-'.$v->id, 'plate' => $v->plate, 'car' => $v->line(), 'driver' => $d?->driver?->name, 'phone' => $d?->driver?->phone,
                'state' => $d ? 'idle' : 'offline', 'lat' => $d?->lat, 'lng' => $d?->lng, 'heading' => $d?->heading,
                'note' => $d ? trim(($d->driver?->name ?? 'On duty').' · '.($d->route?->direction ?? 'on duty').($d->speed_kmh !== null ? ' · '.round($d->speed_kmh).' km/h' : '')) : 'Not on the road'];
        }

        return $out;
    }

    /** Every van on duty, with its driver, for the admin live map. */
    public function adminLive(): array
    {
        return PsvDuty::query()->running()->whereNotNull('lat')->with(['van.fleet', 'route', 'driver'])->limit(500)->get()
            ->map(fn (PsvDuty $d) => self::row($d) + ['driver' => $d->driver?->name, 'phone' => $d->driver?->phone, 'fleet' => $d->van->fleet?->name])->all();
    }

    /** One van as the rider app sees it (no driver details). */
    public static function row(PsvDuty $d): array
    {
        $v = $d->van;

        return [
            'id' => $v->public_id, 'plate' => $v->plate, 'label' => $v->label, 'operator' => $v->operator, 'number' => $v->number, 'line' => $v->line(),
            'route' => $d->route?->public_id, 'direction' => $d->route?->direction,
            'lat' => $d->lat, 'lng' => $d->lng, 'heading' => $d->heading, 'speed_kmh' => $d->speed_kmh, 'offset_m' => $d->offset_m,
            'age_s' => (int) max(0, $d->located_at?->diffInSeconds(now(), true) ?? 0),
            'rating' => $v->rating_count ? round((float) $v->rating_avg, 1) : null, 'rating_count' => $v->rating_count,
        ];
    }

    /**
     * The next van coming to a point of a route: the nearest live van on that direction that has not passed it yet.
     *
     * @return array{van: array, away_m: int, eta_s: int}|null
     */
    public function nextAt(PsvRoute $route, float $offset): ?array
    {
        $d = PsvDuty::query()->running()->where('psv_route_id', $route->id)->whereNotNull('offset_m')->where('offset_m', '<=', (int) $offset)
            ->where('located_at', '>=', now()->subSeconds((int) Features::number('psv.van_fresh_seconds')))
            ->with(['van', 'route'])->orderByDesc('offset_m')->first();
        if (! $d) {
            return null;
        }
        $away = max(0.0, $offset - $d->offset_m);
        $kmh = max(5.0, (float) ($route->speed_kmh ?: Features::number('psv.speed_kmh')));

        return ['van' => self::row($d), 'away_m' => (int) round($away), 'eta_s' => (int) round($away / ($kmh / 3.6))];
    }

    // ---------------------------------------------------------------- ratings

    /** A rider near a van that is on the road rates it. Once per van per day. */
    public function rate(User $rater, PsvVan $van, int $score, ?string $comment, float $lat, float $lng): PsvVanRating
    {
        $duty = PsvDuty::query()->running()->where('psv_van_id', $van->id)->whereNotNull('lat')
            ->where('located_at', '>=', now()->subSeconds((int) Features::number('psv.van_fresh_seconds')))->latest('id')->first();
        if (! $duty) {
            throw ValidationException::withMessages(['van' => 'This van is not on the road right now.']);
        }
        $within = Features::number('psv.rate_within_m');
        if ($within > 0 && G::dist($lat, $lng, $duty->lat, $duty->lng) > $within) {
            throw ValidationException::withMessages(['van' => 'You need to be at or in the van to rate it.']);
        }
        $today = now()->timezone('America/Barbados')->toDateString();
        if (PsvVanRating::query()->where('psv_van_id', $van->id)->where('rater_id', $rater->id)->whereDate('rated_on', $today)->exists()) {
            throw ValidationException::withMessages(['van' => 'You have already rated this van today.']);
        }

        return DB::transaction(function () use ($rater, $van, $duty, $score, $comment, $today) {
            $rating = PsvVanRating::query()->create([
                'psv_van_id' => $van->id, 'psv_duty_id' => $duty->id, 'driver_id' => $duty->driver_id, 'rater_id' => $rater->id,
                'score' => $score, 'comment' => filled($comment) ? trim($comment) : null, 'rated_on' => $today,
            ]);
            $agg = PsvVanRating::query()->where('psv_van_id', $van->id)->selectRaw('AVG(score) as a, COUNT(*) as c')->first();
            $van->forceFill(['rating_avg' => round((float) $agg->a, 2), 'rating_count' => (int) $agg->c])->save();

            return $rating;
        });
    }
}
