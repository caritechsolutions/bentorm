<?php

namespace App\Services\Psv;

use App\Models\PsvRoute;
use App\Support\Polyline;
use App\Support\PsvGeometry as G;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Imports the Transport Board's bus routes from the data behind its public route map (the "Live route map" on
 * transportboard.com/route-finder, a Wialon Nimbus locator page). One file holds every route: its number, its
 * "A towards B" description, the line it follows, its stops in order, and its timetable.
 *
 * Only route information is read. The file holds no vehicle positions, and none are asked for.
 */
class PsvTbImporter
{
    /** The Transport Board's public "All Routes" locator, as linked from its route finder. */
    public const LOCATOR = '7e1577e50406418aa22aaa89cb5ea76a';

    public const URL = 'https://nimbus.wialon.com/api/locator/%s/data';

    public function fetch(?string $locator = null): array
    {
        $url = sprintf(self::URL, $locator ?: self::LOCATOR);
        $res = Http::withHeaders(['User-Agent' => 'Mozilla/5.0 (compatible; RouteImport/1.0)', 'Accept' => 'application/json'])
            ->timeout(60)->retry(2, 1000, throw: false)->get($url);
        $data = $res->json();
        if (! $res->successful() || ! is_array($data) || ! isset($data['routes'], $data['stops'])) {
            throw new \RuntimeException('The route map data could not be read ('.$res->status().').');
        }

        return $data;
    }

    /**
     * The routes in the file, in the shape we store.
     *
     * @return list<array{ref: string, number: string, name: string, direction: ?string, school: bool, path: list<array{0: float, 1: float}>,
     *     stops: list<array{name: string, lat: float, lng: float, time_s: ?int}>, timetable: array<int, list<int>>, trips: int}>
     */
    public static function routes(array $data): array
    {
        $stops = [];
        foreach ($data['stops'] ?? [] as $s) {
            $pts = array_values(array_filter($s['p'] ?? [], fn ($p) => isset($p['x'], $p['y'])));
            if (! isset($s['id']) || ! $pts) {
                continue;
            }
            // A stop drawn as an area: its middle.
            $stops[$s['id']] = ['name' => trim((string) ($s['n'] ?? '')) ?: 'Stop',
                'lat' => array_sum(array_column($pts, 'y')) / count($pts), 'lng' => array_sum(array_column($pts, 'x')) / count($pts)];
        }
        $days = [];
        foreach ($data['patterns'] ?? [] as $p) {
            $days[$p['id']] = self::days($p);
        }

        $out = [];
        foreach ($data['routes'] ?? [] as $r) {
            if (! isset($r['id']) || ($r['a'] ?? true) === false) {
                continue;
            }
            // The line: [lng, lat] pairs from the decoder, stored here as [lat, lng].
            $path = is_string($r['path'] ?? null) && $r['path'] !== '' ? array_map(fn (array $p) => [$p[1], $p[0]], Polyline::decode($r['path'])) : [];
            $path = G::simplify(G::clean($path), 3.0);

            $ids = array_values($r['s'] ?? []);
            $timetable = array_fill(1, 7, []);
            $offsets = null;
            $trips = 0;
            foreach ($r['tt'] ?? [] as $t) {
                $times = array_values($t['t'] ?? []);
                if (count($times) !== count($ids) || ! $times || ! is_numeric($times[0])) {
                    continue;
                }
                // How long after leaving the first stop each stop is reached: the same for every trip, give or take.
                $offsets ??= array_map(fn ($x) => max(0, (int) $x - (int) $times[0]), $times);
                // A trip with no day pattern is the route's template (it usually starts at 0), not a departure.
                foreach ($days[$t['ptrn'] ?? null] ?? [] as $d) {
                    $timetable[$d][] = (int) $times[0];
                }
                $trips += isset($days[$t['ptrn'] ?? null]) ? 1 : 0;
            }
            foreach ($timetable as $d => $list) {
                $list = array_values(array_unique($list));
                sort($list);
                $timetable[$d] = $list;
            }

            $routeStops = [];
            foreach ($ids as $i => $id) {
                if (isset($stops[$id])) {
                    $routeStops[] = $stops[$id] + ['time_s' => $offsets[$i] ?? null];
                }
            }
            [$name, $direction] = self::name((string) ($r['d'] ?? ''), (string) ($r['n'] ?? ''));
            $out[] = [
                'ref' => 'tb:'.$r['id'],
                'number' => self::number((string) ($r['n'] ?? '')),
                'name' => $name, 'direction' => $direction,
                'school' => (bool) preg_match('/^\s*SCH\b/i', (string) ($r['n'] ?? '')),
                'path' => $path, 'stops' => $routeStops,
                'timetable' => array_filter($timetable) ? $timetable : [],
                'trips' => $trips,
            ];
        }
        usort($out, fn ($a, $b) => strnatcasecmp($a['number'], $b['number']) ?: strcmp($a['ref'], $b['ref']));

        return $out;
    }

