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
 */
class PsvPlanner
{
    private const WALK_FACTOR = 1.25;      // roads aren't straight
    private const WALK_MS = 1.25;          // 4.5 km/h
    private const MIN_RIDE_M = 300;        // shorter than this isn't worth boarding
    private const SAMPLE_M = 150;          // spacing of the points tried for changing routes
    private const TRANSFER_PENALTY_MIN = 5; // a change is less convenient than its minutes suggest
    private const MAX_OPTIONS = 4;

    private float $walkMax;

    private float $transferMax;

    private float $defaultSpeed;

    private float $defaultWait;

    /** @var array<int, array{path: array, cum: array, len: float}> */
    private array $geo = [];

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
        $this->geo = [];

        $routes = PsvRoute::query()->published()->with('stops')->get()->filter(fn (PsvRoute $r) => count($r->path ?? []) >= 2)->values();
        foreach ($routes as $r) {
            $cum = G::cumulative($r->path);
            $this->geo[$r->id] = ['path' => $r->path, 'cum' => $cum, 'len' => (float) end($cum)];
        }

        $direct = G::dist($fromLat, $fromLng, $toLat, $toLng);
        $walk = $direct * self::WALK_FACTOR <= 1500 ? ['distance_m' => $this->walkM($direct), 'minutes' => $this->walkMin($direct)] : null;

        // Routes the rider can reach on foot, and routes that pass the destination.
        $boardable = $routes->filter(fn (PsvRoute $r) => $this->near($r, $fromLat, $fromLng, $this->walkMax))->values();
        $alightable = $routes->filter(fn (PsvRoute $r) => $this->near($r, $toLat, $toLng, $this->walkMax))->values();

        $options = [];
        foreach ($boardable as $r) {
            if ($o = $this->direct($r, $fromLat, $fromLng, $toLat, $toLng)) {
                $options[] = $o;
            }
        }
        foreach ($boardable as $a) {
            foreach ($alightable as $b) {
                if ($a->id !== $b->id && ($o = $this->viaTransfer($a, $b, $fromLat, $fromLng, $toLat, $toLng))) {
                    $options[] = $o;
                }
            }
        }

        $options = collect($options)->map(fn (array $o) => $this->finish($o, $when))
            // Running routes first; then quickest, counting a change as a little extra.
            ->sortBy(fn (array $o) => [$o['running'] ? 0 : 1, $o['minutes'] + $o['transfers'] * self::TRANSFER_PENALTY_MIN])
            ->values();

        // A change is only worth showing when it clearly beats staying on one route.
        $bestDirect = $options->where('transfers', 0)->where('running', true)->min('minutes');
        if ($bestDirect !== null) {
            $options = $options->reject(fn (array $o) => $o['transfers'] > 0 && $o['minutes'] + self::TRANSFER_PENALTY_MIN >= $bestDirect)->values();
        }

