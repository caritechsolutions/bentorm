<?php

namespace App\Services\Psv;

use App\Models\PsvRoute;
use App\Support\Features;
use App\Support\PsvGeometry as G;
use Illuminate\Support\Collection;

/**
 * "How do I get there by bus or van?" — from published route lines only, so it works before any vehicle is tracked.
 *
 * A suggestion is: walk to the route, ride, (walk to a second route, ride,) walk to the destination. Riders board
 * at a stop, or — on routes that can be flagged down — at the nearest point of the line.
 *
 * Times are estimates: walking at 4.5 km/h over 1.25 × the straight-line distance, riding at the route's average
 * speed, waiting half the route's frequency (or a set default when the frequency isn't known).
 *
 * A route with a timetable (Transport Board buses) is timed from it instead: the wait is until the next departure
 * reaches the boarding stop, and the ride is the scheduled time between the two stops.
 */
class PsvPlanner
{
    private const WALK_FACTOR = 1.25;      // roads aren't straight
    private const WALK_MS = 1.25;          // 4.5 km/h
    private const MIN_RIDE_M = 300;        // shorter than this isn't worth boarding
    private const SAMPLE_M = 150;          // spacing of the points tried for changing routes
    private const TRANSFER_PENALTY_MIN = 5; // a change is less convenient than its minutes suggest
    private const MAX_OPTIONS = 4;
    private const MAX_TRANSFERS_TRIED = 12; // pairs of routes worked out in full
    private const MAX_WAIT_S = 7200;       // a scheduled bus further off than this isn't offered as "running"

    private float $walkMax;

    private float $transferMax;

    private float $defaultSpeed;

    private float $defaultWait;

    /** @var array<int, array{path: array, cum: array, len: float}> */
    private array $geo = [];

    private \DateTimeInterface $when;

    /** @var array{routes: array, grid: array} */
    private array $index = ['routes' => [], 'grid' => []];

    /** @var array<int, list<array{0: float, 1: float}>> stops with a scheduled time, in travel order */
    private array $timed = [];

    /** @var array<int, bool> */
    private array $scheduled = [];

    /** @var array<int, array{now: float, list: list<int>}> */
    private array $departures = [];

    /** Milliseconds spent in each part of the last lookup (for diagnostics). */
    public array $timings = [];

    /**
     * @return array{options: list<array>, walk: ?array, routes_available: int}
     */
    public function plan(float $fromLat, float $fromLng, float $toLat, float $toLng, ?\DateTimeInterface $when = null): array
    {
        $this->walkMax = Features::number('psv.walk_max_m');
        $this->transferMax = Features::number('psv.transfer_walk_max_m');
        $this->defaultSpeed = max(5.0, Features::number('psv.speed_kmh'));
        $this->defaultWait = Features::number('psv.wait_minutes');
        $when ??= now();
        $this->when = $when;
        $this->geo = [];
        $this->timed = [];
        $this->scheduled = [];
        $this->departures = [];
        $this->timings = [];
        $mark = microtime(true);
        $lap = function (string $part) use (&$mark) {
            $this->timings[$part] = (int) round((microtime(true) - $mark) * 1000);
            $mark = microtime(true);
        };

        // Only the routes that come near the two ends are read: the index says which they are.
        $this->index = PsvIndex::get();
        $lap('index');
        $nearFrom = PsvIndex::routesNear($this->index, $fromLat, $fromLng, $this->walkMax / self::WALK_FACTOR);
        $nearTo = PsvIndex::routesNear($this->index, $toLat, $toLng, $this->walkMax / self::WALK_FACTOR);
        $routes = ($ids = array_keys($nearFrom + $nearTo)) === [] ? collect()
            : PsvRoute::query()->published()->with(['stops', 'serviceArea'])->whereIn('id', $ids)->get()->filter(fn (PsvRoute $r) => count($r->path ?? []) >= 2)->values();
        foreach ($routes as $r) {
            $path = $r->path;
            $cum = G::cumulative($path);
            $this->geo[$r->id] = ['path' => $path, 'cum' => $cum, 'len' => (float) end($cum)];
        }
        $lap('load');

        $direct = G::dist($fromLat, $fromLng, $toLat, $toLng);
        $walk = $direct * self::WALK_FACTOR <= 1500 ? ['distance_m' => $this->walkM($direct), 'minutes' => $this->walkMin($direct)] : null;

        // Routes the rider can reach on foot, and routes that pass the destination.
        $boardable = $routes->filter(fn (PsvRoute $r) => isset($nearFrom[$r->id]) && $this->near($r, $fromLat, $fromLng, $this->walkMax))->values();
        $alightable = $routes->filter(fn (PsvRoute $r) => isset($nearTo[$r->id]) && $this->near($r, $toLat, $toLng, $this->walkMax))->values();

        $lap('near');
        $options = [];
        $served = []; // routes that make the whole trip themselves, and are running
        foreach ($boardable as $r) {
            if ($o = $this->direct($r, $fromLat, $fromLng, $toLat, $toLng)) {
                $options[] = $o;
                if (($o['legs'][1]['_running'] ?? true) !== false) {
                    $served[$r->id] = true;
                }
            }
        }
        $lap('direct');
        // A change is not looked for from, or onto, a route that already makes the trip.
        $changeFrom = $boardable->reject(fn (PsvRoute $r) => isset($served[$r->id]))->values();
        $changeOnto = $alightable->reject(fn (PsvRoute $r) => isset($served[$r->id]))->values();
        foreach ($this->transfers($changeFrom, $changeOnto, $fromLat, $fromLng, $toLat, $toLng) as $o) {
            $options[] = $o;
        }
        $lap('changes');

        $options = collect($options)->map(fn (array $o) => $this->finish($o, $when))
            // Running routes first; then quickest, counting a change as a little extra.
            ->sortBy(fn (array $o) => [$o['running'] ? 0 : 1, $o['minutes'] + $o['transfers'] * self::TRANSFER_PENALTY_MIN])
            ->values();

        // A change is only worth showing when it clearly beats staying on one route.
        $bestDirect = $options->where('transfers', 0)->where('running', true)->min('minutes');
        if ($bestDirect !== null) {
            $options = $options->reject(fn (array $o) => $o['transfers'] > 0 && $o['minutes'] + self::TRANSFER_PENALTY_MIN >= $bestDirect)->values();
        }

        $lap('finish');

        return [
            'options' => $options->take(self::MAX_OPTIONS)->values()->all(),
            'walk' => $walk,
            'routes_available' => count($this->index['routes']),
        ];
    }

