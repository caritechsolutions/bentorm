<?php

namespace Tests\Feature;

use App\Models\PsvRoute;
use App\Services\Psv\PsvTaImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PsvTaImportTest extends TestCase
{
    use RefreshDatabase;

    private const INDEX_ZR = '<html><body><nav><a href="/Routes/">Routes</a></nav><ul>
        <li><a href="/Routes/RouteTaxis/10/">10</a> <a href="/Routes/RouteTaxis/10/">Newton</a></li>
        <li><a href="https://www.ta.gov.bb/Routes/RouteTaxis/3C/"><span>3C</span></a><a href="https://www.ta.gov.bb/Routes/RouteTaxis/3C/">Pegwell &amp; Boggs</a></li>
        </ul><a href="/Routes/Minibus/">Minibuses</a></body></html>';

    private const INDEX_MINIBUS = '<html><body><a href="/Routes/Minibus/13/">13</a><a href="/Routes/Minibus/13/">Greens</a></body></html>';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.google_maps.server_key' => 'test-key']);
    }

    private function page(string $number, string $name, string $terminal, string $description): string
    {
        return "<html><head><title>Route {$number} - {$name} / Transport Authority</title><style>.x{color:red}</style></head><body>
            <script>var map = 'Description';</script><nav><a href='/'>Home</a></nav>
            <h1><span>{$number}</span><span>{$name}</span></h1>
            <dl><dt>Terminal</dt><dd>{$terminal}</dd><dt>Operators</dt><dd>Route Taxis</dd>
            <dt>Description</dt><dd><p>{$description}</p></dd></dl>
            <a href='/Routes/RouteTaxis/'>See All Routes</a><footer>Transport Authority 2026</footer></body></html>";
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

    private function fakeEverything(): void
    {
        $places = ['Town Terminal' => [13.10, -59.62], 'Mid Road' => [13.10, -59.60], 'Newton' => [13.10, -59.56],
            'Other Road' => [13.12, -59.60], 'Pegwell' => [13.07, -59.55], 'Greens' => [13.20, -59.55]];
        Http::fake([
            'www.ta.gov.bb/Routes/RouteTaxis' => Http::response(self::INDEX_ZR),
            'www.ta.gov.bb/Routes/RouteTaxis/' => Http::response(self::INDEX_ZR),
            'www.ta.gov.bb/Routes/Minibus/' => Http::response(self::INDEX_MINIBUS),
            'www.ta.gov.bb/Routes/RouteTaxis/10/' => Http::response($this->page('10', 'Newton', 'Town Terminal',
                '. Town Terminal to Newton via Mid Road, <br>Lost Lane, Newton, return via Other Road, Town Terminal')),
            'www.ta.gov.bb/Routes/RouteTaxis/3C/' => Http::response($this->page('3C', 'Pegwell &amp; Boggs', 'Town Terminal', 'Town Terminal to Pegwell via Mid Road')),
            'www.ta.gov.bb/Routes/Minibus/13/' => Http::response('<html><head><title>Route 13 - Greens / Transport Authority</title></head><body>Nothing here</body></html>'),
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
            // The drive asked for: a straight line through every point given.
            'routes.googleapis.com/*' => function (Request $req) {
                $d = $req->data();
                $pt = fn ($w) => [$w['location']['latLng']['latitude'], $w['location']['latLng']['longitude']];
                $pts = array_merge([$pt($d['origin'])], array_map($pt, $d['intermediates'] ?? []), [$pt($d['destination'])]);

                return Http::response(['routes' => [['distanceMeters' => 6000, 'polyline' => ['encodedPolyline' => $this->encode($pts)]]]]);
            },
        ]);
    }

    public function test_reads_the_route_lists_and_pages(): void
    {
        $list = PsvTaImporter::parseIndex(self::INDEX_ZR, 'zr');
        $this->assertSame([['zr', '10', 'Newton', 'https://www.ta.gov.bb/Routes/RouteTaxis/10/'], ['zr', '3C', 'Pegwell & Boggs', 'https://www.ta.gov.bb/Routes/RouteTaxis/3C/']],
            array_map(fn ($r) => [$r['operator'], $r['code'], $r['name'], $r['url']], $list));

        $page = PsvTaImporter::parsePage($this->page('10', 'Indian Ground / Boscobelle', 'River Route Taxi Terminal', '. A Terminal to B via C Road,<br> D Hill, return via same route'));
        $this->assertSame(['number' => '10', 'name' => 'Indian Ground / Boscobelle', 'terminal' => 'River Route Taxi Terminal',
            'description' => 'A Terminal to B via C Road, D Hill, return via same route'], $page);

        // The real pages run the "See All Routes" link and the footer on after the description.
        $page = PsvTaImporter::parsePage('<title>Route 01 - Connelltown / Transport Authority</title><div>Description</div><div>Connell Town to Speightstown via Crab Hill, Speightstown return via same route ← See All Routes Home What\'s New © 2026 Transport Authority.</div>');
        $this->assertSame('Connell Town to Speightstown via Crab Hill, Speightstown return via same route', $page['description']);

        // Labels with a colon on the same line as their text.
        $page = PsvTaImporter::parsePage('<title>Route 3C - Pegwell</title><p>Terminal: Oistins</p><p>Description: Oistins to Pegwell via Thornbury Hill</p><p>See All Routes</p>');
        $this->assertSame(['3C', 'Pegwell', 'Oistins', 'Oistins to Pegwell via Thornbury Hill'], array_values($page));
    }

    /** Wordings taken from the Transport Authority's pages. */
    public function test_reads_the_ways_the_authority_writes_a_way_back(): void
    {
        $p = fn (string $t) => \App\Services\Psv\PsvRouteDrafter::parse($t);

        // No comma before "return"; the route is written towards the terminal.
        $r = $p('Connell Town to Speightstown via Crab Hill, Six Mens, Speightstown return via same route');
        $this->assertSame(['Connell Town', 'Crab Hill', 'Six Mens', 'Speightstown'], $r['outbound']);
        $this->assertSame(['Speightstown', 'Six Mens', 'Crab Hill', 'Connell Town'], $r['return']);
        $this->assertSame(['out' => 'To Speightstown', 'back' => 'To Connell Town'], PsvTaImporter::directions('Connell Town to Speightstown via Crab Hill, Six Mens, Speightstown return via same route'));

        // "And Return Via Same Route Until X": back the same way as far as the first place both ways share.
        $r = $p('River Terminal To Martins Bay Via Constitution Road, Halls Road, Station Hill, Market Hill, Martins Bay And Return Via Same Route Until James A Tudor Roundabout, Roebuck Street, Constitution Road, Nursery Drive, River Terminal');
        $this->assertSame(['Martins Bay', 'Market Hill', 'Station Hill', 'Halls Road', 'James A Tudor Roundabout', 'Roebuck Street', 'Constitution Road', 'Nursery Drive', 'River Terminal'], $r['return']);

        // A misspelt "return", and joining words instead of commas.
        $r = $p('Josey Hill to Speightstown via Rock Hall, St. Lucy Church, Bourbon, Speightstown, retuen same route to St. Lucy Church,Church Hill, Josey Hill');
        $this->assertSame(['Speightstown', 'Bourbon', 'St. Lucy Church', 'Church Hill', 'Josey Hill'], $r['return']);
        $r = $p('Oistins to College Savannah via Oistins, Pegwell turn left onto Church Hill turn right to Gall Hill, Fontabelle Road to traffic lights at Holbourn, Highway One (1), turn left to College Savannah #2.');
        $this->assertSame(['Oistins', 'Pegwell', 'Church Hill', 'Gall Hill', 'Fontabelle Road', 'Highway One', 'College Savannah #2'], $r['outbound']);

        // Only the first streets out of the terminal are given: the rest is the way out, reversed.
        $r = $p('Ellerton To River Terminal Via Eastlyn, Walkers, Roebuck Street, Crumpton Street, River Terminal, Return Via Nursery Drive, Constitution Road');
        $this->assertSame(['River Terminal', 'Nursery Drive', 'Constitution Road', 'Crumpton Street', 'Roebuck Street', 'Walkers', 'Eastlyn', 'Ellerton'], $r['return']);
        // The way back stops at a place the way out passed: the rest is the way out, reversed, from there.
        $r = $p('Newton To Probyn Street, Via Lodge Road, Wildey, Jemmotts Lane, Lower Bay Street, Probyn Street, Return Via Bay Street, Jemmotts Lane');
        $this->assertSame(['Probyn Street', 'Bay Street', 'Jemmotts Lane', 'Wildey', 'Lodge Road', 'Newton'], $r['return']);

        // An end that is two places; a second way of running the route; a loop.
        $this->assertSame(['Speightstown', 'Ashton Hall', 'Indian Ground', 'Boscobelle'], $p('Speightstown to Indian Ground/Boscobelle via Ashton Hall, Indian Ground, Boscobelle return via same route')['outbound']);
        $r = $p('River Terminal To Fordes Road, Via Bay Street, Dalkeith, Fordes Road, Return Same Route. Or Via Collymore Rock, Fordes Road Return Via Dalkeith');
        $this->assertSame(['Fordes Road', 'Dalkeith', 'Bay Street', 'River Terminal'], $r['return']);
        $loop = 'River Route Taxi Terminal to Bush Hall via Nursery Drive, Station Hill, Bush Hall Main, Bank Hall, Roebuck Street, River Route Taxi Terminal';
        $this->assertTrue(\App\Services\Psv\PsvRouteDrafter::isLoop($p($loop)));
        $this->assertSame(['out' => 'Loop'], PsvTaImporter::directions($loop));
    }

    public function test_a_check_run_saves_nothing(): void
    {
        $this->fakeEverything();
        $this->artisan('bentorm:psv-import-ta', ['--delay' => 0])
            ->expectsOutputToContain('Nothing was saved')
            ->assertSuccessful();
        $this->assertSame(0, PsvRoute::query()->count());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'googleapis.com'));
    }

    public function test_imports_drafts_and_draws_both_directions(): void
    {
        $this->fakeEverything();
        $this->artisan('bentorm:psv-import-ta', ['--draw' => true, '--delay' => 0, '--fare' => '3.5'])
            ->expectsOutputToContain('no description found')   // minibus 13
            ->assertSuccessful();

        $this->assertSame(4, PsvRoute::query()->count());
        $out = PsvRoute::query()->where('source_ref', 'ta:zr:10:out')->firstOrFail();
        $back = PsvRoute::query()->where('source_ref', 'ta:zr:10:back')->firstOrFail();
        $this->assertSame(['zr', '10', 'Newton', 'To Newton', 'draft', true], [$out->operator, $out->number, $out->name, $out->direction, $out->status, $out->hail_anywhere]);
        $this->assertSame('To Town Terminal', $back->direction);
        $this->assertSame('3.50', $out->fare);
        $this->assertStringStartsWith('Town Terminal to Newton via Mid Road, Lost Lane', $out->source_description);

        // The way out runs terminal → Newton; the way back Newton → Other Road → terminal.
        $this->assertEqualsWithDelta([13.10, -59.62], $out->path[0], 0.0001);
        $this->assertEqualsWithDelta([13.10, -59.56], collect($out->path)->last(), 0.0001);
        $this->assertStringContainsString('Lost Lane', $out->source_notes);
        $this->assertEqualsWithDelta([13.10, -59.56], $back->path[0], 0.0001);
        $this->assertEqualsWithDelta([13.10, -59.62], collect($back->path)->last(), 0.0001);
        $this->assertGreaterThan($out->length_m, $back->length_m); // it went round by Other Road
        $this->assertNull($back->source_notes);

        // No way back in the text: the way out, reversed, and it says so.
        $out3c = PsvRoute::query()->where('source_ref', 'ta:zr:3c:out')->firstOrFail();
        $back3c = PsvRoute::query()->where('source_ref', 'ta:zr:3c:back')->firstOrFail();
        $this->assertSame('Pegwell & Boggs', $out3c->name);
        $this->assertEquals(array_reverse($out3c->path), $back3c->path);
        $this->assertStringContainsString('reversed', $back3c->source_notes);
    }

    public function test_running_again_changes_nothing_and_never_touches_a_published_route(): void
    {
        $this->fakeEverything();
        $this->artisan('bentorm:psv-import-ta', ['--draw' => true, '--delay' => 0, '--only' => 'zr'])->assertSuccessful();
        $out = PsvRoute::query()->where('source_ref', 'ta:zr:10:out')->firstOrFail();
        $mine = [[13.10, -59.62], [13.105, -59.59], [13.10, -59.56]];
        $out->update(['path' => $mine, 'name' => 'Bridgetown – Newton']);
        $back = PsvRoute::query()->where('source_ref', 'ta:zr:10:back')->firstOrFail();
        $back->update(['path' => array_reverse($mine), 'status' => 'published']);

        $this->artisan('bentorm:psv-import-ta', ['--draw' => true, '--delay' => 0, '--only' => 'zr'])->assertSuccessful();
        $this->assertSame(4, PsvRoute::query()->count());
        $this->assertEquals($mine, $out->fresh()->path);
        $this->assertSame('Bridgetown – Newton', $out->fresh()->name);

        // --redraw replaces drafts, not what riders already see.
        $this->artisan('bentorm:psv-import-ta', ['--redraw' => true, '--delay' => 0, '--route' => '10'])->assertSuccessful();
        $this->assertNotEquals($mine, $out->fresh()->path);
        $this->assertEquals(array_reverse($mine), $back->fresh()->path);
        $this->assertSame('published', $back->fresh()->status);
    }

    public function test_publishes_what_has_a_line_including_routes_imported_earlier(): void
    {
        $this->fakeEverything();
        $this->artisan('bentorm:psv-import-ta', ['--draw' => true, '--delay' => 0, '--route' => '10'])->assertSuccessful();
        $this->assertSame(0, PsvRoute::query()->published()->count());
        // Route 10 loses its lines and its description can no longer be read: nothing to publish there.
        PsvRoute::query()->where('source_ref', 'like', 'ta:zr:10:%')->get()->each->update(['path' => [], 'source_description' => 'nothing to read']);

        $this->artisan('bentorm:psv-import-ta', ['--publish' => true, '--delay' => 0, '--only' => 'zr'])
            ->expectsOutputToContain('Published 2 routes; 2 kept as drafts')
            ->assertSuccessful();
        $this->assertSame(['draft', 'draft'], PsvRoute::query()->where('source_ref', 'like', 'ta:zr:10:%')->pluck('status')->all());
        $this->assertSame(['published', 'published'], PsvRoute::query()->where('source_ref', 'like', 'ta:zr:3c:%')->pluck('status')->all());

        // Running it again publishes nothing twice and changes nothing.
        $this->artisan('bentorm:psv-import-ta', ['--publish' => true, '--delay' => 0, '--only' => 'zr'])
            ->expectsOutputToContain('Published 0 routes; 2 kept as drafts')
            ->assertSuccessful();
    }

    public function test_says_so_when_the_site_cannot_be_read(): void
    {
        Http::fake(['www.ta.gov.bb/*' => Http::response('Forbidden', 403)]);
        $this->artisan('bentorm:psv-import-ta', ['--delay' => 0])->expectsOutputToContain('Could not read the zr list')->assertFailed();
    }
}
