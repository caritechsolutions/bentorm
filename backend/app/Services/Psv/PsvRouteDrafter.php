<?php

namespace App\Services\Psv;

use App\Support\Polyline;
use App\Support\PsvGeometry as G;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Drafts a route line from a written description such as the Transport Authority's:
 *
 *   "River Route Taxi Terminal to Newton via Nursery Drive, turn right onto Constitution Road, … Lodge Road, Newton,
 *    return via same route to Lower Collymore Rock Road, River Road, right turn onto John Beckles Drive, …"
 *
 * 1. The text is split into the places named, in order, for the way out or the way back.
 * 2. Each place is looked up (Google Geocoding).
 * 3. A driving route is asked for from the first place to the last (Google Routes). Places the route doesn't already
 *    pass are then added as points it must go through, and the route is asked for again.
 *
 * The result is a DRAFT: a name can match the wrong place, and the road Google prefers isn't always the one the van
 * takes. An admin checks it on the map before publishing.
 */
class PsvRouteDrafter
{
    public const GEOCODE_URL = 'https://maps.googleapis.com/maps/api/geocode/json';

    public const ROUTES_URL = 'https://routes.googleapis.com/directions/v2:computeRoutes';

    /** Google Routes allows 25 points between the two ends. */
    private const MAX_VIA = 25;

    /** How many times the route is asked for again, each time insisting on one more place. */
    private const MAX_ROUNDS = 14;

    /** A place whose nearest neighbours in the list are this far away is taken to be a wrong match. */
    private const OUTLIER_M = 7000;

    /** Words that give a direction rather than name a place. */
    private const FILLER = ['and', 'then', 'turn', 'turning', 'turns', 'left', 'right', 'u', 'uturn', 'u-turn', 'onto', 'ont', 'on', 'into', 'in',
        'at', 'along', 'via', 'to', 'the', 'bear', 'keep', 'continue', 'continuing', 'proceed', 'proceeding', 'straight', 'up', 'down', 'through',
        'past', 'by', 'travel', 'travelling', 'go', 'going', 'make', 'a', 'take', 'follow', 'following', 'back', 'return', 'returning'];

    public static function configured(): bool
    {
        return (bool) config('services.google_maps.server_key');
    }

    // ---------------------------------------------------------------- 1. reading the description