        return [
            'options' => $options->take(self::MAX_OPTIONS)->values()->all(),
            'walk' => $walk,
            'routes_available' => $routes->count(),
        ];
    }

    // ---------------------------------------------------------------- building options

    private function direct(PsvRoute $r, float $fLat, float $fLng, float $tLat, float $tLng): ?array
    {
        $best = null;
        foreach ($this->access($r, $fLat, $fLng, 0.0, null, $this->walkMax) as $board) {
            foreach ($this->access($r, $tLat, $tLng, $board['offset'] + self::MIN_RIDE_M, null, $this->walkMax) as $alight) {
                $seconds = $this->walkS($board['distance']) + $this->waitS($r) + $this->rideS($r, $alight['offset'] - $board['offset']) + $this->walkS($alight['distance']);
                if ($best === null || $seconds < $best['seconds']) {
                    $best = ['seconds' => $seconds, 'legs' => [
                        $this->walkLeg([$fLat, $fLng], $board, 'to_route'),
                        $this->rideLeg($r, $board, $alight),
                        $this->walkLeg($alight, [$tLat, $tLng], 'to_destination'),
                    ]];
                }
            }
        }

        return $best;
    }

    private function viaTransfer(PsvRoute $a, PsvRoute $b, float $fLat, float $fLng, float $tLat, float $tLng): ?array
    {
        if (! $this->boxesTouch($a, $b, $this->transferMax)) {
            return null;
        }
        $best = null;
        foreach ($this->access($a, $fLat, $fLng, 0.0, null, $this->walkMax) as $board) {
            // Places to get off A, in travel order after boarding.
            foreach ($this->leavePoints($a, $board['offset'] + self::MIN_RIDE_M) as $off) {
                // Where B can be joined from there.
                $join = $this->access($b, $off['lat'], $off['lng'], 0.0, null, $this->transferMax)[0] ?? null;
                if (! $join) {
                    continue;
                }
                $alight = $this->access($b, $tLat, $tLng, $join['offset'] + self::MIN_RIDE_M, null, $this->walkMax)[0] ?? null;
                if (! $alight) {
                    continue;
                }
                $seconds = $this->walkS($board['distance']) + $this->waitS($a) + $this->rideS($a, $off['offset'] - $board['offset'])
                    + $this->walkS($join['distance']) + $this->waitS($b) + $this->rideS($b, $alight['offset'] - $join['offset'])
                    + $this->walkS($alight['distance']);
                if ($best === null || $seconds < $best['seconds']) {
                    $best = ['seconds' => $seconds, 'legs' => [
                        $this->walkLeg([$fLat, $fLng], $board, 'to_route'),
                        $this->rideLeg($a, $board, $off),
                        $this->walkLeg($off, $join, 'change'),
                        $this->rideLeg($b, $join, $alight),
                        $this->walkLeg($alight, [$tLat, $tLng], 'to_destination'),
                    ]];
                }
            }
        }

        return $best;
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

    /** Points where a rider could leave the route, from $from to its end. */
    private function leavePoints(PsvRoute $r, float $from): array
    {
        $g = $this->geo[$r->id];
        if ($from >= $g['len']) {
            return [];
        }
        if (! $r->hail_anywhere) {
            return $r->stops->where('offset_m', '>=', $from)
                ->map(fn ($s) => ['offset' => (float) $s->offset_m, 'lat' => $s->lat, 'lng' => $s->lng, 'distance' => 0.0, 'name' => $s->name])->values()->all();
        }

        return array_map(fn (array $p) => ['offset' => $p[0], 'lat' => $p[1], 'lng' => $p[2], 'distance' => 0.0, 'name' => $this->stopNear($r, $p[0])],
            G::sample($g['path'], $g['cum'], self::SAMPLE_M, $from));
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

    private function rideLeg(PsvRoute $r, array $board, array $alight): array
    {
        $g = $this->geo[$r->id];
        $distance = $alight['offset'] - $board['offset'];

        return [
            'type' => 'ride',
            'route' => self::routeSummary($r),
            'board' => ['lat' => $board['lat'], 'lng' => $board['lng'], 'name' => $board['name']],
            'alight' => ['lat' => $alight['lat'], 'lng' => $alight['lng'], 'name' => $alight['name']],
            'distance_m' => (int) round($distance),
            'minutes' => (int) max(1, round($this->rideS($r, $distance) / 60)),
            'wait_minutes' => (int) round($this->waitS($r) / 60),
            'stops' => $r->stops->filter(fn ($s) => $s->offset_m > $board['offset'] && $s->offset_m < $alight['offset'])->count(),
            'path' => G::slice($g['path'], $g['cum'], $board['offset'], $alight['offset']),
            '_route' => $r,
            '_seconds' => $this->waitS($r) + $this->rideS($r, $distance),
        ];
    }

    private function finish(array $o, \DateTimeInterface $when): array
    {
        $rides = array_values(array_filter($o['legs'], fn ($l) => $l['type'] === 'ride'));
        $routes = array_map(fn ($l) => $l['_route'], $rides);
        $running = true;
        foreach ($routes as $r) {
            $tz = $r->serviceArea?->timezone ?: 'America/Barbados';
            $running = $running && $r->runsAt(\Illuminate\Support\Carbon::instance(\DateTime::createFromInterface($when))->setTimezone($tz));
        }
        $legs = array_map(function (array $l) {
            unset($l['_route'], $l['_seconds']);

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

    private function boxesTouch(PsvRoute $a, PsvRoute $b, float $gap): bool
    {
        $pad = $gap / 111320 * 1.2;

        return $a->min_lat - $pad <= $b->max_lat && $b->min_lat - $pad <= $a->max_lat
            && $a->min_lng - $pad <= $b->max_lng && $b->min_lng - $pad <= $a->max_lng;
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

    private function rideS(PsvRoute $r, float $metres): float
    {
        return $metres / (max(5.0, $r->speed_kmh ?: $this->defaultSpeed) / 3.6);
    }

    private function waitS(PsvRoute $r): float
    {
        return ($r->headway_minutes ? $r->headway_minutes / 2 : $this->defaultWait) * 60;
    }
}