    /** Which days of the week (1 = Monday … 7 = Sunday) a day pattern covers. */
    public static function days(array $pattern): array
    {
        // "Monday - Friday" is stored with Saturday's bit set as well; its name is what the Board means.
        if (preg_match('/mon\w*\s*(-|–|to)\s*fri/i', (string) ($pattern['n'] ?? ''))) {
            return [1, 2, 3, 4, 5];
        }
        $w = (int) ($pattern['w'] ?? 0);

        return array_values(array_filter(range(1, 7), fn (int $d) => ($w >> ($d - 1)) & 1));
    }

    /** "1A-R" → "1A", "1A1-1R" → "1A1-1" (R marks the way back), "SCH  129" → "SCH 129". */
    public static function number(string $n): string
    {
        $n = trim(preg_replace('/\s+/', ' ', $n));
        $n = preg_replace('/-(\d*)R$/i', '-$1', $n);

        return mb_substr(rtrim($n, '-') ?: '?', 0, 16);
    }

    /** "Speightstown Terminal towards  Princess Alice Bus Terminal" → ["Speightstown Terminal – Princess Alice Bus Terminal", "To Princess Alice Bus Terminal"]. */
    public static function name(string $description, string $number): array
    {
        $d = trim(preg_replace('/\s+/', ' ', $description));
        if ($d === '') {
            return ['Route '.self::number($number), null];
        }
        if (preg_match('/^(.+?)\s+(?:towards|to)\s+(.+)$/iu', $d, $m)) {
            $to = trim(preg_split('/\s+via\s+/iu', $m[2])[0]);

            return [mb_substr(trim($m[1]).' – '.trim($m[2]), 0, 160), mb_substr('To '.$to, 0, 80)];
        }

        return [mb_substr($d, 0, 160), null];
    }

    /**
     * Creates the route, or — with $refresh — brings one imported before up to date with the Board's data (line,
     * stops and timetable; never its fare, status or notes). Without $refresh an existing route is left alone.
     *
     * @return array{route: PsvRoute, action: string}  action: created | refreshed | kept
     */
    public function save(array $r, float $fare = 0, ?int $areaId = null, bool $refresh = false): array
    {
        return DB::transaction(function () use ($r, $fare, $areaId, $refresh) {
            $route = PsvRoute::query()->where('source_ref', $r['ref'])->first();
            if ($route && ! $refresh) {
                return ['route' => $route, 'action' => 'kept'];
            }
            $action = $route ? 'refreshed' : 'created';
            $route ??= new PsvRoute(['service_area_id' => $areaId, 'operator' => 'transport_board', 'fare' => $fare, 'status' => 'draft',
                'hail_anywhere' => false, 'source_ref' => $r['ref']]);

            $all = array_merge(...array_values($r['timetable'] ?: [[]]));
            $clock = fn (int $s) => sprintf('%02d:%02d:00', intdiv($s % 86400, 3600), intdiv($s % 3600, 60));
            $route->fill([
                'number' => $r['number'], 'name' => $r['name'], 'direction' => $r['direction'], 'path' => $r['path'],
                'timetable' => $r['timetable'] ?: null,
                'first_departure' => $all ? $clock(min($all)) : null,
                'last_departure' => $all ? $clock(max($all)) : null,
            ]);
            $route->save();

            // Stops keep the order the Board lists them in: each is placed on the line after the one before it.
            $route->stops()->delete();
            $cum = G::cumulative($route->path ?? []);
            $at = 0.0;
            $last = null;
            foreach ($r['stops'] as $i => $s) {
                if (count($route->path ?? []) >= 2) {
                    $p = G::project($route->path, $cum, $s['lat'], $s['lng'], $at);
                    $at = $p ? (float) $p['offset'] : $at;
                }
                $last = $route->stops()->create(['seq' => $i + 1, 'name' => mb_substr($s['name'], 0, 120), 'lat' => $s['lat'], 'lng' => $s['lng'],
                    'offset_m' => (int) round($at), 'time_s' => $s['time_s']]);
            }
            // The average speed, from the timetable.
            if ($last && $last->time_s > 0 && $route->length_m > 0) {
                $route->speed_kmh = round(min(70, max(8, $route->length_m / $last->time_s * 3.6)), 1);
                $route->saveQuietly();
            }

            PsvIndex::forget();

            return ['route' => $route, 'action' => $action];
        });
    }
}