    /**
     * The places named, in travel order.
     *
     * @return array{outbound: list<string>, return: list<string>}
     */
    public static function parse(string $description): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $description), " .,;:-\t\n");
        if ($text === '') {
            return ['outbound' => [], 'return' => []];
        }
        // "…, Newton, return via same route to …"  /  "… returning via …"
        $parts = preg_split('/[,.;]?\s*\b(?:and\s+)?return(?:s|ing)?\b/iu', $text, 2);
        $out = self::places($parts[0]);

        $back = [];
        if (isset($parts[1])) {
            $rest = trim($parts[1], " .,;:-");
            if (preg_match('/^(?:via|by|along|on|using)?\s*(?:the\s+)?same\s+route\b\s*(?:(?:back\s+)?to\s+(.*))?$/iu', $rest, $m)) {
                $reversed = array_reverse($out);
                $tail = isset($m[1]) ? self::tokens($m[1]) : [];
                if ($tail) {
                    // Back the same way as far as the first place named, then as written.
                    $at = self::find($reversed, $tail[0]);
                    $back = array_merge($at === null ? $reversed : array_slice($reversed, 0, $at), $tail);
                } else {
                    $back = $reversed;
                }
            } else {
                $back = self::tokens($rest);
                if ($out && $back && self::key(end($out)) !== self::key($back[0])) {
                    array_unshift($back, end($out)); // the way back starts where the way out ended
                }
            }
            // …and ends where the way out began, unless the text already says so.
            if ($out && $back && isset($m) && self::find($back, $out[0]) === null && ! self::mentions($rest, $out[0])) {
                $back[] = $out[0];
            }
        }

        return ['outbound' => $out, 'return' => array_values($back)];
    }

    /** "A to B via c, d, e" → [A, c, d, e, B]; otherwise just the list. */
    private static function places(string $text): array
    {
        $text = trim($text, " .,;:-");
        if (preg_match('/^(.{2,80}?)\s+to\s+(.{2,80}?)\s+via\s+(.+)$/iu', $text, $m)) {
            $list = self::tokens($m[3]);
            $from = self::clean($m[1]);
            $to = self::clean($m[2]);
            if ($from !== '' && (! $list || self::key($list[0]) !== self::key($from))) {
                array_unshift($list, $from);
            }
            if ($to !== '' && self::key(end($list) ?: '') !== self::key($to)) {
                $list[] = $to;
            }

            return $list;
        }

        return self::tokens($text);
    }

    private static function tokens(string $text): array
    {
        $out = [];
        foreach (preg_split('/\s*(?:,|;|\bthen\b|\s-\s|→)\s*/iu', $text) as $t) {
            $t = self::clean($t);
            if ($t !== '' && (! $out || self::key(end($out)) !== self::key($t))) {
                $out[] = $t;
            }
        }

        return $out;
    }

    /** "turn right onto Constitution Road" → "Constitution Road" */
    private static function clean(string $t): string
    {
        $words = preg_split('/\s+/u', trim($t, " .,;:-()"), -1, PREG_SPLIT_NO_EMPTY);
        while ($words && in_array(mb_strtolower(trim($words[0], '.,')), self::FILLER, true)) {
            array_shift($words);
        }
        $name = implode(' ', $words);

        return mb_strlen($name) < 3 || preg_match('/^same\s+route$/iu', $name) ? '' : $name;
    }

    /** Names compared loosely: case, punctuation and a trailing "Road"/"Rd"/"Street" don't matter. */
    private static function key(string $name): string
    {
        $k = mb_strtolower(preg_replace('/[^\p{L}\p{N} ]+/u', '', $name));

        return trim(preg_replace('/\s+(road|rd|street|st|main road|highway|hwy)$/u', '', $k));
    }

    private static function find(array $list, string $name): ?int
    {
        foreach ($list as $i => $n) {
            if (self::key($n) === self::key($name)) {
                return $i;
            }
        }

        return null;
    }

    private static function mentions(string $text, string $name): bool
    {
        return str_contains(self::key($text), self::key($name));
    }

    // ---------------------------------------------------------------- 2 + 3. finding the places and the line

    /**
     * @param  list<string>  $names  places in travel order (from parse())
     * @return array{path: list<array{0: float, 1: float}>, places: list<array{name: string, found: bool, forced: bool, lat: ?float, lng: ?float, matched: ?string}>, error: ?string}
     */
    public function draft(array $names, string $country = 'Barbados', string $countryCode = 'BB'): array
    {
        $places = [];
        foreach ($names as $name) {
            $hit = $this->locate($name, $country, $countryCode);
            $places[] = ['name' => $name, 'found' => $hit !== null, 'forced' => false, 'lat' => $hit['lat'] ?? null, 'lng' => $hit['lng'] ?? null,
                'matched' => $hit['matched'] ?? null, 'box' => $hit['box'] ?? null, 'kind' => $hit['kind'] ?? 'area'];
        }
        $places = $this->dropOutliers($places);

        $found = array_values(array_filter($places, fn ($p) => $p['found']));
        if (count($found) < 2) {
            return ['path' => [], 'places' => $this->strip($places), 'error' => 'Fewer than two of the places named could be found on the map.'];
        }
        $first = $found[0];
        $last = end($found);
        $middle = array_slice($found, 1, -1);

        // Start with the plain drive from one end to the other. Then, one at a time, insist on a place the line
        // still misses and ask again: each one pulls the line onto the right roads, so most of the others are then
        // passed without being forced (forcing a place makes the line go to one exact point, which can leave a hook).
        // Named roads go first: their point is on the road itself. Areas (villages, districts) come last.
        $path = $this->route($first, $last, []);
        if ($path === null) {
            return ['path' => [], 'places' => $this->strip($places), 'error' => 'Google could not give a driving route between the two ends.'];
        }
        $loop = G::dist($first['lat'], $first['lng'], $last['lat'], $last['lng']) < 400; // ends together: nothing to go on but the places between
        $via = $loop ? array_keys($middle) : [];
        if ($loop && $via) {
            $path = $this->route($first, $last, $this->thin(array_map(fn ($k) => $middle[$k], $via))) ?? $path;
        }
        for ($round = 0; $round < self::MAX_ROUNDS && count($via) < self::MAX_VIA; $round++) {
            $missed = array_values(array_filter(array_keys($middle), fn ($k) => ! in_array($k, $via, true) && ! $this->passes($path, $middle[$k])));
            if (! $missed) {
                break;
            }
            $roads = array_values(array_filter($missed, fn ($k) => $middle[$k]['kind'] === 'road'));
            $via[] = $roads[0] ?? $missed[0];
            sort($via); // keep travel order
            $next = $this->route($first, $last, array_map(fn ($k) => $middle[$k], $via));
            if ($next === null) {
                break;
            }
            $path = $next;
        }
        $forcedNames = array_map(fn ($k) => $middle[$k]['name'], $via);
        $places = array_map(fn (array $p) => array_merge($p, ['forced' => $p['found'] && in_array($p['name'], $forcedNames, true)]), $places);

        // Tidy what forcing leaves behind: out-and-back hooks, and trips round a block.
        $path = G::cutDetours(G::removeSpurs(G::clean($path)));

        return ['path' => G::simplify($path, 4.0), 'places' => $this->strip($places), 'error' => null];
    }

    /** @return array{lat: float, lng: float, matched: string, box: array{0: float, 1: float, 2: float, 3: float}}|null */
    private function locate(string $name, string $country, string $countryCode): ?array
    {
        $cacheKey = 'psv:geocode:v2:'.md5(mb_strtolower($name).'|'.$countryCode);
        $hit = Cache::get($cacheKey);
        if ($hit === null) {
            $res = Http::timeout(8)->get(self::GEOCODE_URL, [
                'address' => "{$name}, {$country}",
                'components' => "country:{$countryCode}",
                'key' => config('services.google_maps.server_key'),
            ]);
            $r = $res->json('results.0');
            $hit = false;
            // A result that is only the country itself means "not found".
            if ($res->successful() && is_array($r) && ! in_array('country', $r['types'] ?? [], true) && isset($r['geometry']['location']['lat'])) {
                $b = $r['geometry']['bounds'] ?? $r['geometry']['viewport'] ?? null;
                $lat = (float) $r['geometry']['location']['lat'];
                $lng = (float) $r['geometry']['location']['lng'];
                $hit = [
                    'lat' => $lat, 'lng' => $lng,
                    'matched' => (string) ($r['formatted_address'] ?? $name),
                    // A road only when Google says so AND it is the road asked for ("Sargeant Village" matching
                    // "Sargeant's Village Tenantry Rd" is a side road of the area, not the route's road).
                    'kind' => in_array('route', $r['types'] ?? [], true) && self::sameName($name, (string) ($r['formatted_address'] ?? '')) ? 'road' : 'area',
                    'box' => $b ? [(float) $b['southwest']['lat'], (float) $b['northeast']['lat'], (float) $b['southwest']['lng'], (float) $b['northeast']['lng']] : [$lat, $lat, $lng, $lng],
                ];
            }
            if ($res->successful()) {
                Cache::put($cacheKey, $hit, now()->addDays(30));
            }
        }

        return $hit ?: null;
    }

    /**
     * A place far from the places either side of it, when those two are close to each other, is almost certainly a
     * wrong match. One is dropped at a time, so a wrong match doesn't make its neighbours look wrong too. The two
     * ends are never dropped: a terminal can genuinely be a long way from the next place named.
     */
    private function dropOutliers(array $places): array
    {
        $d = fn (int $a, int $b) => G::dist($places[$a]['lat'], $places[$a]['lng'], $places[$b]['lat'], $places[$b]['lng']);
        do {
            $dropped = false;
            $idx = array_keys(array_filter($places, fn ($p) => $p['found']));
            for ($n = 1; $n < count($idx) - 1; $n++) {
                [$prev, $i, $next] = [$idx[$n - 1], $idx[$n], $idx[$n + 1]];
                if ($d($i, $prev) > self::OUTLIER_M && $d($i, $next) > self::OUTLIER_M && $d($prev, $next) < self::OUTLIER_M) {
                    $places[$i] = array_merge($places[$i], ['found' => false, 'matched' => ($places[$i]['matched'] ?? '').' (too far from the rest of the route — ignored)']);
                    $dropped = true;
                    break;
                }
            }
        } while ($dropped);

        return $places;
    }

    /** Does the path go through the place's area (its box, widened by about 150 m) or within 200 m of its point? */
    private function passes(array $path, array $place): bool
    {
        [$s, $n, $w, $e] = $place['box'];
        $padLat = 150 / 111320;
        $padLng = $padLat / max(0.2, cos(deg2rad($place['lat'])));
        $cum = G::cumulative($path);
        foreach (G::sample($path, $cum, 40.0) as [, $lat, $lng]) {
            if ($lat >= $s - $padLat && $lat <= $n + $padLat && $lng >= $w - $padLng && $lng <= $e + $padLng) {
                return true;
            }
        }

        return G::project($path, $cum, $place['lat'], $place['lng'])['distance'] <= 200;
    }

    /** Is the place Google matched the one that was asked for, give or take spelling and "Rd"/"Road"? */
    public static function sameName(string $asked, string $matchedAddress): bool
    {
        $words = function (string $t): array {
            $t = mb_strtolower(preg_replace('/[^\p{L}\p{N} ]+/u', '', $t));
            $skip = ['road', 'rd', 'street', 'st', 'drive', 'dr', 'avenue', 'ave', 'highway', 'hwy', 'main', 'the', 'lane', 'ln'];

            return array_values(array_diff(preg_split('/\s+/', trim($t), -1, PREG_SPLIT_NO_EMPTY), $skip));
        };
        $a = $words($asked);
        $m = $words(explode(',', $matchedAddress)[0]);
        if (! $a || ! $m) {
            return false;
        }
        // Every word of the match must be (close to) a word that was asked for: extra words mean a different road.
        foreach ($m as $w) {
            $ok = false;
            foreach ($a as $x) {
                if (levenshtein($w, $x) <= max(1, intdiv(strlen($x), 5))) {
                    $ok = true;
                    break;
                }
            }
            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    private function thin(array $via): array
    {
        if (count($via) <= self::MAX_VIA) {
            return $via;
        }
        $out = [];
        for ($i = 0; $i < self::MAX_VIA; $i++) {
            $out[] = $via[(int) round($i * (count($via) - 1) / (self::MAX_VIA - 1))];
        }

        return $out;
    }

    /** @return list<array{0: float, 1: float}>|null [lat, lng] points */
    private function route(array $from, array $to, array $via): ?array
    {
        $loc = fn (array $p) => ['location' => ['latLng' => ['latitude' => $p['lat'], 'longitude' => $p['lng']]]];
        $body = ['origin' => $loc($from), 'destination' => $loc($to), 'travelMode' => 'DRIVE', 'routingPreference' => 'TRAFFIC_UNAWARE'];
        if ($via) {
            // "via": pass through without treating it as a stop.
            $body['intermediates'] = array_map(fn ($p) => $loc($p) + ['via' => true], $via);
        }
        $res = Http::timeout(15)->withHeaders([
            'X-Goog-Api-Key' => (string) config('services.google_maps.server_key'),
            'X-Goog-FieldMask' => 'routes.distanceMeters,routes.polyline.encodedPolyline',
        ])->post(self::ROUTES_URL, $body);
        $encoded = $res->json('routes.0.polyline.encodedPolyline');
        if (! $res->successful() || ! is_string($encoded) || $encoded === '') {
            return null;
        }

        // Polyline::decode gives [lng, lat]; routes here are [lat, lng].
        return array_map(fn (array $p) => [$p[1], $p[0]], Polyline::decode($encoded));
    }

    private function strip(array $places): array
    {
        return array_map(function (array $p) {
            unset($p['box']);

            return $p;
        }, $places);
    }
}
