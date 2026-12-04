<?php

namespace Tests\Feature;

use App\Filament\Pages\FeatureSettings;
use App\Filament\Resources\PsvMappers\Pages\ManagePsvMappers;
use App\Filament\Resources\PsvRecordings\Pages\ManagePsvRecordings;
use App\Filament\Resources\PsvRoutes\Pages\CreatePsvRoute;
use App\Filament\Resources\PsvRoutes\Pages\EditPsvRoute;
use App\Filament\Resources\PsvRoutes\Pages\ListPsvRoutes;
use App\Filament\Resources\PsvRoutes\PsvRouteResource;
use App\Models\PsvMapper;
use App\Models\PsvRecording;
use App\Models\PsvRoute;
use App\Models\User;
use App\Support\Features;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class PsvAdminTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = [[13.0970, -59.6150], [13.0800, -59.5800], [13.0660, -59.5330]];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        $this->admin = $this->makeUser('admin');
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_draw_a_route_then_edit_and_publish_it(): void
    {
        Livewire::test(CreatePsvRoute::class)
            ->fillForm([
                'operator' => 'zr', 'number' => '11', 'name' => 'Bridgetown – Oistins', 'direction' => 'To Oistins', 'fare' => 3.5,
                'map' => ['path' => self::PATH, 'stops' => [['name' => 'Oistins', 'lat' => 13.0660, 'lng' => -59.5330], ['name' => '', 'lat' => 13.0970, 'lng' => -59.6150]]],
            ])
            ->call('create')->assertHasNoFormErrors();

        $route = PsvRoute::query()->firstOrFail();
        $this->assertSame('draft', $route->status);
        $this->assertCount(3, $route->path);
        $this->assertGreaterThan(9000, $route->length_m);
        $this->assertSame(['Stop 2', 'Oistins'], $route->stops->pluck('name')->all(), 'stops are put in travel order; an unnamed one gets a name');

        Livewire::test(ListPsvRoutes::class)->assertSuccessful()->assertCanSeeTableRecords([$route]);

        // Rename a stop on the map and add the frequency.
        Livewire::test(EditPsvRoute::class, ['record' => $route->public_id])
            ->assertFormSet(fn (array $state) => $this->assertCount(2, $state['map']['stops']) ?? true)
            ->fillForm(['headway_minutes' => 12, 'map' => ['path' => self::PATH, 'stops' => [['name' => 'Fairchild Street', 'lat' => 13.0970, 'lng' => -59.6150]]]])
            ->call('save')->assertHasNoFormErrors();
        $route->refresh();
        $this->assertSame(12, $route->headway_minutes);
        $this->assertSame(['Fairchild Street'], $route->stops->pluck('name')->all());

        Livewire::test(EditPsvRoute::class, ['record' => $route->public_id])->callAction('publish')->assertHasNoActionErrors();
        $this->assertTrue($route->fresh()->isPublished());

        // Wiping the line of a published route takes it off riders' screens instead of leaving it broken.
        Livewire::test(EditPsvRoute::class, ['record' => $route->public_id])
            ->fillForm(['map' => ['path' => [], 'stops' => []]])->call('save')->assertHasNoFormErrors();
        $this->assertSame('draft', $route->fresh()->status);
    }

    public function test_a_route_with_no_line_cannot_be_published(): void
    {
        $route = PsvRoute::query()->create(['operator' => 'zr', 'number' => '9', 'name' => 'Empty']);
        Livewire::test(ListPsvRoutes::class)->callTableAction('publish', $route);
        $this->assertSame('draft', $route->fresh()->status);

        $route->update(['path' => self::PATH]);
        Livewire::test(ListPsvRoutes::class)->callTableAction('publish', $route)->assertHasNoTableActionErrors();
        $this->assertSame('published', $route->fresh()->status);
        Livewire::test(ListPsvRoutes::class)->callTableAction('unpublish', $route);
        $this->assertSame('draft', $route->fresh()->status);
    }

    public function test_return_route(): void
    {
        $route = PsvRoute::query()->create(['operator' => 'zr', 'number' => '11', 'name' => 'Bridgetown – Oistins', 'fare' => 3.5, 'path' => self::PATH, 'status' => 'published']);
        $route->stops()->create(['name' => 'Oistins', 'lat' => 13.0660, 'lng' => -59.5330]);
        $route->placeStops();
        $this->assertSame('Oistins – Bridgetown', PsvRouteResource::reversedName($route->name));

        Livewire::test(ListPsvRoutes::class)->callTableAction('returnRoute', $route, ['name' => 'Oistins – Bridgetown', 'direction' => 'To Bridgetown'])->assertHasNoTableActionErrors();
        $back = PsvRoute::query()->where('name', 'Oistins – Bridgetown')->firstOrFail();
        $this->assertSame('draft', $back->status);
        $this->assertSame(self::PATH[2], $back->path[0]);
        $this->assertSame(0, $back->stops->first()->offset_m, 'Oistins is now the first stop');
    }

    public function test_recorded_drive_becomes_a_draft_route(): void
    {
        $mapper = $this->makeUser('driver');
        $rec = PsvRecording::query()->create(['user_id' => $mapper->id, 'number' => '11', 'name' => 'Bridgetown – Oistins', 'started_at' => now()]);
        $fixes = [];
        foreach (range(0, 40) as $i) {
            $fixes[] = ['lat' => 13.0970, 'lng' => -59.6150 + $i * 0.0005, 't' => 1_800_000_000 + $i * 5, 'accuracy' => 5];
        }
        $rec->appendPoints($fixes, 0);
        $rec->forceFill(['stops' => [['lat' => 13.0970, 'lng' => -59.6050, 'name' => 'Bay Street', 't' => 1]], 'status' => 'finished', 'finished_at' => now()])->save();

        Livewire::test(ManagePsvRecordings::class)->assertSuccessful()->assertCanSeeTableRecords([$rec])
            ->callTableAction('makeRoute', $rec, ['operator' => 'transport_board', 'number' => '11', 'name' => 'Bridgetown – Oistins', 'direction' => 'To Oistins', 'fare' => 3.5])
            ->assertHasNoTableActionErrors();

        $route = PsvRoute::query()->firstOrFail();
        $this->assertSame('draft', $route->status);
        $this->assertSame('transport_board', $route->operator);
        $this->assertFalse($route->hail_anywhere, 'buses pick up at stops');
        $this->assertSame($rec->id, $route->psv_recording_id);
        $this->assertSame(['Bay Street'], $route->stops->pluck('name')->all());
        // The edit page shows the recorded drive under the line.
        $this->assertNotEmpty(PsvRouteResource::mapState($route->fresh())['raw']);
        Livewire::test(EditPsvRoute::class, ['record' => $route->public_id])->assertSuccessful();
    }

    public function test_route_mappers(): void
    {
        $driver = $this->makeUser('driver');
        Livewire::test(ManagePsvMappers::class)->callAction('create', ['user_id' => $driver->id, 'note' => 'South coast'])->assertHasNoActionErrors();
        $this->assertTrue(PsvMapper::allows($driver));
        Livewire::test(ManagePsvMappers::class)->callAction('create', ['user_id' => $driver->id])->assertHasActionErrors(['user_id']);
        // The route learner is in the driver app, which rider and admin accounts can't sign in to.
        Livewire::test(ManagePsvMappers::class)->callAction('create', ['user_id' => $this->makeUser('rider')->id])->assertHasActionErrors(['user_id']);
        Livewire::test(ManagePsvMappers::class)->callTableAction('delete', PsvMapper::query()->first());
        $this->assertFalse(PsvMapper::allows($driver));
    }

    public function test_psv_switch_in_app_features(): void
    {
        $this->assertFalse(Features::on('psv'), 'off until an admin turns it on');
        Livewire::test(FeatureSettings::class)->fillForm(['psv' => true, 'psv__walk_max_m' => 600])->call('save')->assertHasNoErrors();
        $this->assertTrue(Features::on('psv'));
        $this->assertSame(600.0, Features::number('psv.walk_max_m'));
    }
}
