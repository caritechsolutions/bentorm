<?php

namespace App\Http\Controllers\Api\V1\Psv;

use App\Http\Controllers\Controller;
use App\Models\PsvRoute;
use App\Models\PsvVan;
use App\Services\Psv\PsvVanService;
use App\Support\Features;
use Illuminate\Http\Request;

/** Rider app: vans that are on the road now, and rating one while near it. */
class PsvVanController extends Controller
{
    public function __construct(private readonly PsvVanService $vans) {}

    /**
     * Live vans. ?route=<id> narrows to that route's number (both directions); ?lat&lng adds how far each van is and
     * sorts nearest first; &within=<metres> keeps only those that close.
     */
    public function index(Request $request): array
    {
        Features::require('psv', 'PSV');
        if (! Features::on('psv.vans')) {
            return ['vans' => [], 'rate_within_m' => 0];
        }
        $d = $request->validate([
            'route' => ['nullable', 'string', 'max:40'],
            'lat' => ['nullable', 'required_with:lng', 'numeric', 'between:-90,90'], 'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
            'within' => ['nullable', 'numeric', 'min:1', 'max:50000'],
        ]);
        $route = isset($d['route']) ? PsvRoute::query()->published()->where('public_id', $d['route'])->firstOrFail() : null;
        $near = isset($d['lat'], $d['lng']) ? [(float) $d['lat'], (float) $d['lng']] : null;

        return [
            'vans' => $this->vans->live($route?->operator, $route?->number, null, $near, isset($d['within']) ? (float) $d['within'] : null),
            'rate_within_m' => (int) Features::number('psv.rate_within_m'),
        ];
    }

    public function rate(Request $request, PsvVan $psvVan): array
    {
        Features::require('psv', 'PSV');
        Features::require('psv.vans', 'Rating vans');
        $d = $request->validate([
            'score' => ['required', 'integer', 'between:1,5'], 'comment' => ['nullable', 'string', 'max:500'],
            'lat' => ['required', 'numeric', 'between:-90,90'], 'lng' => ['required', 'numeric', 'between:-180,180'],
        ]);
        $this->vans->rate($request->user(), $psvVan, (int) $d['score'], $d['comment'] ?? null, (float) $d['lat'], (float) $d['lng']);
        $psvVan->refresh();

        return ['rating' => round((float) $psvVan->rating_avg, 1), 'rating_count' => $psvVan->rating_count];
    }
}