    // ---------------------------------------------------------------- building options

    private function direct(PsvRoute $r, float $fLat, float $fLng, float $tLat, float $tLng): ?array
    {
        $best = null;
        foreach ($this->access($r, $fLat, $fLng, 0.0, null, $this->walkMax) as $board) {
            foreach ($this->access($r, $tLat, $tLng, $board['offset'] + self::MIN_RIDE_M, null, $this->walkMax) as $alight) {
                $wait = $this->wait($r, $board['offset'], $this->walkS($board['distance']));
                $seconds = $this->walkS($board['distance']) + $wait['s'] + $this->rideS($r, $board['offset'], $alight['offset']) + $this->walkS($alight['distance']);
                if ($best === null || $seconds < $best['seconds']) {
                    $best = ['seconds' => $seconds, 'legs' => [
                        $this->walkLeg([$fLat, $fLng], $board, 'to_route'),
                        $this->rideLeg($r, $board, $alight, $wait),
                        $this->walkLeg($alight, [$tLat, $tLng], 'to_destination'),
                    ]];
                }
            }
        }

        return $best;
    }

    /**
     * Journeys with one change. Every pair of routes is first weighed from the index alone — where the first route's
     * points come within a short walk of the second's — and only the most promising few are then worked out in full.
     *
     * @return list<array{seconds: float, legs: list<array>}>
     */
    private function transfers(Collection $boardable, Collection $alightable, float $fLat, float $fLng, float $tLat, float $tLng): array
    {
        // Where each route that passes the destination would be left, and how long from there.
        $ends = [];
        foreach ($alightable as $b) {
            if ($alight = $this->access($b, $tLat, $tLng, 0.0, null, $this->walkMax)[0] ?? null) {
                $ends[$b->id] = ['route' => $b, 'offset' => $alight['offset'], 'at' => $this->clock($b, $alight['offset']),
                    'after' => $this->walkS($alight['distance']), 'clocks' => [],
                    'usual' => $this->usualWait($b), 'now' => $this->scheduled($b) ? $this->departures($b)['now'] : null];
            }
        }
        if ($ends === []) {
            return [];
        }
        $reach = $this->transferMax / self::WALK_FACTOR; // straight-line metres
        $span = (int) ceil($reach / (PsvIndex::CELL * 111320 * 0.97));
        $grid = $this->index['grid'];
        $best = [];
        foreach ($boardable as $a) {
            [$operator, $number, $points] = $this->index['routes'][$a->id] ?? [null, null, []];
            foreach ($this->access($a, $fLat, $fLng, 0.0, null, $this->walkMax) as $board) {
                $wait = $this->wait($a, $board['offset'], $this->walkS($board['distance']));
                // A route that isn't running now is weighed as a day away, so running ones are worked out first.
                $start = $this->walkS($board['distance']) + $wait['s'] + ($wait['running'] === false ? 86400 : 0) - $this->clock($a, $board['offset']);
                $last = count($points) - 1;
                foreach ($points as $n => $p) {
                    // On a route that can be left anywhere, every second point is enough to find the routes it meets.
                    if ($p[0] < $board['offset'] + self::MIN_RIDE_M || ($p[3] === null && $n % 2 === 1 && $n !== $last)) {
                        continue;
                    }
                    $soFar = null;
                    $la = (int) floor($p[1] / PsvIndex::CELL);
                    $ln = (int) floor($p[2] / PsvIndex::CELL);
                    for ($i = -$span; $i <= $span; $i++) {
                        for ($j = -$span; $j <= $span; $j++) {
                            $cell = $grid[($la + $i).':'.($ln + $j)] ?? null;
                            if ($cell === null) {
                                continue;
                            }
                            foreach (array_intersect_key($cell, $ends) as $bid => $at) {
                                $other = $this->index['routes'][$bid];
                                // Not onto the same route, or its other direction.
                                if ($bid === $a->id || ($other[0] === $operator && $other[1] === $number)) {
                                    continue;
                                }
                                $end = $ends[$bid];
                                $clocks = &$ends[$bid]['clocks'];
                                foreach ($at as $k) {
                                    $q = $other[2][$k];
                                    if ($q[0] + self::MIN_RIDE_M > $end['offset']) {
                                        continue;
                                    }
                                    $d = G::dist($p[1], $p[2], $q[1], $q[2]);
                                    if ($d > $reach) {
                                        continue;
                                    }
                                    $soFar ??= $start + $this->clock($a, $p[0]);
                                    $lead = $clocks[$k] ??= $this->clock($end['route'], $q[0]);
                                    $there = $soFar + $this->walkS($d);
                                    $hold = $end['usual'];
                                    if ($end['now'] !== null) {
                                        // Timetabled: the wait for the next departure to reach this point.
                                        $due = $this->nextDeparture($end['route'], $end['now'] + $there - $lead);
                                        $hold = $due === null ? 86400 : $due + $lead - $end['now'] - $there;
                                        $hold = $hold > self::MAX_WAIT_S ? 86400 : $hold;
                                    }
                                    $seconds = $there + $hold + $end['at'] - $lead + $end['after'];
                                    $key = $a->id.':'.$bid;
                                    if (! isset($best[$key]) || $seconds < $best[$key][0]) {
                                        $best[$key] = [$seconds, $a, $end['route'], $board, $n];
                                    }
                                }
                                unset($clocks);
                            }
                        }
                    }
                }
            }
        }
        usort($best, fn ($x, $y) => $x[0] <=> $y[0]);

        $out = [];
        foreach (array_slice($best, 0, self::MAX_TRANSFERS_TRIED) as [, $a, $b, $board, $n]) {
            $points = $this->index['routes'][$a->id][2];
            $chosen = null;
            // The point found, and the ones either side of it (every second point was skipped above).
            foreach ([$n, $n - 1, $n + 1] as $m) {
                $p = $points[$m] ?? null;
                if ($p === null || $p[0] < $board['offset'] + self::MIN_RIDE_M) {
                    continue;
                }
                $off = ['offset' => (float) $p[0], 'lat' => $p[1], 'lng' => $p[2], 'distance' => 0.0, 'name' => $p[3] ?? $this->stopNear($a, $p[0])];
                $join = $this->access($b, $off['lat'], $off['lng'], 0.0, null, $this->transferMax)[0] ?? null;
                $alight = $join ? ($this->access($b, $tLat, $tLng, $join['offset'] + self::MIN_RIDE_M, null, $this->walkMax)[0] ?? null) : null;
                if (! $alight) {
                    continue;
                }
                $waitA = $this->wait($a, $board['offset'], $this->walkS($board['distance']));
                $atChange = $this->walkS($board['distance']) + $waitA['s'] + $this->rideS($a, $board['offset'], $off['offset']) + $this->walkS($join['distance']);
                $waitB = $this->wait($b, $join['offset'], $atChange);
                $seconds = $atChange + $waitB['s'] + $this->rideS($b, $join['offset'], $alight['offset']) + $this->walkS($alight['distance']);
                $rank = $seconds + ($waitA['running'] === false || $waitB['running'] === false ? 86400 : 0);
                if ($chosen === null || $rank < $chosen[0]) {
                    $chosen = [$rank, $seconds, $off, $join, $alight, $waitA, $waitB];
                }
            }
            if ($chosen === null) {
                continue;
            }
            [, $seconds, $off, $join, $alight, $waitA, $waitB] = $chosen;
            $out[] = ['seconds' => $seconds, 'legs' => [
                $this->walkLeg([$fLat, $fLng], $board, 'to_route'),
                $this->rideLeg($a, $board, $off, $waitA),
                $this->walkLeg($off, $join, 'change'),
                $this->rideLeg($b, $join, $alight, $waitB),
                $this->walkLeg($alight, [$tLat, $tLng], 'to_destination'),
            ]];
        }

        return $out;
    }

