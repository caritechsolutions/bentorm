<?php

namespace App\Http\Controllers\Api\V1\Psv;

use App\Http\Controllers\Controller;
use App\Models\PsvRoute;
use App\Services\Psv\PsvIndex;
use App\Services\Psv\PsvPlanner;
use App\Services\Psv\PsvVanService;
use App\Support\Features;
use App\Support\PsvGeometry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Rider app: PSV routes and "how do I get there". Only published routes, and only while PSV is switched on. */
class PsvController extends Controller
{
    public function routes(): array
    {
        Features::require('psv', 'PSV');

        // Kept in the cache until a route or stop changes.
        return ['routes' => Cache::remember(PsvIndex::LIST_KEY, now()->addHours(12), fn () => PsvRoute::query()->published()->withCount('stops')
            ->orderBy('operator')->orderByRaw('LENGTH(number), number')->get()
            ->map(fn (PsvRoute $r) => PsvPlanner::routeSummary($r) + [
                // A lighter line for the overview map.
                'path' => PsvGeometry::simplify($r->path ?? [], 20.0),
                'stops' => $r->stops_count,
            ])->all())];
    }

    public function show(PsvRoute $psvRoute): array
    {
        Features::require('psv', 'PSV');
        abort_unless($psvRoute->isPublished(), 404);

        return PsvPlanner::routeSummary($psvRoute) + [
            'path' => $psvRoute->path,
            'stops' => $psvRoute->stops->map(fn ($s) => ['name' => $s->name, 'lat' => $s->lat, 'lng' => $s->lng])->all(),
            'notes' => $psvRoute->notes,
            'timetable' => $psvRoute->timetableGroups(),
        ];
    }

    public function plan(Request $request, PsvPlanner $planner): array
    {
        Features::require('psv', 'PSV');
        $d = $request->validate([
            'from.lat' => ['required', 'numeric', 'between:-90,90'], 'from.lng' => ['required', 'numeric', 'between:-180,180'],
            'to.lat' => ['required', 'numeric', 'between:-90,90'], 'to.lng' => ['required', 'numeric', 'between:-180,180'],
        ]);
        $plan = $planner->plan((float) $d['from']['lat'], (float) $d['from']['lng'], (float) $d['to']['lat'], (float) $d['to']['lng']);

        $plan['options'] = $this->withLiveVans($plan['options']);

        if ($plan['options'] === []) {
            $plan['message'] = $plan['routes_available'] === 0
                ? 'Bus and van routes are still being added. Please check again soon.'
                : 'We couldn\'t find a bus or van route for this trip yet.';
        }

        return $plan;
    }

    /**
     * Where a van is on the road for the first ride of an option, says so: which van, how far, and about how long.
     * The wait and the total then come from the van's real position instead of the usual wait.
     */
    private function withLiveVans(array $options): array
    {
        if (! Features::on('psv.vans')) {
            return $options;
        }
        $vans = app(PsvVanService::class);
        $routes = [];
        foreach ($options as &$o) {
            $walked = 0;
            foreach ($o['legs'] as &$leg) {
                if ($leg['type'] !== 'ride') {
                    $walked += ($leg['minutes'] ?? 0) * 60;

                    continue;
                }
                $id = $leg['route']['id'];
                $route = $routes[$id] ??= PsvRoute::query()->where('public_id', $id)->first();
                $next = $route && isset($leg['board_offset_m']) ? $vans->nextAt($route, (float) $leg['board_offset_m']) : null;
                // Only a van the rider can still reach by walking to the boarding point.
                if ($next && $next['eta_s'] >= $walked - 30) {
                    $wait = (int) max(0, round(($next['eta_s'] - $walked) / 60));
                    $leg['live'] = ['van' => $next['van'], 'away_m' => $next['away_m'], 'eta_minutes' => (int) max(1, round($next['eta_s'] / 60))];
                    if (isset($o['minutes'], $leg['wait_minutes'])) {
                        $o['minutes'] = max(1, $o['minutes'] - $leg['wait_minutes'] + $wait);
                    }
                    $leg['wait_minutes'] = $wait;
                }
                break; // only the first ride: later ones depend on where this one gets to
            }
            unset($leg);
        }
        unset($o);

        return $options;
    }
}
