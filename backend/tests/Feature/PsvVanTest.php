<?php

namespace Tests\Feature;

use App\Models\DocumentType;
use App\Models\Fleet;
use App\Models\FleetDriver;
use App\Models\PsvAlert;
use App\Models\PsvDuty;
use App\Models\PsvRoute;
use App\Models\PsvVan;
use App\Models\ServiceArea;
use App\Models\User;
use App\Services\Psv\PsvVanService;
use App\Support\Features;
use App\Support\PsvGeometry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Van tracking: fleet vans, going on duty, live position and direction, alerts, what riders see, ratings. */
class PsvVanTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = [[13.0970, -59.6150], [13.0800, -59.5800], [13.0660, -59.5330]];

    private ServiceArea $bb;

    private Fleet $fleet;

    private User $owner;

    private User $rider;

    private PsvRoute $out;

    private PsvRoute $back;

    private PsvVan $van;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->bb = $this->seedReference();
        DocumentType::query()->update(['is_required' => false]);
        Features::put('psv', true);
        $this->rider = $this->makeUser('rider');
        $this->owner = $this->makeUser('rider', ['name' => 'Olive Owner']);
        $this->fleet = Fleet::query()->create(['name' => 'South Coast Vans', 'phone' => '+12465550999', 'service_area_id' => $this->bb->id]);
        $this->fleet->forceFill(['status' => 'approved', 'approved_at' => now()])->save();
        $this->fleet->users()->attach($this->owner->id, ['role' => 'owner']);
        $base = ['operator' => 'zr', 'number' => '11', 'name' => 'Bridgetown – Oistins', 'fare' => 3.50, 'headway_minutes' => 10, 'status' => 'published'];
        $this->out = PsvRoute::query()->create($base + ['direction' => 'To Oistins', 'path' => self::PATH]);
        $this->back = PsvRoute::query()->create($base + ['direction' => 'To Bridgetown', 'path' => array_reverse(self::PATH)]);
        $this->van = $this->makeVan('ZR 123');
    }

    private function makeVan(string $plate, string $status = 'approved'): PsvVan
    {
        $van = PsvVan::query()->create(['fleet_id' => $this->fleet->id, 'operator' => 'zr', 'number' => '11', 'plate' => $plate]);
        $van->forceFill(['status' => $status])->save();

        return $van;
    }

    /** An approved driver who has joined the fleet and been given the vans. */
    private function driver(string $name = 'Mark', ?array $vans = null): User
    {
        $d = $this->makeApprovedDriver($this->bb);
        $d->forceFill(['name' => $name])->save();
        $d->driverProfile->forceFill(['is_online' => false])->save();
        $fd = FleetDriver::query()->create(['fleet_id' => $this->fleet->id, 'driver_id' => $d->id, 'phone' => $d->phone, 'status' => FleetDriver::ACTIVE]);
        $fd->vans()->sync(collect($vans ?? [$this->van])->pluck('id'));

        return $d->fresh();
    }

    /** The point a share of the way along the outbound line. @return array{0: float, 1: float} */
    private function at(float $share): array
    {
        $cum = PsvGeometry::cumulative(self::PATH);

        return PsvGeometry::at(self::PATH, $cum, $share * end($cum));
    }

    private function ping(User $driver, array $at, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($driver, 'sanctum')->postJson('/api/v1/psv/duty/points', ['points' => [$extra + ['lat' => $at[0], 'lng' => $at[1], 't' => now()->timestamp, 'accuracy' => 8]]]);
    }

    private function onDuty(User $driver, ?PsvVan $van = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($driver, 'sanctum')->postJson('/api/v1/psv/duty', ['van' => ($van ?? $this->van)->public_id]);
    }

    public function test_a_driver_goes_on_duty_and_riders_see_the_van_on_its_route_in_the_direction_it_is_going(): void
    {
        $mark = $this->driver();
        $this->actingAs($mark, 'sanctum')->getJson('/api/v1/psv/duty')->assertOk()
            ->assertJsonPath('vans.0.plate', 'ZR123')->assertJsonPath('vans.0.line', 'ZR 11')->assertJsonPath('vans.0.blocked', null)->assertJsonPath('duty', null);

        $this->onDuty($mark)->assertOk()->assertJsonPath('duty.van.plate', 'ZR123')->assertJsonCount(2, 'duty.routes');
        // Nothing to show riders until the phone has said where the van is.
        $this->actingAs($this->rider)->getJson('/api/v1/psv/vans')->assertOk()->assertJsonCount(0, 'vans');

        $this->ping($mark, $this->at(0.20))->assertOk();
        $this->travel(20)->seconds();
        $this->ping($mark, $this->at(0.24))->assertOk()->assertJsonPath('duty.route.direction', 'To Oistins');

        $this->actingAs($this->rider)->getJson('/api/v1/psv/vans?route='.$this->out->public_id)->assertOk()
            ->assertJsonCount(1, 'vans')->assertJsonPath('vans.0.plate', 'ZR123')->assertJsonPath('vans.0.direction', 'To Oistins')
            ->assertJsonPath('vans.0.route', $this->out->public_id)->assertJsonMissingPath('vans.0.driver');

        // It turns round at the end and comes back: now it is on the other direction.
        $this->travel(20)->seconds();
        $this->ping($mark, $this->at(0.20))->assertOk()->assertJsonPath('duty.route.direction', 'To Bridgetown');

        $this->actingAs($mark, 'sanctum')->postJson('/api/v1/psv/duty/end')->assertOk()->assertJsonPath('duty', null);
        $this->actingAs($this->rider)->getJson('/api/v1/psv/vans')->assertOk()->assertJsonCount(0, 'vans');
        $this->assertSame('driver', PsvDuty::query()->first()->ended_reason);
    }

    public function test_one_driver_in_a_van_at_a_time_and_only_vans_that_may_go_out(): void
    {
        $mark = $this->driver('Mark');
        $jo = $this->driver('Jo');
        $pending = $this->makeVan('ZR 500', 'pending');
        $stranger = $this->makeApprovedDriver($this->bb);
        $stranger->driverProfile->forceFill(['is_online' => false])->save();

        $this->onDuty($mark)->assertOk();
        $this->onDuty($jo)->assertStatus(409)->assertJsonFragment(['message' => 'ZR123 is on the road with Mark. They need to go off duty first.']);
        $this->actingAs($jo, 'sanctum')->getJson('/api/v1/psv/duty')->assertJsonPath('vans.0.blocked', 'On the road with Mark');
        $this->onDuty($stranger)->assertStatus(403);

        $this->fleet->drivers()->where('driver_id', $jo->id)->first()->vans()->attach($pending->id);
        $this->onDuty($jo, $pending)->assertStatus(409);

        // A driver who is online for taxi rides goes offline first.
        $this->actingAs($mark, 'sanctum')->postJson('/api/v1/psv/duty/end')->assertOk();
        $jo->driverProfile->forceFill(['is_online' => true])->save();
        $this->onDuty($jo->fresh())->assertStatus(409);
        $jo->driverProfile->forceFill(['is_online' => false])->save();
        $this->onDuty($jo->fresh())->assertOk();

        // Riders are not drivers.
        $this->actingAs($this->rider)->getJson('/api/v1/psv/duty')->assertStatus(403);
    }

    public function test_speeding_raises_an_alert_for_the_owner_and_clears_when_the_van_slows(): void
    {
        Features::put('psv.speed_limit_kmh', 60);
        $mark = $this->driver();
        $this->onDuty($mark)->assertOk();

        $this->ping($mark, $this->at(0.10), ['speed' => 15.0])->assertJsonPath('duty.speeding', false)->assertJsonPath('duty.speed_limit_kmh', 60); // 54 km/h
        $this->travel(10)->seconds();
        // A poor fix is not trusted for an alert.
        $this->ping($mark, $this->at(0.11), ['speed' => 30.0, 'accuracy' => 90])->assertJsonPath('duty.speeding', false);
        $this->travel(10)->seconds();
        $this->ping($mark, $this->at(0.12), ['speed' => 20.0])->assertJsonPath('duty.speeding', true); // 72 km/h
        $this->travel(10)->seconds();
        $this->ping($mark, $this->at(0.13), ['speed' => 25.0])->assertJsonPath('duty.speeding', true); // 90 km/h: same alert, higher peak
        $this->assertSame(1, PsvAlert::query()->count());
        $alert = PsvAlert::query()->first();
        $this->assertSame(PsvAlert::SPEEDING, $alert->type);
        $this->assertEqualsWithDelta(90.0, $alert->peak, 0.1);
        $this->assertSame($this->fleet->id, $alert->fleet_id);
        $this->assertSame('90 km/h (limit 60)', $alert->summary());
        $this->assertNull($alert->ended_at);

        $this->travel(10)->seconds();
        $this->ping($mark, $this->at(0.14), ['speed' => 10.0])->assertJsonPath('duty.speeding', false);
        $this->assertNotNull($alert->fresh()->ended_at);
    }

    public function test_leaving_the_route_for_a_while_raises_an_alert(): void
    {
        Features::put('psv.off_route_m', 300);
        Features::put('psv.off_route_seconds', 60);
        $mark = $this->driver();
        $this->onDuty($mark)->assertOk();
        $on = $this->at(0.30);
        $off = [$on[0] + 0.0090, $on[1]]; // about 1 km north of the line

        $this->ping($mark, $on)->assertJsonPath('duty.off_route', false);
        $this->travel(20)->seconds();
        $this->ping($mark, $off)->assertJsonPath('duty.off_route', false); // just left: not yet
        $this->travel(70)->seconds();
        $this->ping($mark, $off)->assertJsonPath('duty.off_route', true);
        $alert = PsvAlert::query()->where('type', PsvAlert::OFF_ROUTE)->firstOrFail();
        $this->assertGreaterThan(800, $alert->peak);

        $this->travel(20)->seconds();
        $this->ping($mark, $on)->assertJsonPath('duty.off_route', false);
        $this->assertNotNull($alert->fresh()->ended_at);
    }

    public function test_a_rider_near_the_van_rates_it_once_a_day(): void
    {
        $mark = $this->driver();
        $this->onDuty($mark)->assertOk();
        $here = $this->at(0.40);
        $this->ping($mark, $here)->assertOk();
        $url = "/api/v1/psv/vans/{$this->van->public_id}/rate";

        // Across town: no.
        $this->actingAs($this->rider)->postJson($url, ['score' => 5, 'lat' => $here[0] + 0.02, 'lng' => $here[1]])->assertStatus(422);
        $this->actingAs($this->rider)->postJson($url, ['score' => 4, 'comment' => ' Clean van ', 'lat' => $here[0] + 0.0005, 'lng' => $here[1]])
            ->assertOk()->assertJsonPath('rating_count', 1)->assertJsonPath('rating', 4.0);
        $this->actingAs($this->rider)->postJson($url, ['score' => 1, 'lat' => $here[0], 'lng' => $here[1]])->assertStatus(422);

        $other = $this->makeUser('rider');
        $this->actingAs($other)->postJson($url, ['score' => 5, 'lat' => $here[0], 'lng' => $here[1]])->assertOk()->assertJsonPath('rating_count', 2)->assertJsonPath('rating', 4.5);
        $rating = $this->van->ratings()->first();
        $this->assertSame('Clean van', $rating->comment);
        $this->assertSame($mark->id, $rating->driver_id);
        $this->actingAs($this->rider)->getJson('/api/v1/psv/vans')->assertJsonPath('vans.0.rating', 4.5)->assertJsonPath('vans.0.rating_count', 2);

        // Next day the same rider may rate again.
        $this->travel(1)->days();
        $this->ping($mark, $here)->assertOk();
        $this->actingAs($this->rider)->postJson($url, ['score' => 3, 'lat' => $here[0], 'lng' => $here[1]])->assertOk()->assertJsonPath('rating_count', 3);

        // A van that is not on the road can't be rated.
        $this->actingAs($mark, 'sanctum')->postJson('/api/v1/psv/duty/end')->assertOk();
        $this->actingAs($other)->postJson($url, ['score' => 5, 'lat' => $here[0], 'lng' => $here[1]])->assertStatus(422);
    }

    public function test_the_journey_planner_says_which_van_is_coming_and_how_long(): void
    {
        $mark = $this->driver();
        $this->onDuty($mark)->assertOk();
        $this->ping($mark, $this->at(0.10))->assertOk();
        $this->travel(15)->seconds();
        $this->ping($mark, $this->at(0.12))->assertOk()->assertJsonPath('duty.route.direction', 'To Oistins');

        $from = $this->at(0.50);
        $to = $this->at(0.95);
        $plan = $this->actingAs($this->rider)->postJson('/api/v1/psv/plan', ['from' => ['lat' => $from[0], 'lng' => $from[1]], 'to' => ['lat' => $to[0], 'lng' => $to[1]]])->assertOk()->json();
        $ride = collect($plan['options'][0]['legs'])->firstWhere('type', 'ride');
        $this->assertSame('ZR123', $ride['live']['van']['plate']);
        $this->assertGreaterThan(2000, $ride['live']['away_m']);
        $this->assertGreaterThanOrEqual(1, $ride['live']['eta_minutes']);
        $this->assertLessThanOrEqual($ride['live']['eta_minutes'], $ride['wait_minutes']);

        // A van that has already gone past is not offered.
        $this->travel(15)->seconds();
        $this->ping($mark, $this->at(0.70))->assertOk();
        $plan = $this->actingAs($this->rider)->postJson('/api/v1/psv/plan', ['from' => ['lat' => $from[0], 'lng' => $from[1]], 'to' => ['lat' => $to[0], 'lng' => $to[1]]])->assertOk()->json();
        $this->assertArrayNotHasKey('live', collect($plan['options'][0]['legs'])->firstWhere('type', 'ride'));

        // With live vans switched off the plan is as before.
        Features::put('psv.vans', false);
        $this->actingAs($this->rider)->getJson('/api/v1/psv/vans')->assertOk()->assertJsonCount(0, 'vans');
    }

    public function test_a_quiet_van_is_taken_off_duty_and_losing_the_van_ends_the_duty(): void
    {
        Features::put('psv.van_quiet_minutes', 15);
        $mark = $this->driver();
        $this->onDuty($mark)->assertOk();
        $this->ping($mark, $this->at(0.30))->assertOk();
        $svc = app(PsvVanService::class);

        $this->travel(5)->minutes();
        $this->assertSame(0, $svc->endQuiet());
        // Still on duty, but too old to show riders.
        $this->actingAs($this->rider)->getJson('/api/v1/psv/vans')->assertJsonCount(0, 'vans');
        $this->travel(11)->minutes();
        $this->assertSame(1, $svc->endQuiet());
        $this->assertSame('quiet', PsvDuty::query()->first()->ended_reason);
        $this->ping($mark, $this->at(0.31))->assertStatus(409);

        // The owner takes the van away from a driver who is out in it.
        $this->onDuty($mark)->assertOk();
        $svc->setVans($this->fleet->drivers()->where('driver_id', $mark->id)->first(), []);
        $this->assertSame('owner', PsvDuty::query()->latest('id')->first()->ended_reason);
        $this->actingAs($mark, 'sanctum')->getJson('/api/v1/psv/duty')->assertJsonCount(0, 'vans')->assertJsonPath('duty', null);
    }

    public function test_an_invitation_says_which_vans_are_offered_and_accepting_gives_the_driver_the_van(): void
    {
        $d = $this->makeApprovedDriver($this->bb);
        $d->driverProfile->forceFill(['is_online' => false])->save();
        // Invited by phone, before the driver has anything to do with the fleet.
        $fd = FleetDriver::query()->create(['fleet_id' => $this->fleet->id, 'phone' => $d->phone, 'status' => FleetDriver::INVITED]);
        app(PsvVanService::class)->setVans($fd, [$this->van->id]);

        $this->actingAs($d, 'sanctum')->getJson('/api/v1/driver/fleet-invites')->assertOk()
            ->assertJsonPath('invites.0.fleet.name', 'South Coast Vans')->assertJsonCount(0, 'invites.0.vehicles')
            ->assertJsonPath('invites.0.vans.0.plate', 'ZR123')->assertJsonPath('invites.0.vans.0.line', 'ZR 11');
        // Not theirs until they accept.
        $this->actingAs($d, 'sanctum')->getJson('/api/v1/psv/duty')->assertJsonCount(0, 'vans');

        $this->actingAs($d, 'sanctum')->postJson("/api/v1/driver/fleet-invites/{$fd->id}/accept")->assertOk();
        $this->actingAs($d, 'sanctum')->getJson('/api/v1/psv/duty')->assertJsonCount(1, 'vans')->assertJsonPath('vans.0.plate', 'ZR123')->assertJsonPath('vans.0.blocked', null);
        $this->onDuty($d->fresh())->assertOk();
    }

    public function test_the_vans_trail_is_kept_and_an_alert_shows_its_stretch_on_a_map(): void
    {
        Features::put('psv.off_route_m', 300);
        Features::put('psv.off_route_seconds', 60);
        $mark = $this->driver();
        $this->onDuty($mark)->assertOk();
        $duty = PsvDuty::query()->firstOrFail();
        $svc = app(PsvVanService::class);

        // On the route, a reading every 5 seconds: the trail keeps one every 10.
        foreach ([0.300, 0.302, 0.304, 0.306, 0.308] as $share) {
            $this->ping($mark, $this->at($share), ['speed' => 8.0])->assertOk();
            $this->travel(5)->seconds();
        }
        $this->assertCount(3, $svc->trail($duty));

        // It leaves the route: every reading is kept from then on.
        $on = $this->at(0.31);
        foreach ([0.003, 0.006, 0.009, 0.009, 0.009, 0.009, 0.009, 0.009, 0.009, 0.009, 0.009, 0.009, 0.009, 0.009] as $north) {
            $this->ping($mark, [$on[0] + $north, $on[1]], ['speed' => 8.0])->assertOk();
            $this->travel(5)->seconds();
        }
        $alert = PsvAlert::query()->where('type', PsvAlert::OFF_ROUTE)->firstOrFail();
        $this->ping($mark, $on, ['speed' => 8.0])->assertJsonPath('duty.off_route', false);
        $this->assertNotNull($alert->fresh()->ended_at);
        $this->assertCount(3 + 14 + 1, $svc->trail($duty), 'every point while off the route, and the one that brings it back');

        $stretch = $svc->alertTrail($alert->fresh());
        $this->assertGreaterThanOrEqual(15, count($stretch), 'the alert, with the lead-up to it');
        $this->assertEqualsWithDelta($on[0], end($stretch)[0], 0.00001);
        $this->assertSame(8.0 * 3.6, $stretch[0][3]);

        // The owner opens the alert on a map; another fleet's owner and a rider can't; the whole duty is for admins.
        $url = "/van-alerts/{$alert->id}/map";
        $this->actingAs($this->owner, 'web')->get($url)->assertOk()->assertSee('Off route · ZR 11 · ZR123')->assertSee('Off the route')->assertSee((string) $stretch[0][2]);
        $this->actingAs($this->rider, 'web')->get($url)->assertForbidden();
        $this->actingAs($this->owner, 'web')->get("/van-duties/{$duty->public_id}/map")->assertForbidden();
        $admin = $this->makeUser('admin');
        $this->actingAs($admin, 'web')->get($url)->assertOk();
        $this->actingAs($admin, 'web')->get("/van-duties/{$duty->public_id}/map")->assertOk()->assertSee('South Coast Vans')->assertSee('Top speed');

        // After the days set in App features the trail goes, but the alert keeps its stretch.
        Features::put('psv.trail_days', 30);
        $this->travel(29)->days();
        $this->assertSame(0, $svc->pruneTrails());
        $this->travel(2)->days();
        $this->assertSame(18, $svc->pruneTrails());
        $this->assertCount(0, $svc->trail($duty));
        $this->assertSame(count($stretch), count($svc->alertTrail($alert->fresh())));
        $this->actingAs($this->owner, 'web')->get($url)->assertOk()->assertSee((string) $stretch[0][2]);
    }
}