    /**
     * Where a rider at (lat, lng) can get on or off the route between two offsets, nearest first, within $maxWalk
     * metres (straight line × the walking factor).
     *
     * @return list<array{offset: float, lat: float, lng: float, distance: float, name: ?string}>
     */
    private function access(PsvRoute $r, float $lat, float $lng, float $from, ?float $to, float $maxWalk): array
    {
        $g = $this->geo[$r->id];
        $to ??= $g['len'];
        if ($from > $to) {
            return [];
        }
        $out = [];
        if ($r->hail_anywhere) {
            $p = G::project($g['path'], $g['cum'], $lat, $lng, $from, $to);
            if ($p && $p['distance'] * self::WALK_FACTOR <= $maxWalk) {
                $out[] = $p + ['name' => $this->stopNear($r, $p['offset'])];
            }
        }
        // Named stops: the only way on for routes that can't be flagged down; for the others, a stop that is about
        // as close as the nearest point of the line is the better place to wait.
        foreach ($r->stops as $s) {
            // Stop offsets are whole metres; allow for the rounding at the ends of the stretch.
            if ($s->offset_m < $from - 1 || $s->offset_m > $to + 1) {
                continue;
            }
            $d = G::dist($lat, $lng, $s->lat, $s->lng);
            if ($d * self::WALK_FACTOR <= $maxWalk) {
                $out[] = ['offset' => (float) $s->offset_m, 'lat' => $s->lat, 'lng' => $s->lng, 'distance' => $d, 'name' => $s->name];
            }
        }
        usort($out, fn ($x, $y) => $x['distance'] <=> $y['distance']);
        if ($r->hail_anywhere && count($out) > 1 && $out[0]['name'] === null) {
            // Prefer a named stop within 60 m of the nearest point of the line.
            foreach ($out as $i => $c) {
                if ($i > 0 && $c['name'] !== null && $c['distance'] - $out[0]['distance'] <= 60) {
                    [$out[0], $out[$i]] = [$out[$i], $out[0]];
                    break;
                }
            }
        }

        return array_slice($out, 0, $r->hail_anywhere ? 1 : 2);
    }

