<?php

namespace App\Services\Psv;

use App\Models\PsvRoute;
use App\Support\PsvGeometry as G;
use Illuminate\Support\Facades\Cache;

/**
 * A map of where every published route can be joined or left, kept in the cache so journey lookups don't have to
 * read and compare every route line each time.
 *
 *   routes  id => [operator, number, [[metres along the line, lat, lng, stop name or null], …]]
 *           the points are the stops of a stops-only route, or a point every 150 m of a route that can be flagged down
 *   grid    cell => [route id => [index of each of its points in that cell]]   (cells are about 330 m square)
 *
 * It is rebuilt when a route or a stop changes (see forget()).
 */
class PsvIndex
{
    public const KEY = 'psv:index:v1';

    public const LIST_KEY = 'psv:route-list:v1';

    public const STEP_M = 150.0;

    public const CELL = 0.003; // degrees: about 330 m

    public static function get(): array
    {
        return Cache::remember(self::KEY, now()->addHours(12), fn () => self::build());
    }

    /** Call when a route or stop is added, changed or removed. */
    public static function forget(): void
    {
        Cache::forget(self::KEY);
        Cache::forget(self::LIST_KEY);
    }

    public static function cell(float $lat, float $lng): string
    {
        return ((int) floor($lat / self::CELL)).':'.((int) floor($lng / self::CELL));
    }

    /**
     * Routes with a point within about $metres of a place: id => true.
     *
     * @return array<int, true>
     */
    public static function routesNear(array $index, float $lat, float $lng, float $metres): array
    {
        $reach = (int) ceil(($metres + self::STEP_M) / (self::CELL * 111320 * 0.97));
        $la = (int) floor($lat / self::CELL);
        $ln = (int) floor($lng / self::CELL);
        $ids = [];
        for ($i = -$reach; $i <= $reach; $i++) {
            for ($j = -$reach; $j <= $reach; $j++) {
                foreach ($index['grid'][($la + $i).':'.($ln + $j)] ?? [] as $id => $_) {
                    $ids[$id] = true;
                }
            }
        }

        return $ids;
    }

    public static function build(): array
    {
        $routes = [];
        $grid = [];
        PsvRoute::query()->published()->with('stops')->chunkById(100, function ($chunk) use (&$routes, &$grid) {
            foreach ($chunk as $r) {
                $path = $r->path ?? [];
                if (count($path) < 2) {
                    continue;
                }
                $points = [];
                if ($r->hail_anywhere) {
                    foreach (self::every($path, self::STEP_M) as [$offset, $lat, $lng]) {
                        $points[] = [(int) round($offset), $lat, $lng, null];
                    }
                } else {
                    foreach ($r->stops as $s) {
                        $points[] = [(int) $s->offset_m, round((float) $s->lat, 6), round((float) $s->lng, 6), $s->name];
                    }
                }
                $routes[$r->id] = [$r->operator, (string) $r->number, $points];
                foreach ($points as $i => $p) {
                    $grid[self::cell($p[1], $p[2])][$r->id][] = $i;
                }
            }
        });

        return ['routes' => $routes, 'grid' => $grid];
    }

    /** A point every $step metres along the line, and its end: [metres along, lat, lng]. One pass over the line. */
    public static function every(array $path, float $step): array
    {
        $out = [[0.0, round($path[0][0], 6), round($path[0][1], 6)]];
        $travelled = 0.0;
        $next = $step;
        for ($i = 0, $n = count($path); $i < $n - 1; $i++) {
            $seg = G::dist($path[$i][0], $path[$i][1], $path[$i + 1][0], $path[$i + 1][1]);
            while ($seg > 0 && $next <= $travelled + $seg) {
                $t = ($next - $travelled) / $seg;
                $out[] = [$next, round($path[$i][0] + $t * ($path[$i + 1][0] - $path[$i][0]), 6), round($path[$i][1] + $t * ($path[$i + 1][1] - $path[$i][1]), 6)];
                $next += $step;
            }
            $travelled += $seg;
        }
        $last = end($path);
        if ($travelled - end($out)[0] > 1) {
            $out[] = [$travelled, round($last[0], 6), round($last[1], 6)];
        }

        return $out;
    }
}
