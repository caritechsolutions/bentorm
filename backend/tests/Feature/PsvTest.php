<?php

namespace Tests\Feature;

use App\Models\PsvMapper;
use App\Models\PsvRecording;
use App\Models\PsvRoute;
use App\Models\User;
use App\Support\Features;
use App\Support\PsvGeometry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PsvTest extends TestCase
{
    use RefreshDatabase;

    private const P_TOWN = [13.0970, -59.6150];

    private const P_OISTINS = [13.0660, -59.5330];

    private const P_SIX_ROADS = [13.1200, -59.4800];

    private User $rider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->rider = $this->makeUser('rider');
        Features::put('psv', true);
    }

    /** A ZR that can be flagged down anywhere: Bridgetown → Oistins. */
    private function route11(array $attrs = []): PsvRoute
    {
        return PsvRoute::query()->create($attrs + [
            'operator' => 'zr', 'number' => '11', 'name' => 'Bridgetown – Oistins', 'direction' => 'To Oistins', 'fare' => 3.50,
            'headway_minutes' => 10, 'status' => 'published', 'path' => [self::P_TOWN, [13.0800, -59.5800], self::P_OISTINS],
        ]);
    }

    /** A Transport Board bus that only picks up at stops: Oistins → Six Roads. */
    private function route27(array $attrs = []): PsvRoute
    {
        $r = PsvRoute::query()->create($attrs + [
            'operator' => 'transport_board', 'number' => '27', 'name' => 'Oistins – Six Roads', 'fare' => 3.50, 'hail_anywhere' => false,
            'status' => 'published', 'path' => [[13.0665, -59.5340], [13.0900, -59.5100], self::P_SIX_ROADS],
        ]);
        foreach ([['Six Roads', self::P_SIX_ROADS], ['Oistins Terminal', [13.0665, -59.5340]], ['Halfway', [13.0900, -59.5100]]] as [$name, $at]) {
            $r->stops()->create(['name' => $name, 'lat' => $at[0], 'lng' => $at[1]]);
        }
        $r->placeStops();

        return $r->fresh('stops');
    }

    private function plan(array $from, array $to): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->rider)->postJson('/api/v1/psv/plan', ['from' => ['lat' => $from[0], 'lng' => $from[1]], 'to' => ['lat' => $to[0], 'lng' => $to[1]]]);
    }

    // ---------------------------------------------------------------- switch

    public function test_psv_is_off_until_switched_on(): void
    {
        $this->route11();
        Features::put('psv', false);
        $this->plan(self::P_TOWN, self::P_OISTINS)->assertStatus(403);
        $this->actingAs($this->rider)->getJson('/api/v1/psv/routes')->assertStatus(403);
        $this->getJson('/api/v1/config')->assertOk()->assertJsonPath('features.psv', false);

        Features::put('psv', true);
        $this->getJson('/api/v1/config')->assertJsonPath('features.psv', true);
    }

    // ---------------------------------------------------------------- planner

    public function test_direct_trip_on_one_route(): void
    {
        $this->route11();
        $res = $this->plan([13.0975, -59.6145], [13.0665, -59.5335])->assertOk();

        $res->assertJsonCount(1, 'options')
            ->assertJsonPath('options.0.summary', '11')
            ->assertJsonPath('options.0.transfers', 0)
            ->assertJsonPath('options.0.fare', 3.5)
            ->assertJsonPath('options.0.running', true)
            ->assertJsonPath('options.0.legs.0.type', 'walk')
            ->assertJsonPath('options.0.legs.1.type', 'ride')
            ->assertJsonPath('options.0.legs.1.route.number', '11')
            ->assertJsonPath('options.0.legs.1.route.operator_label', 'ZR van')
            ->assertJsonPath('options.0.legs.1.wait_minutes', 5) // half of "every 10 minutes"
            ->assertJsonPath('options.0.legs.2.purpose', 'to_destination');

        $ride = $res->json('options.0.legs.1');
        $this->assertGreaterThan(9000, $ride['distance_m']);
        $this->assertLessThan(11500, $ride['distance_m']);
        // The ride starts where the rider boards, not at the start of the route.
        $this->assertLessThan(120, PsvGeometry::dist(13.0975, -59.6145, $ride['path'][0][0], $ride['path'][0][1]));
        $this->assertSame($res->json('options.0.legs.0.to.lat'), $ride['board']['lat']);
        $this->assertGreaterThan(20, $res->json('options.0.minutes'));
    }

    public function test_boarding_part_way_along_the_route(): void
    {
        $this->route11();
        // 150 m off the middle of the route, heading to Oistins.
        $ride = $this->plan([13.0812, -59.5795], self::P_OISTINS)->assertOk()->assertJsonCount(1, 'options')->json('options.0.legs.1');
        $this->assertLessThan(6000, $ride['distance_m']);
    }

    public function test_a_route_only_runs_one_way(): void
    {
        $this->route11();
        $this->plan(self::P_OISTINS, self::P_TOWN)->assertOk()->assertJsonCount(0, 'options')
            ->assertJsonPath('message', 'We couldn\'t find a bus or van route for this trip yet.');
    }

    public function test_no_routes_yet(): void
    {
        $this->plan(self::P_TOWN, self::P_OISTINS)->assertOk()->assertJsonCount(0, 'options')->assertJsonPath('routes_available', 0)
            ->assertJsonPath('message', 'Bus and van routes are still being added. Please check again soon.');
    }

    public function test_changing_routes(): void
    {
        $this->route11();
        $this->route27();
        $res = $this->plan(self::P_TOWN, [13.1198, -59.4803])->assertOk();

        if (! $res->json('options')) { // TEMP DEBUG
            $dbg = ['res' => $res->json()];
            foreach (\App\Models\PsvRoute::with('stops')->get() as $r) {
                $dbg[$r->number] = ['bbox' => [$r->min_lat, $r->max_lat, $r->min_lng, $r->max_lng], 'len' => $r->length_m, 'hail' => $r->hail_anywhere, 'status' => $r->status,
                    'stops' => $r->stops->map(fn ($s) => [$s->name, $s->offset_m, $s->lat, $s->lng])->all(), 'path' => $r->path];
            }
            fwrite(STDERR, "\nPSVDEBUG ".json_encode($dbg)."\n");
        }
        $res->assertJsonPath('options.0.summary', '11 → 27')
            ->assertJsonPath('options.0.transfers', 1)
            ->assertJsonPath('options.0.fare', 7.0)
            ->assertJsonPath('options.0.legs.2.purpose', 'change')
            ->assertJsonPath('options.0.legs.3.route.number', '27')
            ->assertJsonPath('options.0.legs.3.board.name', 'Oistins Terminal') // buses are boarded at stops
            ->assertJsonPath('options.0.legs.3.alight.name', 'Six Roads')
            ->assertJsonPath('options.0.legs.3.stops', 1); // passes "Halfway"
        $this->assertLessThanOrEqual(300, $res->json('options.0.legs.2.distance_m'));
    }

    public function test_a_change_is_not_offered_when_one_route_does_the_trip(): void
    {
        $this->route11();
        $this->route27();
        $this->plan(self::P_TOWN, self::P_OISTINS)->assertOk()->assertJsonCount(1, 'options')->assertJsonPath('options.0.summary', '11');
    }

    public function test_draft_routes_are_not_shown_to_riders(): void
    {
        $draft = $this->route11(['status' => 'draft']);
        $this->plan(self::P_TOWN, self::P_OISTINS)->assertOk()->assertJsonCount(0, 'options');
        $this->actingAs($this->rider)->getJson('/api/v1/psv/routes')->assertOk()->assertJsonCount(0, 'routes');
        $this->actingAs($this->rider)->getJson("/api/v1/psv/routes/{$draft->public_id}")->assertNotFound();
    }

    public function test_too_far_to_walk(): void
    {
        $this->route11();
        // About 3 km north of the route.
        $this->plan([13.1250, -59.6150], self::P_OISTINS)->assertOk()->assertJsonCount(0, 'options');
    }

    public function test_routes_outside_their_hours_are_marked(): void
    {
        $this->route11(['first_departure' => '05:00', 'last_departure' => '21:00']);
        $this->travelTo(now('America/Barbados')->setTime(23, 30));
        $this->plan(self::P_TOWN, self::P_OISTINS)->assertOk()->assertJsonPath('options.0.running', false)
            ->assertJsonPath('options.0.legs.1.route.hours', '5:00 am – 9:00 pm');
        $this->travelTo(now('America/Barbados')->setTime(8, 0));
        $this->plan(self::P_TOWN, self::P_OISTINS)->assertOk()->assertJsonPath('options.0.running', true);
    }

    public function test_short_trips_also_say_how_long_the_walk_is(): void
    {
        $this->route11();
        $res = $this->plan([13.0975, -59.6145], [13.0935, -59.6080])->assertOk();
        $this->assertNotNull($res->json('walk.minutes'));
        $this->assertNull($this->plan(self::P_TOWN, self::P_OISTINS)->json('walk'));
    }

    public function test_route_list_and_detail(): void
    {
        $this->route11();
        $bus = $this->route27();
        $this->actingAs($this->rider)->getJson('/api/v1/psv/routes')->assertOk()->assertJsonCount(2, 'routes')
            ->assertJsonPath('routes.0.operator', 'transport_board')->assertJsonPath('routes.0.stops', 3);
        $this->actingAs($this->rider)->getJson("/api/v1/psv/routes/{$bus->public_id}")->assertOk()
            ->assertJsonPath('number', '27')->assertJsonPath('hail_anywhere', false)
            ->assertJsonPath('stops.0.name', 'Oistins Terminal')->assertJsonPath('stops.2.name', 'Six Roads');
    }

    public function test_stops_are_ordered_along_the_line(): void
    {
        $bus = $this->route27();
        $this->assertSame(['Oistins Terminal', 'Halfway', 'Six Roads'], $bus->stops->pluck('name')->all());
        $this->assertSame(0, $bus->stops[0]->offset_m);
        $this->assertGreaterThan(8000, $bus->length_m);
        $this->assertSame($bus->length_m, $bus->stops[2]->offset_m);
    }

    public function test_publish_checks(): void
    {
        $empty = PsvRoute::query()->create(['operator' => 'zr', 'number' => '1', 'name' => 'Nowhere']);
        $this->assertNotEmpty($empty->publishProblems());
        $this->assertSame([], $this->route11(['status' => 'draft'])->publishProblems());
        $noStops = PsvRoute::query()->create(['operator' => 'transport_board', 'number' => '2', 'name' => 'No stops', 'hail_anywhere' => false, 'path' => [self::P_TOWN, self::P_OISTINS]]);
        $this->assertCount(1, $noStops->publishProblems());
    }

    // ---------------------------------------------------------------- route learner

    private function mapper(): User
    {
        $u = $this->makeUser('driver');
        PsvMapper::query()->create(['user_id' => $u->id]);

        return $u;
    }

    /** Fixes along a straight road, one every 5 seconds, about 55 m apart. */
    private function fixes(int $from, int $count): array
    {
        $out = [];
        for ($i = $from; $i < $from + $count; $i++) {
            $out[] = ['lat' => 13.0970, 'lng' => -59.6150 + $i * 0.0005, 't' => 1_800_000_000 + $i * 5, 'accuracy' => 6];
        }

        return $out;
    }

    public function test_learner_is_hidden_from_everyone_else(): void
    {
        $driver = $this->makeUser('driver');
        $this->actingAs($driver)->getJson('/api/v1/psv/learner')->assertOk()->assertJsonPath('enabled', false)->assertJsonPath('recording', null);
        $this->actingAs($driver)->postJson('/api/v1/psv/learner/recordings', [])->assertStatus(403);
    }

    public function test_learner_works_while_psv_is_off_for_riders(): void
    {
        Features::put('psv', false);
        $this->actingAs($this->mapper())->postJson('/api/v1/psv/learner/recordings', ['number' => '11'])->assertOk()->assertJsonPath('status', 'recording');
    }

    public function test_recording_a_drive(): void
    {
        $mapper = $this->mapper();
        $as = fn () => $this->actingAs($mapper);
        $as()->getJson('/api/v1/psv/learner')->assertOk()->assertJsonPath('enabled', true)->assertJsonPath('operators.zr', 'ZR van');

        $id = $as()->postJson('/api/v1/psv/learner/recordings', ['operator' => 'zr', 'number' => '11', 'name' => 'Bridgetown – Oistins', 'direction' => 'To Oistins'])
            ->assertOk()->assertJsonPath('point_count', 0)->json('id');
        $as()->getJson('/api/v1/psv/learner')->assertJsonPath('recording.id', $id);

        $url = "/api/v1/psv/learner/recordings/{$id}";
        $as()->postJson("{$url}/points", ['offset' => 0, 'points' => $this->fixes(0, 20)])->assertOk()->assertJsonPath('point_count', 20);
        // The phone retries a batch it wasn't sure arrived, overlapping what the server already has.
        $as()->postJson("{$url}/points", ['offset' => 10, 'points' => $this->fixes(10, 20)])->assertOk()->assertJsonPath('point_count', 30);
        $as()->postJson("{$url}/points", ['offset' => 10, 'points' => $this->fixes(10, 20)])->assertOk()->assertJsonPath('point_count', 30);

        $as()->postJson("{$url}/stops", ['lat' => 13.0970, 'lng' => -59.6100, 'name' => 'Bay Street'])->assertOk()->assertJsonCount(1, 'stops');
        $as()->postJson("{$url}/stops", ['lat' => 13.0, 'lng' => -59.0])->assertOk()->assertJsonCount(2, 'stops');
        $as()->deleteJson("{$url}/stops/last")->assertOk()->assertJsonCount(1, 'stops');
        $as()->postJson("{$url}/stops", ['lat' => 13.0970, 'lng' => -59.6140])->assertOk();

        $done = $as()->postJson("{$url}/finish")->assertOk()->assertJsonPath('status', 'finished')->json();
        $this->assertGreaterThan(1500, $done['distance_m']);
        $this->assertLessThan(1650, $done['distance_m']);
        $as()->postJson("{$url}/points", ['offset' => 30, 'points' => $this->fixes(30, 5)])->assertStatus(409);
        $as()->getJson('/api/v1/psv/learner')->assertJsonPath('recording', null);

        // Someone else can't touch it.
        $this->actingAs($this->mapper())->postJson("{$url}/finish")->assertNotFound();

        // An admin turns it into a draft route: a clean line, stops in travel order, the speed it was driven at.
        $rec = PsvRecording::query()->where('public_id', $id)->first();
        $route = $rec->toRoute();
        $this->assertSame('draft', $route->status);
        $this->assertSame('11', $route->number);
        $this->assertCount(2, $route->path, 'a straight road needs only its two ends');
        $this->assertEqualsWithDelta($done['distance_m'], $route->length_m, 20);
        $this->assertSame(['Stop 2', 'Bay Street'], $route->stops->pluck('name')->all());
        $this->assertEqualsWithDelta(39.0, $route->speed_kmh, 2.0);
        $this->assertSame([], $route->publishProblems());

        $as()->postJson("{$url}/discard")->assertStatus(422); // already used for a route
    }

    public function test_starting_again_closes_the_open_recording(): void
    {
        $mapper = $this->mapper();
        $first = $this->actingAs($mapper)->postJson('/api/v1/psv/learner/recordings', [])->json('id');
        $second = $this->actingAs($mapper)->postJson('/api/v1/psv/learner/recordings', [])->json('id');
        $this->assertNotSame($first, $second);
        $this->assertSame('finished', PsvRecording::query()->where('public_id', $first)->value('status'));
        $this->actingAs($mapper)->postJson("/api/v1/psv/learner/recordings/{$second}/discard")->assertOk()->assertJsonPath('status', 'discarded');
    }

    public function test_bad_fixes_are_cleaned_out_of_the_line(): void
    {
        $fixes = [[13.1, -59.62, 0, 5], [13.1, -59.62001, 1, 5], [13.1, -59.6195, 10, 5], [13.5, -59.0, 11, 5], [13.1, -59.619, 20, 80], [13.1, -59.6185, 30, 5]];
        $this->assertSame([[13.1, -59.62], [13.1, -59.6185]], PsvGeometry::fromFixes($fixes));
    }
}