    private function stopNear(PsvRoute $r, float $offset): ?string
    {
        $s = $r->stops->sortBy(fn ($s) => abs($s->offset_m - $offset))->first();

        return $s && abs($s->offset_m - $offset) <= 120 ? $s->name : null;
    }

    // ---------------------------------------------------------------- legs

    private function walkLeg(array $from, array $to, string $purpose): array
    {
        [$aLat, $aLng] = isset($from['lat']) ? [$from['lat'], $from['lng']] : $from;
        [$bLat, $bLng] = isset($to['lat']) ? [$to['lat'], $to['lng']] : $to;
        $d = G::dist($aLat, $aLng, $bLat, $bLng);

        return [
            'type' => 'walk',
            'purpose' => $purpose, // to_route | change | to_destination
            'distance_m' => $this->walkM($d),
            'minutes' => $this->walkMin($d),
            'from' => ['lat' => $aLat, 'lng' => $aLng],
            'to' => ['lat' => $bLat, 'lng' => $bLng, 'name' => $to['name'] ?? null],
            'path' => [[$aLat, $aLng], [$bLat, $bLng]],
            '_seconds' => $this->walkS($d),
        ];
    }

    private function rideLeg(PsvRoute $r, array $board, array $alight, array $wait): array
    {
        $g = $this->geo[$r->id];
        $distance = $alight['offset'] - $board['offset'];
        $ride = $this->rideS($r, $board['offset'], $alight['offset']);

        return [
            'type' => 'ride',
            'route' => self::routeSummary($r),
            'board' => ['lat' => $board['lat'], 'lng' => $board['lng'], 'name' => $board['name']],
            'alight' => ['lat' => $alight['lat'], 'lng' => $alight['lng'], 'name' => $alight['name']],
            // How far along the route the rider boards — live vans are measured against it.
            'board_offset_m' => (int) round($board['offset']),
            'distance_m' => (int) round($distance),
            'minutes' => (int) max(1, round($ride / 60)),
            'wait_minutes' => (int) round($wait['s'] / 60),
            // From the timetable, when the route has one: when the vehicle is due at the boarding stop ("07:32").
            'departs_at' => $wait['at'],
            'stops' => $r->stops->filter(fn ($s) => $s->offset_m > $board['offset'] && $s->offset_m < $alight['offset'])->count(),
            'path' => G::slice($g['path'], $g['cum'], $board['offset'], $alight['offset']),
            '_route' => $r,
            '_running' => $wait['running'],
            '_seconds' => $wait['s'] + $ride,
        ];
    }

