<?php

namespace Tests\Feature;

use App\Filament\Pages\ReviewLoginSettings;
use App\Jobs\SendOtpEmailJob;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\ComplianceService;
use App\Support\ReviewLogin;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class ReviewLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
        // The per-phone request limit is tested elsewhere; here many calls are made for the same two numbers.
        $this->withoutMiddleware([\Illuminate\Routing\Middleware\ThrottleRequests::class, \Illuminate\Routing\Middleware\ThrottleRequestsWithRedis::class]);
    }

    private ?User $admin = null;

    private function admin(): void
    {
        $this->admin ??= $this->makeUser('admin');
        $this->actingAs($this->admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_the_review_numbers_cannot_sign_in_until_an_admin_turns_it_on(): void
    {
        Queue::fake();
        Http::fake();
        $this->postJson('/api/v1/auth/otp/request', ['phone' => ReviewLogin::DRIVER])->assertStatus(422)->assertJsonValidationErrors('phone');
        // Not even with the testing code that every other number takes here.
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => ReviewLogin::DRIVER, 'code' => '123456', 'name' => 'X', 'email' => 'x@example.com'])->assertStatus(422);
        $this->assertSame(0, User::query()->whereIn('phone', [ReviewLogin::RIDER, ReviewLogin::DRIVER])->count());
        Http::assertNothingSent();
    }

    public function test_admin_sets_a_code_and_both_reviewers_sign_in_with_it_and_nothing_is_sent(): void
    {
        Queue::fake();
        Http::fake();
        $this->admin();
        $this->get('/admin/review-login')->assertOk()->assertSee(ReviewLogin::DRIVER);

        // On without a code is refused; the code must be 6 digits.
        Livewire::test(ReviewLoginSettings::class)->fillForm(['enabled' => true])->call('save');
        $this->assertFalse(ReviewLogin::usable());
        Livewire::test(ReviewLoginSettings::class)->fillForm(['enabled' => true, 'code' => '12ab'])->call('save')->assertHasFormErrors(['code']);

        Livewire::test(ReviewLoginSettings::class)->fillForm(['enabled' => true, 'code' => '804217'])->call('save')->assertHasNoFormErrors();
        $this->assertTrue(ReviewLogin::usable());
        // Only a hash is kept.
        $this->assertStringNotContainsString('804217', json_encode(AppSetting::query()->get()->toArray()));

        $driver = User::query()->where('phone', ReviewLogin::DRIVER)->firstOrFail();
        $this->assertTrue($driver->isDriver());
        $this->assertSame([], app(ComplianceService::class)->canGoOnline($driver));
        $this->assertFalse(User::query()->where('phone', ReviewLogin::RIDER)->firstOrFail()->isDriver());

        auth('web')->logout();
        foreach ([ReviewLogin::RIDER => 'rider', ReviewLogin::DRIVER => 'driver'] as $phone => $role) {
            $this->postJson('/api/v1/auth/otp/lookup', ['phone' => $phone])->assertOk()->assertJsonPath('registered', true);
            $this->postJson('/api/v1/auth/otp/request', ['phone' => $phone])->assertOk()->assertJsonPath('channels', [])->assertJsonMissingPath('code');
            // The testing code is not the reviewer's code.
            $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => '123456'])->assertStatus(422);
            $token = $this->postJson('/api/v1/auth/otp/verify', ['phone' => $phone, 'code' => '804217'])->assertOk()->assertJsonPath('user.role', $role)->json('token');
            $this->assertNotEmpty($token);
        }
        $this->withToken($token)->getJson('/api/v1/driver/profile')->assertOk()->assertJsonPath('can_go_online', true);
        Queue::assertNotPushed(SendOtpEmailJob::class);
        Http::assertNothingSent();

        // Saving again keeps the code and makes no second set of accounts or papers.
        $papers = $driver->driverProfile->documents()->count();
        $this->admin();
        Livewire::test(ReviewLoginSettings::class)->fillForm(['enabled' => true])->call('save')->assertHasNoFormErrors();
        $this->assertSame(2, User::query()->whereIn('phone', [ReviewLogin::RIDER, ReviewLogin::DRIVER])->count());
        $this->assertSame($papers, $driver->driverProfile->documents()->count());
        auth('web')->logout();
        $this->postJson('/api/v1/auth/otp/request', ['phone' => ReviewLogin::RIDER])->assertOk();
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => ReviewLogin::RIDER, 'code' => '804217'])->assertOk();

        // Off: no sign-in, and the sessions are ended.
        $this->admin();
        Livewire::test(ReviewLoginSettings::class)->fillForm(['enabled' => false])->call('save');
        auth('web')->logout();
        $this->assertSame(0, $driver->tokens()->count());
        $this->postJson('/api/v1/auth/otp/request', ['phone' => ReviewLogin::RIDER])->assertStatus(422);
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => ReviewLogin::RIDER, 'code' => '804217'])->assertStatus(422);
    }

    public function test_wrong_codes_lock_a_review_number_and_other_numbers_are_untouched(): void
    {
        Queue::fake();
        Http::fake();
        ReviewLogin::save(true, '804217');

        for ($i = 0; $i < ReviewLogin::MAX_FAILS; $i++) {
            if ($i % 5 === 0) {
                $this->postJson('/api/v1/auth/otp/request', ['phone' => ReviewLogin::RIDER])->assertOk();
            }
            $this->postJson('/api/v1/auth/otp/verify', ['phone' => ReviewLogin::RIDER, 'code' => '000000'])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/otp/request', ['phone' => ReviewLogin::RIDER])->assertStatus(422);
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => ReviewLogin::RIDER, 'code' => '804217'])->assertStatus(422);
        // The driver number is not locked by the rider number's wrong codes.
        $this->postJson('/api/v1/auth/otp/request', ['phone' => ReviewLogin::DRIVER])->assertOk();
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => ReviewLogin::DRIVER, 'code' => '804217'])->assertOk();

        // Saving the page unlocks.
        ReviewLogin::save(true);
        $this->postJson('/api/v1/auth/otp/request', ['phone' => ReviewLogin::RIDER])->assertOk();
        $this->postJson('/api/v1/auth/otp/verify', ['phone' => ReviewLogin::RIDER, 'code' => '804217'])->assertOk();

        // An ordinary number still gets a text and is not touched by any of this.
        $this->postJson('/api/v1/auth/otp/request', ['phone' => '246-555-1234', 'email' => 'rita@example.com'])->assertOk()->assertJsonPath('channels', ['sms', 'email']);
    }
}
