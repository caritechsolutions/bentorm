<?php

namespace Tests\Feature;

use App\Filament\Fleet\Resources\Drivers\Pages\ManageDrivers;
use App\Filament\Fleet\Resources\VanAlerts\Pages\ManageVanAlerts;
use App\Filament\Fleet\Resources\VanRatings\Pages\ManageVanRatings;
use App\Filament\Fleet\Resources\Vans\Pages\ManageVans;
use App\Filament\Pages\FeatureSettings;
use App\Filament\Resources\PsvAlerts\Pages\ManagePsvAlerts;
use App\Filament\Resources\PsvDuties\Pages\ManagePsvDuties;
use App\Filament\Resources\PsvVanRatings\Pages\ManagePsvVanRatings;
use App\Filament\Resources\PsvVans\Pages\ManagePsvVans;
use App\Models\Fleet;
use App\Models\FleetDriver;
use App\Models\PsvAlert;
use App\Models\PsvDuty;
use App\Models\PsvRoute;
use App\Models\PsvVan;
use App\Models\PsvVanRating;
use App\Models\ServiceArea;
use App\Models\User;
use App\Services\DriverLocationService;
use App\Services\Psv\PsvVanService;
use App\Support\Features;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\TestCase;

/** Vans in the fleet portal (the owner's side) and in the admin panel. */
class PsvVanPortalTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = [[13.0970, -59.6150], [13.0800, -59.5800], [13.0660, -59.5330]];

    private ServiceArea $bb;

    private Fleet $fleet;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->mock(DriverLocationService::class, function (MockInterface $m) {
            $m->shouldReceive('setState', 'goOnline', 'goOffline', 'update')->andReturnNull();
            $m->shouldReceive('position')->andReturn(null);
            $m->shouldReceive('allLive')->andReturn([]);
        });
        $this->bb = $this->seedReference();
        Features::put('psv', true);
        PsvRoute::query()->create(['operator' => 'zr', 'number' => '11', 'name' => 'Bridgetown – Oistins', 'direction' => 'To Oistins', 'fare' => 3.5, 'status' => 'published', 'path' => self::PATH]);
        PsvRoute::query()->create(['operator' => 'zr', 'number' => '11', 'name' => 'Bridgetown – Oistins', 'direction' => 'To Bridgetown', 'fare' => 3.5, 'status' => 'published', 'path' => array_reverse(self::PATH)]);
        PsvRoute::query()->create(['operator' => 'zr', 'number' => '99', 'name' => 'Not published yet', 'fare' => 3.5, 'path' => self::PATH]);
        $this->owner = $this->makeUser('rider');
        $this->owner->forceFill(['email' => 'owner@example.com', 'password' => Hash::make('Secret-pass-1')])->save();
        $this->fleet = Fleet::query()->create(['name' => 'South Coast Vans', 'phone' => '2461234567', 'service_area_id' => $this->bb->id]);
        $this->fleet->forceFill(['status' => 'approved', 'approved_at' => now()])->save();
        $this->fleet->users()->attach($this->owner->id, ['role' => 'owner']);
    }

    private function asFleet(): void
    {
        $this->actingAs($this->owner, 'web');
        Filament::setCurrentPanel(Filament::getPanel('fleet'));
        Filament::setTenant($this->fleet);
        Filament::bootCurrentPanel();
    }

    private function asAdmin(): void
    {
        $this->actingAs($this->makeUser('admin'), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_the_owner_adds_a_van_gives_it_to_a_driver_and_an_admin_approves_it(): void
    {
        // (Made before the portal is opened: inside it, Filament puts every new car into the fleet.)
        $driver = $this->makeApprovedDriver($this->bb);
        $driver->driverProfile->forceFill(['is_online' => false])->save();
        $this->asFleet();
        $this->assertSame(['11' => '11 · Bridgetown – Oistins'], \App\Filament\Fleet\Resources\Vans\VanResource::routeOptions('zr'));
        Livewire::test(ManageVans::class)
            ->callAction('create', ['plate' => 'zr 1-23', 'operator' => 'zr', 'number' => '11', 'label' => 'Road Runner', 'seats' => 14])
            ->assertHasNoActionErrors();
        $van = PsvVan::query()->where('plate', 'ZR123')->firstOrFail();
        $this->assertSame([$this->fleet->id, 'pending', 'ZR 11'], [$van->fleet_id, $van->status, $van->line()]);
        // The same plate can't be added twice.
        Livewire::test(ManageVans::class)->callAction('create', ['plate' => 'ZR123', 'operator' => 'zr', 'number' => '11'])->assertHasActionErrors(['plate']);

        $fd = FleetDriver::query()->create(['fleet_id' => $this->fleet->id, 'driver_id' => $driver->id, 'phone' => $driver->phone, 'status' => FleetDriver::ACTIVE]);
        Livewire::test(ManageDrivers::class)->assertCanSeeTableRecords([$fd])->callTableAction('vans', $fd, ['vans' => [$van->id]])->assertHasNoTableActionErrors();
        $this->assertSame([$van->id], $fd->vans()->pluck('psv_vans.id')->all());

        // Not on the road until Ride Coop has checked it.
        $this->actingAs($driver, 'sanctum')->postJson('/api/v1/psv/duty', ['van' => $van->public_id])->assertStatus(409);

        $this->asAdmin();
        Livewire::test(ManagePsvVans::class)->assertCanSeeTableRecords([$van])->callTableAction('approve', $van)->assertHasNoTableActionErrors();
        $this->assertSame('approved', $van->fresh()->status);
        $this->actingAs($driver, 'sanctum')->postJson('/api/v1/psv/duty', ['van' => $van->public_id])->assertOk();
        $this->actingAs($driver, 'sanctum')->postJson('/api/v1/psv/duty/points', ['points' => [['lat' => 13.0800, 'lng' => -59.5800, 't' => now()->timestamp, 'speed' => 10]]])->assertOk();

        // The owner's live map lists the van with who is out in it; the admin's shows it too.
        $this->actingAs($this->owner, 'web')->getJson(route('fleet.live', $this->fleet))->assertOk()
            ->assertJsonPath('cars.0.plate', 'ZR123')->assertJsonPath('cars.0.car', 'ZR 11')->assertJsonPath('cars.0.driver', $driver->name)->assertJsonPath('cars.0.state', 'idle');
        $this->asAdmin();
        $this->getJson(route('admin.live'))->assertOk()->assertJsonPath('vans.0.plate', 'ZR123')->assertJsonPath('vans.0.fleet', 'South Coast Vans');

        // Suspending takes it off the road at once.
        Livewire::test(ManagePsvVans::class)->callTableAction('suspend', $van, ['note' => 'Insurance expired'])->assertHasNoTableActionErrors();
        $this->assertSame(['suspended', 'Insurance expired'], [$van->fresh()->status, $van->fresh()->status_note]);
        $this->assertSame('admin', PsvDuty::query()->first()->ended_reason);

        // Changing the route of an approved van sends it back for a check.
        $van->forceFill(['status' => 'approved'])->save();
        $this->asFleet();
        Livewire::test(ManageVans::class)->callTableAction('edit', $van, ['colour' => 'Yellow'])->assertHasNoTableActionErrors();
        $this->assertSame(['Yellow', 'approved'], [$van->fresh()->colour, $van->fresh()->status]);
        Livewire::test(ManageVans::class)->callTableAction('edit', $van, ['plate' => 'ZR 124'])->assertHasNoTableActionErrors();
        $this->assertSame(['ZR124', 'pending'], [$van->fresh()->plate, $van->fresh()->status]);
    }

    public function test_alerts_and_ratings_are_listed_for_the_owner_and_the_admin_and_limits_are_set_in_app_features(): void
    {
        $van = PsvVan::query()->create(['fleet_id' => $this->fleet->id, 'operator' => 'zr', 'number' => '11', 'plate' => 'ZR123']);
        $driver = $this->makeApprovedDriver($this->bb);
        $duty = PsvDuty::query()->create(['psv_van_id' => $van->id, 'fleet_id' => $this->fleet->id, 'driver_id' => $driver->id, 'started_at' => now()]);
        $alert = PsvAlert::query()->create(['psv_van_id' => $van->id, 'psv_duty_id' => $duty->id, 'fleet_id' => $this->fleet->id, 'driver_id' => $driver->id,
            'type' => PsvAlert::SPEEDING, 'peak' => 96, 'threshold' => 80, 'lat' => 13.08, 'lng' => -59.58, 'started_at' => now()->subMinutes(5), 'ended_at' => now()->subMinutes(4)]);
        $rating = PsvVanRating::query()->create(['psv_van_id' => $van->id, 'psv_duty_id' => $duty->id, 'driver_id' => $driver->id, 'rater_id' => $this->makeUser('rider')->id, 'score' => 4, 'comment' => 'Clean van', 'rated_on' => now()->toDateString()]);

        // Another fleet's van: not shown to this owner.
        $other = Fleet::query()->create(['name' => 'Other', 'phone' => '2467654321', 'service_area_id' => $this->bb->id]);
        $theirs = PsvVan::query()->create(['fleet_id' => $other->id, 'operator' => 'zr', 'number' => '11', 'plate' => 'ZR999']);
        $theirDuty = PsvDuty::query()->create(['psv_van_id' => $theirs->id, 'fleet_id' => $other->id, 'driver_id' => $driver->id, 'started_at' => now(), 'ended_at' => now()]);
        $theirAlert = PsvAlert::query()->create(['psv_van_id' => $theirs->id, 'psv_duty_id' => $theirDuty->id, 'fleet_id' => $other->id, 'type' => PsvAlert::OFF_ROUTE, 'peak' => 450, 'threshold' => 300, 'started_at' => now()]);
        $theirRating = PsvVanRating::query()->create(['psv_van_id' => $theirs->id, 'rater_id' => $this->makeUser('rider')->id, 'score' => 1, 'rated_on' => now()->toDateString()]);

        $this->asFleet();
        Livewire::test(ManageVans::class)->assertCanSeeTableRecords([$van])->assertCanNotSeeTableRecords([$theirs]);
        Livewire::test(ManageVanAlerts::class)->assertSuccessful()->assertCanSeeTableRecords([$alert])->assertCanNotSeeTableRecords([$theirAlert])->assertSee('96 km/h (limit 80)');
        Livewire::test(ManageVanRatings::class)->assertSuccessful()->assertCanSeeTableRecords([$rating])->assertCanNotSeeTableRecords([$theirRating])->assertSee('Clean van');

        $this->asAdmin();
        Livewire::test(ManagePsvAlerts::class)->assertSuccessful()->assertCanSeeTableRecords([$alert, $theirAlert])->assertSee('450 m off the route');
        Livewire::test(ManagePsvVanRatings::class)->assertSuccessful()->assertCanSeeTableRecords([$rating, $theirRating]);
        Livewire::test(ManagePsvDuties::class)->assertSuccessful()->assertCanSeeTableRecords([$duty, $theirDuty])->assertSee('On the road now')->assertSee("/van-duties/{$duty->public_id}/map");
        Livewire::test(ManagePsvAlerts::class)->assertSee("/van-alerts/{$alert->id}/map");

        Livewire::test(FeatureSettings::class)->fillForm(['psv__speed_limit_kmh' => 70, 'psv__rate_within_m' => 150])->call('save')->assertHasNoFormErrors();
        $this->assertSame(70.0, Features::number('psv.speed_limit_kmh'));
        $this->assertSame(150.0, Features::number('psv.rate_within_m'));
        $this->assertSame(150, Features::forApps()['psv.rate_within_m']);
        $this->assertTrue(Features::forApps()['psv.vans']);
    }

    public function test_the_demo_fleet_command_makes_a_login_that_works_and_can_be_run_again(): void
    {
        $this->artisan('bentorm:demo-fleet')->expectsOutputToContain('Demo fleet owner ready')->expectsOutputToContain('demo.fleet@ridecoop.net')->assertSuccessful();
        $user = User::query()->where('email', 'demo.fleet@ridecoop.net')->firstOrFail();
        $this->assertSame(['+12465550100', 'rider'], [$user->phone, $user->role->value]);
        $fleet = $user->fleets()->firstOrFail();
        $this->assertSame(['Demo Vans', 'approved', 'owner'], [$fleet->name, $fleet->status->value, $fleet->pivot->role]);
        $this->assertTrue($user->canAccessPanel(Filament::getPanel('fleet')));
        $first = $user->password;

        // Again: same login and fleet, a new password.
        $this->artisan('bentorm:demo-fleet')->assertSuccessful();
        $this->assertSame(1, User::query()->where('email', 'demo.fleet@ridecoop.net')->count());
        $this->assertSame(1, $user->fresh()->fleets()->count());
        $this->assertNotSame($first, $user->fresh()->password);

        // Never an admin's number, and never someone else's email.
        $admin = $this->makeUser('admin');
        $this->artisan('bentorm:demo-fleet', ['--phone' => $admin->phone, '--email' => 'x@example.com'])->assertFailed();
        $this->artisan('bentorm:demo-fleet', ['--phone' => '+12465550177', '--email' => 'owner@example.com'])->assertFailed();
    }
}
