<?php

namespace App\Support;

/**
 * Geometry for PSV routes. A path is a list of [lat, lng] in travel order. Distances are metres, measured on a flat
 * local projection — accurate to well under 1% across an island, and much faster than great-circle maths.
 */
final class PsvGeometry
{
    private const M_PER_DEG = 111320.0;

    /** Metres between two points (flat approximation). */
    public static function dist(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $x = ($lng2 - $lng1) * self::M_PER_DEG * cos(deg2rad(($lat1 + $lat2) / 2));
        $y = ($lat2 - $lat1) * self::M_PER_DEG;

        return sqrt($x * $x + $y * $y);
    }

    /** Drops malformed points and immediate repeats. @return list<array{0: float, 1: float}> */
    public static function clean(mixed $path): array
    {
        $out = [];
        foreach (is_array($path) ? $path : [] as $p) {
            if (! is_array($p) || ! isset($p[0], $p[1]) || ! is_numeric($p[0]) || ! is_numeric($p[1])) {
                continue;
            }
            $lat = round((float) $p[0], 6);
            $lng = round((float) $p[1], 6);
            if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
                continue;
            }
            $last = end($out);
            if ($last && $last[0] === $lat && $last[1] === $lng) {
                continue;
            }
            $out[] = [$lat, $lng];
        }

