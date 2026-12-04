<?php

namespace App\Http\Controllers\Api\V1\Psv;

use App\Http\Controllers\Controller;
use App\Models\PsvMapper;
use App\Models\PsvRecording;
use App\Models\PsvRoute;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Driver app → Route learner: record a route by driving it. Only for people an admin has listed as route mappers
 * (PSV → Route mappers). A recording becomes a route only when an admin reviews and publishes it.
 */
class PsvLearnerController extends Controller
{
    /** Whether to show the route learner, and any recording still open. Never an error, so the app can just hide it. */
    public function status(Request $request): array
    {
        $enabled = PsvMapper::allows($request->user());
        $open = $enabled ? PsvRecording::query()->where('user_id', $request->user()->id)->where('status', 'recording')->latest('id')->first() : null;

        return ['enabled' => $enabled, 'recording' => $open ? $this->present($open) : null, 'operators' => PsvRoute::OPERATORS];
    }

    public function start(Request $request): array
    {
        $this->authorizeMapper($request);
        $d = $request->validate([
            'operator' => ['nullable', Rule::in(array_keys(PsvRoute::OPERATORS))],
            'number' => ['nullable', 'string', 'max:16'],
            'name' => ['nullable', 'string', 'max:160'],
            'direction' => ['nullable', 'string', 'max:80'],
        ]);
        // One open recording per person: starting again closes the last one.
        PsvRecording::query()->where('user_id', $request->user()->id)->where('status', 'recording')
            ->update(['status' => 'finished', 'finished_at' => now()]);

        $rec = PsvRecording::query()->create($d + ['user_id' => $request->user()->id, 'started_at' => now()]);

        return $this->present($rec);
    }

    public function points(Request $request, PsvRecording $recording): array
    {
        $this->authorizeOpen($request, $recording);
        $d = $request->validate([
            'offset' => ['required', 'integer', 'min:0'], // how many fixes the phone sent before this batch
            'points' => ['required', 'array', 'min:1', 'max:500'],
            'points.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'points.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'points.*.t' => ['nullable', 'integer'],
            'points.*.accuracy' => ['nullable', 'numeric', 'min:0'],
        ]);
        $recording->appendPoints($d['points'], (int) $d['offset']);

        return $this->present($recording);
    }

    public function stop(Request $request, PsvRecording $recording): array
    {
        $this->authorizeOpen($request, $recording);
        $d = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'], 'lng' => ['required', 'numeric', 'between:-180,180'],
            'name' => ['nullable', 'string', 'max:120'],
        ]);
        $stops = $recording->stops ?? [];
        abort_if(count($stops) >= 300, 422, 'This recording already has the most stops it can hold.');
        $stops[] = ['lat' => round((float) $d['lat'], 6), 'lng' => round((float) $d['lng'], 6), 'name' => $d['name'] ?? null, 't' => now()->timestamp];
        $recording->stops = $stops;
        $recording->save();

        return $this->present($recording);
    }

    /** Removes the stop marked last (a mis-tap). */
    public function undoStop(Request $request, PsvRecording $recording): array
    {
        $this->authorizeOpen($request, $recording);
        $stops = $recording->stops ?? [];
        array_pop($stops);
        $recording->stops = $stops;
        $recording->save();

        return $this->present($recording);
    }

    public function finish(Request $request, PsvRecording $recording): array
    {
        $this->authorizeOwn($request, $recording);
        if ($recording->status === 'recording') {
            $recording->forceFill(['status' => 'finished', 'finished_at' => now()])->save();
        }

        return $this->present($recording);
    }

    public function discard(Request $request, PsvRecording $recording): array
    {
        $this->authorizeOwn($request, $recording);
        abort_if($recording->routes()->exists(), 422, 'A route has already been made from this recording.');
        $recording->forceFill(['status' => 'discarded', 'finished_at' => $recording->finished_at ?? now()])->save();

        return $this->present($recording);
    }

    private function authorizeMapper(Request $request): void
    {
        abort_unless(PsvMapper::allows($request->user()), 403, 'The route learner isn\'t switched on for your account.');
    }

    private function authorizeOwn(Request $request, PsvRecording $recording): void
    {
        $this->authorizeMapper($request);
        abort_unless($recording->user_id === $request->user()->id, 404);
    }

    private function authorizeOpen(Request $request, PsvRecording $recording): void
    {
        $this->authorizeOwn($request, $recording);
        abort_unless($recording->status === 'recording', 409, 'This recording has ended.');
    }

    private function present(PsvRecording $r): array
    {
        return [
            'id' => $r->public_id,
            'status' => $r->status,
            'operator' => $r->operator,
            'number' => $r->number,
            'name' => $r->name,
            'direction' => $r->direction,
            'point_count' => $r->point_count,
            'distance_m' => $r->distance_m,
            'stops' => array_map(fn ($s) => ['lat' => $s['lat'], 'lng' => $s['lng'], 'name' => $s['name'] ?? null], $r->stops ?? []),
            'full' => $r->point_count >= PsvRecording::MAX_POINTS,
            'started_at' => $r->started_at?->toIso8601String(),
            'finished_at' => $r->finished_at?->toIso8601String(),
        ];
    }
}