    private function finish(array $o, \DateTimeInterface $when): array
    {
        $rides = array_values(array_filter($o['legs'], fn ($l) => $l['type'] === 'ride'));
        $routes = array_map(fn ($l) => $l['_route'], $rides);
        $running = true;
        foreach ($rides as $l) {
            // A timetabled route runs when a departure is due soon; the others by their hours of service.
            $running = $running && ($l['_running'] ?? $l['_route']->runsAt($this->local($l['_route'], $when)));
        }
        $legs = array_map(function (array $l) {
            unset($l['_route'], $l['_seconds'], $l['_running']);

            return $l;
        }, $o['legs']);

        return [
            'id' => implode('+', array_map(fn ($r) => $r->public_id, $routes)),
            'summary' => implode(' → ', array_map(fn ($r) => $r->number, $routes)),
            'minutes' => (int) max(1, round($o['seconds'] / 60)),
            'walk_m' => array_sum(array_map(fn ($l) => $l['type'] === 'walk' ? $l['distance_m'] : 0, $legs)),
            'fare' => round(array_sum(array_map(fn ($r) => (float) $r->fare, $routes)), 2),
            'currency' => $routes[0]->currency,
            'transfers' => count($rides) - 1,
            'running' => $running,
            'legs' => $legs,
        ];
    }

    /** What the apps need to show a route in a list or on a leg. */
    public static function routeSummary(PsvRoute $r): array
    {
        return [
            'id' => $r->public_id,
            'operator' => $r->operator,
            'operator_label' => $r->operatorLabel(),
            'number' => $r->number,
            'name' => $r->name,
            'direction' => $r->direction,
            'color' => $r->displayColor(),
            'fare' => (float) $r->fare,
            'currency' => $r->currency,
            'hail_anywhere' => $r->hail_anywhere,
            'headway_minutes' => $r->headway_minutes,
            'scheduled' => $r->hasTimetable(),
            'hours' => $r->hoursLabel(),
            'length_m' => $r->length_m,
        ];
    }

    // ---------------------------------------------------------------- numbers

    private function near(PsvRoute $r, float $lat, float $lng, float $maxWalk): bool
    {
        $pad = $maxWalk / 111320 * 1.2;
        if ($lat < $r->min_lat - $pad || $lat > $r->max_lat + $pad || $lng < $r->min_lng - $pad || $lng > $r->max_lng + $pad) {
            return false;
        }

        return $this->access($r, $lat, $lng, 0.0, null, $maxWalk) !== [];
    }

    private function walkS(float $straightM): float
    {
        return $straightM * self::WALK_FACTOR / self::WALK_MS;
    }

    private function walkM(float $straightM): int
    {
        return (int) (round($straightM * self::WALK_FACTOR / 10) * 10);
    }

    private function walkMin(float $straightM): int
    {
        return (int) max(1, round($this->walkS($straightM) / 60));
    }