        return $out;
    }

    /** Distance from the start to each point. @return list<float> */
    public static function cumulative(array $path): array
    {
        $cum = [0.0];
        for ($i = 1, $n = count($path); $i < $n; $i++) {
            $cum[$i] = $cum[$i - 1] + self::dist($path[$i - 1][0], $path[$i - 1][1], $path[$i][0], $path[$i][1]);
        }

        return $cum;
    }

    public static function length(array $path): float
    {
        $cum = self::cumulative($path);

        return (float) end($cum);
    }

    /** @return array{0: float, 1: float, 2: float, 3: float}|null [minLat, maxLat, minLng, maxLng] */
    public static function bbox(array $path): ?array
    {
        if (! $path) {
            return null;
        }
        $lats = array_column($path, 0);
        $lngs = array_column($path, 1);

        return [min($lats), max($lats), min($lngs), max($lngs)];
    }

    /**
     * Closest point on the path to (lat, lng), looking only at the part between two offsets.
     *
     * @return array{offset: float, lat: float, lng: float, distance: float}|null
     */
    public static function project(array $path, array $cum, float $lat, float $lng, float $fromOffset = 0.0, ?float $toOffset = null): ?array
    {
        $n = count($path);
        if ($n === 0) {
            return null;
        }
        if ($n === 1) {
            return ['offset' => 0.0, 'lat' => $path[0][0], 'lng' => $path[0][1], 'distance' => self::dist($lat, $lng, $path[0][0], $path[0][1])];
        }
        $toOffset ??= (float) end($cum);
        $kx = self::M_PER_DEG * cos(deg2rad($lat));
        $ky = self::M_PER_DEG;
        $best = null;
        for ($i = 0; $i < $n - 1; $i++) {
            if ($cum[$i + 1] < $fromOffset || $cum[$i] > $toOffset) {
                continue;
            }
            // Segment A→B and the point P, in metres relative to P.
            $ax = ($path[$i][1] - $lng) * $kx;
            $ay = ($path[$i][0] - $lat) * $ky;
            $bx = ($path[$i + 1][1] - $lng) * $kx;
            $by = ($path[$i + 1][0] - $lat) * $ky;
            $dx = $bx - $ax;
            $dy = $by - $ay;
            $len2 = $dx * $dx + $dy * $dy;
            $t = $len2 > 0 ? max(0.0, min(1.0, -($ax * $dx + $ay * $dy) / $len2)) : 0.0;
            $segLen = $cum[$i + 1] - $cum[$i];
            // Keep the projection inside the allowed stretch.
            if ($segLen > 0) {
                $t = max($t, ($fromOffset - $cum[$i]) / $segLen);
                $t = min($t, ($toOffset - $cum[$i]) / $segLen);
                $t = max(0.0, min(1.0, $t));
            }
            $px = $ax + $t * $dx;
            $py = $ay + $t * $dy;
            $d = sqrt($px * $px + $py * $py);
            if ($best === null || $d < $best['distance']) {
                $best = [
                    'offset' => $cum[$i] + $t * $segLen,
                    'lat' => round($path[$i][0] + $t * ($path[$i + 1][0] - $path[$i][0]), 6),
                    'lng' => round($path[$i][1] + $t * ($path[$i + 1][1] - $path[$i][1]), 6),
                    'distance' => $d,
                ];
            }
        }

        return $best;
    }

    /** The point at a distance along the path. @return array{0: float, 1: float} */
    public static function at(array $path, array $cum, float $offset): array
    {
        $n = count($path);
        if ($offset <= 0 || $n < 2) {
            return $path[0];
        }
        for ($i = 0; $i < $n - 1; $i++) {
            if ($offset <= $cum[$i + 1]) {
                $seg = $cum[$i + 1] - $cum[$i];
                $t = $seg > 0 ? ($offset - $cum[$i]) / $seg : 0.0;

                return [round($path[$i][0] + $t * ($path[$i + 1][0] - $path[$i][0]), 6), round($path[$i][1] + $t * ($path[$i + 1][1] - $path[$i][1]), 6)];
            }
        }

        return $path[$n - 1];
    }

    /** The part of the path between two offsets, including both end points. @return list<array{0: float, 1: float}> */
    public static function slice(array $path, array $cum, float $from, float $to): array
    {
        $out = [self::at($path, $cum, $from)];
        for ($i = 0, $n = count($path); $i < $n; $i++) {
            if ($cum[$i] > $from && $cum[$i] < $to) {
                $out[] = $path[$i];
            }
        }
        $out[] = self::at($path, $cum, $to);

        return $out;
    }

    /** Points spaced about $step metres apart along the path, as [offset, lat, lng]. @return list<array{0: float, 1: float, 2: float}> */
    public static function sample(array $path, array $cum, float $step, float $from = 0.0, ?float $to = null): array
    {
        $to ??= (float) end($cum);
        $out = [];
        for ($o = $from; $o < $to; $o += $step) {
            [$lat, $lng] = self::at($path, $cum, $o);
            $out[] = [$o, $lat, $lng];
        }
        [$lat, $lng] = self::at($path, $cum, $to);
        $out[] = [$to, $lat, $lng];

        return $out;
    }

    /**
     * Fewer points, same shape (Douglas–Peucker): drops points that sit within $tolerance metres of the line.
     *
     * @return list<array{0: float, 1: float}>
     */
    public static function simplify(array $path, float $tolerance = 8.0): array
    {
        $n = count($path);
        if ($n < 3) {
            return $path;
        }
        $keep = array_fill(0, $n, false);
        $keep[0] = $keep[$n - 1] = true;
        $stack = [[0, $n - 1]];
        while ($stack) {
            [$a, $b] = array_pop($stack);
            $maxD = 0.0;
            $idx = -1;
            $kx = self::M_PER_DEG * cos(deg2rad($path[$a][0]));
            $ky = self::M_PER_DEG;
            $bx = ($path[$b][1] - $path[$a][1]) * $kx;
            $by = ($path[$b][0] - $path[$a][0]) * $ky;
            $len2 = $bx * $bx + $by * $by;
            for ($i = $a + 1; $i < $b; $i++) {
                $px = ($path[$i][1] - $path[$a][1]) * $kx;
                $py = ($path[$i][0] - $path[$a][0]) * $ky;
                $t = $len2 > 0 ? max(0.0, min(1.0, ($px * $bx + $py * $by) / $len2)) : 0.0;
                $d = sqrt(($px - $t * $bx) ** 2 + ($py - $t * $by) ** 2);
                if ($d > $maxD) {
                    $maxD = $d;
                    $idx = $i;
                }
            }
            if ($idx !== -1 && $maxD > $tolerance) {
                $keep[$idx] = true;
                $stack[] = [$a, $idx];
                $stack[] = [$idx, $b];
            }
        }
        $out = [];
        foreach ($path as $i => $p) {
            if ($keep[$i]) {
                $out[] = $p;
            }
        }

        return $out;
    }

    /**
     * Removes short out-and-back hooks: places where the line leaves a point and comes back to it within $maxLoop
     * metres of travel (a drafted route turning into a side road to touch a named place, then returning).
     *
     * @return list<array{0: float, 1: float}>
     */
    public static function removeSpurs(array $path, float $maxLoop = 600.0, float $tolerance = 15.0): array
    {
        $changed = true;
        while ($changed && count($path) > 3) {
            $changed = false;
            $cum = self::cumulative($path);
            $n = count($path);
            for ($i = 0; $i < $n - 2 && ! $changed; $i++) {
                // The furthest later point (within the travel limit) that is back where point $i was.
                for ($j = $n - 1; $j > $i + 1; $j--) {
                    $loop = $cum[$j] - $cum[$i];
                    if ($loop > $maxLoop) {
                        continue;
                    }
                    if ($loop < 2 * $tolerance) {
                        break;
                    }
                    if (self::dist($path[$i][0], $path[$i][1], $path[$j][0], $path[$j][1]) <= $tolerance) {
                        array_splice($path, $i + 1, $j - $i);
                        $changed = true;
                        break;
                    }
                }
            }
        }

        return $path;
    }

    /**
     * Straightens tight detours: where the line comes back to within $near metres of an earlier point after
     * travelling at least $ratio times that far (and no more than $maxLoop metres), the detour is replaced by the
     * short hop between the two points. Catches a drafted route going round a block to touch a named place.
     *
     * @return list<array{0: float, 1: float}>
     */
    public static function cutDetours(array $path, float $near = 120.0, float $ratio = 4.0, float $maxLoop = 900.0): array
    {
        $changed = true;
        while ($changed && count($path) > 3) {
            $changed = false;
            $cum = self::cumulative($path);
            $n = count($path);
            for ($i = 0; $i < $n - 2 && ! $changed; $i++) {
                for ($j = $n - 1; $j > $i + 1; $j--) {
                    $loop = $cum[$j] - $cum[$i];
                    if ($loop > $maxLoop) {
                        continue;
                    }
                    $gap = self::dist($path[$i][0], $path[$i][1], $path[$j][0], $path[$j][1]);
                    if ($gap <= $near && $loop >= max(60.0, $ratio * $gap)) {
                        array_splice($path, $i + 1, $j - $i - 1);
                        $changed = true;
                        break;
                    }
                }
            }
        }

        return $path;
    }

    /**
     * Turns raw GPS fixes [[lat, lng, time, accuracy], …] into a clean path: drops poor fixes, jitter while standing
     * still and impossible jumps, then simplifies.
     *
     * @return list<array{0: float, 1: float}>
     */
    public static function fromFixes(array $fixes, float $maxAccuracy = 50.0, float $minMove = 6.0, float $maxSpeedMs = 45.0): array
    {
        $out = [];
        $lastT = null;
        foreach ($fixes as $f) {
            if (! is_array($f) || ! isset($f[0], $f[1])) {
                continue;
            }
            $acc = isset($f[3]) && is_numeric($f[3]) ? (float) $f[3] : 0.0;
            if ($acc > $maxAccuracy) {
                continue;
            }
            $lat = (float) $f[0];
            $lng = (float) $f[1];
            $t = isset($f[2]) && is_numeric($f[2]) ? (float) $f[2] : null;
            $last = end($out);
            if ($last) {
                $d = self::dist($last[0], $last[1], $lat, $lng);
                if ($d < $minMove) {
                    continue;
                }
                if ($t !== null && $lastT !== null && $t > $lastT && $d / ($t - $lastT) > $maxSpeedMs) {
                    continue; // a jump no vehicle could make
                }
            }
            $out[] = [round($lat, 6), round($lng, 6)];
            $lastT = $t ?? $lastT;
        }

        return self::simplify($out);
    }
}
