<?php

namespace Tests\Feature;

use App\Filament\Resources\PsvRoutes\Pages\EditPsvRoute;
use App\Models\PsvRoute;
use App\Models\User;
use App\Services\Psv\PsvTbImporter;
use App\Support\Features;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class PsvTbImportTest extends TestCase
{
    use RefreshDatabase;

    private const WEST = [13.10, -59.62];

    private const MID = [13.10, -59.59];

    private const EAST = [13.10, -59.56];

    private User $rider;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->rider = $this->makeUser('rider');
        Features::put('psv', true);
    }

    private function encode(array $points): string
    {
        $out = '';
        $prev = [0, 0];
        foreach ($points as $p) {
            foreach ([0, 1] as $i) {
                $v = (int) round($p[$i] * 1e5);
                $d = $v - $prev[$i];
                $prev[$i] = $v;
                $d = $d < 0 ? ~($d << 1) : ($d << 1);
                while ($d >= 0x20) {
                    $out .= chr((0x20 | ($d & 0x1F)) + 63);
                    $d >>= 5;
                }
                $out .= chr($d + 63);
            }
        }

        return $out;
    }

    /** The Board's file, in the layout its route map serves. */
    private function data(): array
    {
        $trip = fn (int $start, ?int $pattern) => ['bid' => null, 'u' => null, 'ptrn' => $pattern, 'tm' => 1, 'id' => $start, 't' => [$start, $start + 300, $start + 600]];

        return [
            'tp' => [['f' => 1, 'n' => 'BUS', 'c' => '#32a754', 't' => null]],
            'patterns' => [
                ['id' => 2742, 'n' => 'Monday - Friday', 'w' => 63], ['id' => 2743, 'n' => 'Saturday', 'w' => 32],
                ['id' => 2744, 'n' => 'Sunday', 'w' => 64], ['id' => 2741, 'n' => 'Every day', 'w' => 127],
            ],
            'stops' => [
                ['tp' => 1, 'id' => 1, 'n' => 'West Terminal', 'p' => [['y' => 13.10, 'x' => -59.62, 'r' => 40]]],
                // Drawn as an area: its middle is used.
                ['tp' => 1, 'id' => 2, 'n' => 'Midway', 'p' => [['y' => 13.0999, 'x' => -59.5901, 'r' => 40], ['y' => 13.1001, 'x' => -59.5899, 'r' => 40]]],
                ['tp' => 1, 'id' => 3, 'n' => 'East Terminal', 'p' => [['y' => 13.10, 'x' => -59.56, 'r' => 40]]],
            ],
            'routes' => [
                ['tp' => 1, 'id' => 501, 'a' => true, 'n' => '27', 'd' => 'West Terminal towards  East Terminal', 's' => [1, 2, 3],
                    'path' => $this->encode([self::WEST, self::MID, self::EAST]),
                    'tt' => [$trip(0, null), $trip(25200, 2742), $trip(21600, 2742), $trip(28800, 2743), $trip(86700, 2744)]],
                ['tp' => 1, 'id' => 502, 'a' => true, 'n' => '27-R', 'd' => 'East Terminal to West Terminal via Midway', 's' => [3, 2, 1],
                    'path' => $this->encode([self::EAST, self::MID, self::WEST]), 'tt' => [$trip(0, null)]],
                ['tp' => 1, 'id' => 503, 'a' => true, 'n' => 'SCH  101', 'd' => '', 's' => [1, 3],
                    'path' => $this->encode([self::WEST, self::EAST]), 'tt' => []],
            ],
        ];
    }

    private function fakeBoard(?array $data = null): void
    {
        Http::fake(['nimbus.wialon.com/api/locator/*' => Http::response($data ?? $this->data())]);
    }

    public function test_reads_routes_stops_and_timetables(): void
    {
        $routes = collect(PsvTbImporter::routes($this->data()))->keyBy('ref');

        $r = $routes['tb:501'];
        $this->assertSame(['27', 'West Terminal – East Terminal', 'To East Terminal', false], [$r['number'], $r['name'], $r['direction'], $r['school']]);
        $this->assertEqualsWithDelta(self::WEST, $r['path'][0], 0.00001);
        $this->assertEqualsWithDelta(self::EAST, collect($r['path'])->last(), 0.00001);
        $this->assertSame(['West Terminal', 'Midway', 'East Terminal'], array_column($r['stops'], 'name'));
        $this->assertSame([0, 300, 600], array_column($r['stops'], 'time_s'));
        $this->assertEqualsWithDelta(-59.59, $r['stops'][1]['lng'], 0.00001);
        // "Monday - Friday" means Monday to Friday, whatever its day bits say; the trip with no pattern is a template.
        $this->assertSame([21600, 25200], $r['timetable'][1]);
        $this->assertSame([21600, 25200], $r['timetable'][5]);
        $this->assertSame([28800], $r['timetable'][6]);
        $this->assertSame([86700], $r['timetable'][7]);
        $this->assertSame(4, $r['trips']);

        // The way back: "-R" is dropped from the number; no departures in the data.
        $this->assertSame(['27', 'East Terminal – West Terminal via Midway', 'To West Terminal', []], [$routes['tb:502']['number'], $routes['tb:502']['name'], $routes['tb:502']['direction'], $routes['tb:502']['timetable']]);
        $this->assertSame(['SCH 101', 'Route SCH 101', null, true], [$routes['tb:503']['number'], $routes['tb:503']['name'], $routes['tb:503']['direction'], $routes['tb:503']['school']]);

        $this->assertSame([1, 2, 3, 4, 5, 6], PsvTbImporter::days(['n' => 'Monday to Saturday', 'w' => 63]));
        $this->assertSame([6, 7], PsvTbImporter::days(['n' => 'Saturday and Sunday', 'w' => 96]));
        $this->assertSame('1A1-1', PsvTbImporter::number('1A1-1R'));
    }

    public function test_a_check_run_saves_nothing(): void
    {
        $this->fakeBoard();
        $this->artisan('bentorm:psv-import-tb')->expectsOutputToContain('Nothing was saved')->assertSuccessful();
        $this->assertSame(0, PsvRoute::query()->count());
    }

    public function test_imports_and_publishes_bus_routes_without_the_school_services(): void
    {
        $this->fakeBoard();
        $this->artisan('bentorm:psv-import-tb', ['--publish' => true, '--fare' => '3.5'])
            ->expectsOutputToContain('Published 2 routes; 0 kept as drafts')->assertSuccessful();

        $this->assertSame(2, PsvRoute::query()->count());
        $r = PsvRoute::query()->where('source_ref', 'tb:501')->with('stops')->firstOrFail();
        $this->assertSame(['transport_board', '27', 'published', false, '3.50'], [$r->operator, $r->number, $r->status, $r->hail_anywhere, $r->fare]);
        $this->assertEqualsWithDelta(6504, $r->length_m, 30);
        $this->assertSame(['West Terminal', 'Midway', 'East Terminal'], $r->stops->pluck('name')->all());
        $this->assertSame([0, 300, 600], $r->stops->pluck('time_s')->all());
        $this->assertSame(0, $r->stops[0]->offset_m);
        $this->assertEqualsWithDelta($r->length_m / 2, $r->stops[1]->offset_m, 30);
        $this->assertEqualsWithDelta($r->length_m, $r->stops[2]->offset_m, 2);
        $this->assertSame(['06:00:00', '00:05:00'], [substr((string) $r->first_departure, 0, 8), substr((string) $r->last_departure, 0, 8)]);
        $this->assertEqualsWithDelta(39.0, $r->speed_kmh, 0.5);
        $this->assertNull($r->headway_minutes);
        $this->assertSame([
            ['days' => 'Mon – Fri', 'times' => ['06:00', '07:00']], ['days' => 'Sat', 'times' => ['08:00']], ['days' => 'Sun', 'times' => ['00:05']],
        ], $r->timetableGroups());

        // Again: nothing new. With --refresh the Board's data replaces line, stops and timetable, not our fare or status.
        $r->update(['fare' => 4]);
        $this->artisan('bentorm:psv-import-tb', ['--publish' => true])->expectsOutputToContain('Created 0; updated 0; left 2')->assertSuccessful();
        $changed = $this->data();
        $changed['routes'][0]['d'] = 'West Terminal towards New Town';
        $changed['routes'][0]['tt'] = [['ptrn' => 2741, 't' => [36000, 36300, 36900], 'id' => 9]];
        $this->fakeBoardAgain($changed);
        $this->artisan('bentorm:psv-import-tb', ['--refresh' => true, '--schools' => true])->expectsOutputToContain('Created 1; updated 2')->assertSuccessful();
        $r = $r->fresh('stops');
        $this->assertSame(['West Terminal – New Town', 'To New Town', '4.00', 'published'], [$r->name, $r->direction, $r->fare, $r->status]);
        $this->assertSame([['days' => 'Mon – Sun', 'times' => ['10:00']]], $r->timetableGroups());
        $this->assertSame([0, 300, 900], $r->stops->pluck('time_s')->all());
        $this->assertSame('draft', PsvRoute::query()->where('source_ref', 'tb:503')->value('status'));
    }

    private function fakeBoardAgain(array $data): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        $this->fakeBoard($data);
    }

    private function plan(array $from, array $to): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->rider)->postJson('/api/v1/psv/plan', ['from' => ['lat' => $from[0], 'lng' => $from[1]], 'to' => ['lat' => $to[0], 'lng' => $to[1]]]);
    }

    public function test_journeys_on_a_bus_are_timed_from_its_timetable(): void
    {
        $this->fakeBoard();
        $this->artisan('bentorm:psv-import-tb', ['--publish' => true, '--route' => '27', '--limit' => 1])->assertSuccessful();

        // Monday 05:50 at the first stop: the 06:00 leaves in ten minutes and takes ten to the far end.
        Carbon::setTestNow(Carbon::parse('2026-12-07 05:50:00', 'America/Barbados'));
        $o = $this->plan(self::WEST, self::EAST)->assertOk()->assertJsonCount(1, 'options')->json('options.0');
        $this->assertTrue($o['running']);
        $this->assertSame(20, $o['minutes']);
        $ride = $o['legs'][1];
        $this->assertSame(['06:00', 10, 10, 'West Terminal', 'East Terminal'], [$ride['departs_at'], $ride['wait_minutes'], $ride['minutes'], $ride['board']['name'], $ride['alight']['name']]);
        $this->assertTrue($ride['route']['scheduled']);

        // 06:01 at the middle stop: the 06:00 is due there at 06:05.
        Carbon::setTestNow(Carbon::parse('2026-12-07 06:01:00', 'America/Barbados'));
        $ride = $this->plan(self::MID, self::EAST)->assertOk()->json('options.0.legs.1');
        $this->assertSame(['06:05', 4, 5], [$ride['departs_at'], $ride['wait_minutes'], $ride['minutes']]);

        // 07:30: the last bus of the day has gone. It is shown as not running, with when the next one is due.
        Carbon::setTestNow(Carbon::parse('2026-12-07 07:30:00', 'America/Barbados'));
        $o = $this->plan(self::WEST, self::EAST)->assertOk()->json('options.0');
        $this->assertFalse($o['running']);
        $this->assertSame('06:00', $o['legs'][1]['departs_at']);

        // Sunday's 00:05 runs just after midnight on Monday morning.
        Carbon::setTestNow(Carbon::parse('2026-12-07 00:01:00', 'America/Barbados'));
        $o = $this->plan(self::WEST, self::EAST)->assertOk()->json('options.0');
        $this->assertSame([true, '00:05', 4], [$o['running'], $o['legs'][1]['departs_at'], $o['legs'][1]['wait_minutes']]);
        Carbon::setTestNow();

        // The route page carries the timetable.
        $id = PsvRoute::query()->where('source_ref', 'tb:501')->value('public_id');
        $this->actingAs($this->rider)->getJson("/api/v1/psv/routes/{$id}")->assertOk()
            ->assertJsonPath('scheduled', true)->assertJsonPath('timetable.0.days', 'Mon – Fri')->assertJsonPath('timetable.0.times', ['06:00', '07:00']);
    }

    public function test_an_admin_can_open_and_save_an_imported_route_without_losing_its_times(): void
    {
        $this->fakeBoard();
        $this->artisan('bentorm:psv-import-tb', ['--save' => true])->assertSuccessful();
        $route = PsvRoute::query()->where('source_ref', 'tb:501')->with('stops')->firstOrFail();
        $this->actingAs($this->makeUser('admin'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        Livewire::test(EditPsvRoute::class, ['record' => $route->public_id])
            ->assertFormSet(fn (array $state) => $this->assertStringContainsString('Mon – Fri: 06:00  07:00', $state['timetable_text']) ?? true)
            ->fillForm(['fare' => 4])->call('save')->assertHasNoFormErrors();
        $route = $route->fresh('stops');
        $this->assertSame('4.00', $route->fare);
        $this->assertSame([0, 300, 600], $route->stops->pluck('time_s')->all());
        $this->assertSame([21600, 25200], $route->timetable[1]);
    }
}
