<?php

namespace Tests\Feature;

use App\Filament\Resources\PsvRoutes\Pages\ListPsvRoutes;
use App\Models\PsvRoute;
use App\Services\Psv\PsvRouteDrafter;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class PsvRouteDrafterTest extends TestCase
{
    use RefreshDatabase;

    /** The Transport Authority's text for route taxi 10, typos and all. */
    private const ROUTE_10 = '. River Route Taxi Terminal to Newton via Nursery Drive, turn right onto Constitution Road,u turn at Mencea Cox rounderbout, left turn ont River Road, Lower Collymore Rock, Bishop Court Hill, Upper Collymore Rock, Wildey Main Road, Sargeant Village, Vauxhall, Kendal Hill, SIlver Hill, Gall Hill, Lodge Road, Newton, return via same route to Lower Collymore Rock Road, River Road, right turn onto John Beckles Drive, left turn onto Constitutuion Road, left turn onto Nursery Drive';

    private const TEXT = 'Start Terminal to End Terminal via Mid Road, turn left onto Side Village, Nowhere Lane, Far Town';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google_maps.server_key' => 'test-key']);
    }

    public function test_reads_the_transport_authority_wording(): void
    {
        $r = PsvRouteDrafter::parse(self::ROUTE_10);
        $this->assertSame(['River Route Taxi Terminal', 'Nursery Drive', 'Constitution Road', 'Mencea Cox rounderbout', 'River Road', 'Lower Collymore Rock',
            'Bishop Court Hill', 'Upper Collymore Rock', 'Wildey Main Road', 'Sargeant Village', 'Vauxhall', 'Kendal Hill', 'SIlver Hill', 'Gall Hill',
            'Lodge Road', 'Newton'], $r['outbound']);
        // Back the same way as far as Lower Collymore Rock, then as written, ending where the way out began.
        $this->assertSame(['Newton', 'Lodge Road', 'Gall Hill', 'SIlver Hill', 'Kendal Hill', 'Vauxhall', 'Sargeant Village', 'Wildey Main Road',
            'Upper Collymore Rock', 'Bishop Court Hill', 'Lower Collymore Rock Road', 'River Road', 'John Beckles Drive', 'Constitutuion Road',
            'Nursery Drive', 'River Route Taxi Terminal'], $r['return']);
    }

    public function test_reads_other_wordings(): void
    {
        $r = PsvRouteDrafter::parse('Bridgetown to Oistins via Bay Street, Hastings, Worthing, returning via the same route');
        $this->assertSame(['Bridgetown', 'Bay Street', 'Hastings', 'Worthing', 'Oistins'], $r['outbound']);
        $this->assertSame(['Oistins', 'Worthing', 'Hastings', 'Bay Street', 'Bridgetown'], $r['return']);

        $r = PsvRouteDrafter::parse('Fairchild Street to Sam Lords Castle via Highway 7, Oistins, return via Highway 6, Six Roads, Fairchild Street');
        $this->assertSame(['Sam Lords Castle', 'Highway 6', 'Six Roads', 'Fairchild Street'], $r['return']);

        $this->assertSame(['Spring Garden Highway', 'Black Rock', 'Holetown'], PsvRouteDrafter::parse('Spring Garden Highway, then Black Rock; Holetown')['outbound']);
        $this->assertSame(['outbound' => [], 'return' => []], PsvRouteDrafter::parse('  '));
    }

    public function test_hooks_and_trips_round_a_block_are_taken_out_of_a_drafted_line(): void
    {
        // Along a main road, up a side road 110 m and back to the same spot, then on.
        $hook = [[13.1000, -59.6200], [13.1000, -59.6100], [13.1010, -59.6100], [13.1000, -59.6100], [13.1000, -59.6000]];
        $this->assertSame([[13.1, -59.62], [13.1, -59.61], [13.1, -59.6]], \App\Support\PsvGeometry::removeSpurs($hook));

        // Off the main road, round a block (about 550 m) and back onto it 110 m further along.
        $block = [[13.1000, -59.6200], [13.1000, -59.6100], [13.0985, -59.6100], [13.0985, -59.6090], [13.1000, -59.6090], [13.1000, -59.6000]];
        $this->assertSame([[13.1, -59.62], [13.1, -59.61], [13.1, -59.609], [13.1, -59.6]], \App\Support\PsvGeometry::cutDetours($block));

        // A real out-and-back into a village (1.1 km each way) is part of the route: left alone.
        $branch = [[13.1000, -59.6200], [13.1000, -59.6100], [13.1100, -59.6100], [13.1000, -59.6100], [13.1000, -59.6000]];
        $this->assertSame($branch, \App\Support\PsvGeometry::cutDetours(\App\Support\PsvGeometry::removeSpurs($branch)));
    }

    public function test_tells_the_road_asked_for_from_a_side_road_with_a_similar_name(): void
    {
        $this->assertTrue(PsvRouteDrafter::sameName('Lower Collymore Rock', 'Lower Collymore Rock Rd, Bridgetown, Saint Michael Barbados'));
        $this->assertTrue(PsvRouteDrafter::sameName('SIlver Hill', 'Silver Hill, Oistins, Christ Church Barbados'));
        $this->assertTrue(PsvRouteDrafter::sameName('Constitutuion Road', 'Constitution Rd, Bridgetown'));
        $this->assertFalse(PsvRouteDrafter::sameName('Sargeant Village', "Sargeant's Village Tenantry Rd, Sargeants, Bridgetown"));
        $this->assertFalse(PsvRouteDrafter::sameName('Mencea Cox rounderbout', 'John Beckles Dr, Bridgetown'));
    }

    // ---------------------------------------------------------------- with Google faked

    /** Google's encoded polyline for [[lat, lng], …]. */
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

    private function fakeGoogle(): void
    {
        $places = [
            'Start Terminal' => [13.10, -59.62], 'Mid Road' => [13.10, -59.60], 'Side Village' => [13.11, -59.59],
            'Far Town' => [13.30, -59.60], 'End Terminal' => [13.10, -59.56],
        ];
        Http::fake([
            'maps.googleapis.com/*' => function (Request $req) use ($places) {
                $name = str_replace(', Barbados', '', (string) $req->data()['address']);
                if (! isset($places[$name])) {
                    return Http::response(['status' => 'ZERO_RESULTS', 'results' => []]);
                }
                [$lat, $lng] = $places[$name];

                return Http::response(['status' => 'OK', 'results' => [[
                    'formatted_address' => "{$name}, Barbados", 'types' => ['route'],
                    'geometry' => ['location' => ['lat' => $lat, 'lng' => $lng],
                        'bounds' => ['southwest' => ['lat' => $lat - 0.001, 'lng' => $lng - 0.001], 'northeast' => ['lat' => $lat + 0.001, 'lng' => $lng + 0.001]]],
                ]]]);
            },
            'routes.googleapis.com/*' => fn (Request $req) => Http::response(['routes' => [[
                'distanceMeters' => 6500,
                'polyline' => ['encodedPolyline' => $this->encode(isset($req->data()['intermediates'])
                    ? [[13.10, -59.62], [13.10, -59.60], [13.11, -59.59], [13.10, -59.56]] // along the main road, then made to pass Side Village
                    : [[13.10, -59.62], [13.10, -59.60], [13.10, -59.56]])],  // the plain drive along the main road
            ]]]),
        ]);
    }

    public function test_drafts_a_line_and_reports_what_it_used(): void
    {
        $this->fakeGoogle();
        $draft = app(PsvRouteDrafter::class)->draft(PsvRouteDrafter::parse(self::TEXT)['outbound']);

        $this->assertNull($draft['error']);
        $this->assertSame([[13.1, -59.62], [13.1, -59.6], [13.11, -59.59], [13.1, -59.56]], $draft['path']);

        $by = collect($draft['places'])->keyBy('name');
        $this->assertSame(['Start Terminal', 'Mid Road', 'Side Village', 'Nowhere Lane', 'Far Town', 'End Terminal'], $by->keys()->all());
        $this->assertTrue($by['Mid Road']['found']);
        $this->assertFalse($by['Mid Road']['forced'], 'the plain drive already passes it');
        $this->assertTrue($by['Side Village']['forced'], 'off the plain drive, so the route is made to go there');
        $this->assertFalse($by['Nowhere Lane']['found'], 'Google has no such place');
        $this->assertFalse($by['Far Town']['found'], '20 km from its neighbours: a wrong match, ignored');

        // Two route requests: end to end, then again through the one place that was missed.
        $routes = Http::recorded(fn (Request $r) => str_contains($r->url(), 'routes.googleapis.com'))->values();
        $this->assertCount(2, $routes);
        $second = $routes[1][0]->data();
        $this->assertCount(1, $second['intermediates']);
        $this->assertTrue($second['intermediates'][0]['via']);
        $this->assertSame(13.11, $second['intermediates'][0]['location']['latLng']['latitude']);
        $this->assertSame(13.1, $second['destination']['location']['latLng']['latitude']);
    }

    public function test_too_few_places_found(): void
    {
        $this->fakeGoogle();
        $draft = app(PsvRouteDrafter::class)->draft(['Start Terminal', 'Nowhere Lane', 'Another Unknown']);
        $this->assertSame([], $draft['path']);
        $this->assertNotNull($draft['error']);
    }

    public function test_admin_draws_a_route_line_from_its_description(): void
    {
        $this->fakeGoogle();
        $this->seedReference();
        $this->actingAs($this->makeUser('admin'));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $route = PsvRoute::query()->create(['operator' => 'zr', 'number' => '10', 'name' => 'Newton', 'status' => 'published',
            'path' => [[13.0, -59.5], [13.01, -59.5]]]);

        Livewire::test(ListPsvRoutes::class)
            ->callTableAction('draftLine', $route, ['description' => self::TEXT, 'direction' => 'outbound'])
            ->assertHasNoTableActionErrors();

        $route->refresh();
        $this->assertSame([[13.1, -59.62], [13.1, -59.6], [13.11, -59.59], [13.1, -59.56]], $route->path);
        $this->assertSame(self::TEXT, $route->source_description);
        $this->assertSame('draft', $route->status, 'an unchecked line is not shown to riders');
        $this->assertGreaterThan(6000, $route->length_m);

        // No way back in this text: nothing changes.
        Livewire::test(ListPsvRoutes::class)->callTableAction('draftLine', $route, ['description' => self::TEXT, 'direction' => 'return']);
        $this->assertSame([[13.1, -59.62], [13.1, -59.6], [13.11, -59.59], [13.1, -59.56]], $route->fresh()->path);
    }
}