    private function local(PsvRoute $r, \DateTimeInterface $when): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::instance(\DateTime::createFromInterface($when))->setTimezone($r->serviceArea?->timezone ?: 'America/Barbados');
    }

    private function bySpeed(PsvRoute $r, float $metres): float
    {
        return $metres / (max(5.0, $r->speed_kmh ?: $this->defaultSpeed) / 3.6);
    }

    private function scheduled(PsvRoute $r): bool
    {
        return $this->scheduled[$r->id] ??= $r->hasTimetable();
    }

    /** Seconds after leaving the first stop that a scheduled vehicle is at this point of the line; null when the stops aren't timed. */
    private function timeAt(PsvRoute $r, float $offset): ?float
    {
        // [[metres along, seconds], …] in travel order
        $timed = $this->timed[$r->id] ??= $r->stops->filter(fn ($s) => $s->time_s !== null)->sortBy('offset_m')
            ->map(fn ($s) => [(float) $s->offset_m, (float) $s->time_s])->values()->all();
        $n = count($timed);
        if ($n < 2) {
            return null;
        }
        if ($offset <= $timed[0][0]) {
            return $timed[0][1];
        }
        for ($i = 1; $i < $n; $i++) {
            if ($offset <= $timed[$i][0]) {
                [$o0, $t0] = $timed[$i - 1];
                [$o1, $t1] = $timed[$i];

                return $t0 + ($t1 - $t0) * ($offset - $o0) / max(1.0, $o1 - $o0);
            }
        }

        return $timed[$n - 1][1];
    }

    private function rideS(PsvRoute $r, float $from, float $to): float
    {
        if ($this->scheduled($r) && ($a = $this->timeAt($r, $from)) !== null && ($b = $this->timeAt($r, $to)) !== null && $b > $a) {
            return $b - $a;
        }

        return $this->bySpeed($r, $to - $from);
    }

    /** Seconds from the start of the route to a point of it; the difference of two is the ride between them. */
    private function clock(PsvRoute $r, float $offset): float
    {
        return $this->scheduled($r) ? ($this->timeAt($r, $offset) ?? $this->bySpeed($r, $offset)) : $this->bySpeed($r, $offset);
    }

    private function usualWait(PsvRoute $r): float
    {
        return ($r->headway_minutes ? $r->headway_minutes / 2 : $this->defaultWait) * 60;
    }

    /**
     * The wait at a point of the route for a rider who gets there $elapsed seconds from now.
     *
     * @return array{s: float, at: ?string, running: ?bool}  running is null when the route has no timetable
     */
    private function wait(PsvRoute $r, float $offset, float $elapsed): array
    {
        $usual = $this->usualWait($r);
        if (! $this->scheduled($r)) {
            return ['s' => $usual, 'at' => null, 'running' => null];
        }
        $arrive = $this->departures($r)['now'] + $elapsed;
        $lead = $this->timeAt($r, $offset) ?? $this->bySpeed($r, $offset);
        $departure = $this->nextDeparture($r, $arrive - $lead);
        $best = $departure === null ? null : $departure + $lead;
        if ($best === null) {
            return ['s' => $usual, 'at' => null, 'running' => false];
        }
        $clock = sprintf('%02d:%02d', intdiv(((int) $best) % 86400, 3600), intdiv(((int) $best) % 3600, 60));
        $wait = $best - $arrive;

        // Too far off to be worth waiting for: shown as not running now, with when it next comes.
        return $wait > self::MAX_WAIT_S ? ['s' => $usual, 'at' => $clock, 'running' => false] : ['s' => $wait, 'at' => $clock, 'running' => true];
    }

    /**
     * The route's departures around now, in seconds from today's midnight (local time) and in order: yesterday's that
     * run past midnight, today's, and tomorrow's.
     *
     * @return array{now: float, list: list<int>}
     */
    private function departures(PsvRoute $r): array
    {
        if (isset($this->departures[$r->id])) {
            return $this->departures[$r->id];
        }
        $local = $this->local($r, $this->when);
        $day = $local->dayOfWeekIso;
        $timetable = $r->timetable ?? [];
        $list = [];
        foreach ([[$day === 1 ? 7 : $day - 1, -86400], [$day, 0], [$day === 7 ? 1 : $day + 1, 86400]] as [$d, $shift]) {
            foreach ($timetable[$d] ?? $timetable[(string) $d] ?? [] as $departure) {
                $list[] = (int) $departure + $shift;
            }
        }
        sort($list);

        return $this->departures[$r->id] = ['now' => (float) $local->secondsSinceMidnight(), 'list' => $list];
    }

    /** The first departure at or after $t (seconds from today's midnight), or null. */
    private function nextDeparture(PsvRoute $r, float $t): ?int
    {
        $list = $this->departures($r)['list'];
        $lo = 0;
        $hi = count($list);
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($list[$mid] < $t) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $list[$lo] ?? null;
    }
}
