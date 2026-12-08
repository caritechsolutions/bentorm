<?php

namespace App\Http\Controllers\Api\V1\Psv;

use App\Http\Controllers\Controller;
use App\Models\PsvRoute;
use App\Services\Psv\PsvPlanner;
use App\Support\Features;
use App\Support\PsvGeometry;
use Illuminate\Http\Request;

/** Rider app: PSV routes and "how do I get there". Only published routes, and only while PSV is switched on. */
class PsvController extends Controller
{
    public function routes(): array
    {
        Features::require('psv', 'PSV');

        return ['routes' => PsvRoute::query()->published()->with('stops')->orderBy('operator')->orderByRaw('LENGTH(number), number')->get()
            ->map(fn (PsvRoute $r) => PsvPlanner::routeSummary($r) + [
                // A lighter line for the overview map.
                'path' => PsvGeometry::simplify($r->path ?? [], 20.0),
                'stops' => $r->stops->count(),
            ])->all()];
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

        if ($plan['options'] === []) {
            $plan['message'] = $plan['routes_available'] === 0
                ? 'Bus and van routes are still being added. Please check again soon.'
                : 'We couldn\'t find a bus or van route for this trip yet.';
        }

        return $plan;
    }
}
