<?php

namespace Tests\Feature;

use App\Models\Gateway;
use App\Models\Payment;
use App\Models\Trip;
use App\Models\TripOffer;
use App\Models\User;
use App\Plugins\Payment\StripePayment;
use App\Services\DriverLocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

class StripePaymentTest extends TestCase
{
    use RefreshDatabase;

    private const WHSEC = 'whsec_test_secret';

    private User $rider;

    private User $driver;

    private Gateway $gateway;

    /** @var array<int, array{method: string, path: string, data: array}> */
    private array $calls = [];

    /** Behaviour of the fake Stripe for the next PaymentIntent create: approve | decline | 3ds */
    private string $intentMode = 'approve';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->mock(DriverLocationService::class, function (MockInterface $m) {
            $m->shouldReceive('setState', 'goOnline', 'goOffline', 'update')->andReturnNull();
            $m->shouldReceive('position')->andReturn(null);
        });
        $bb = $this->seedReference();
        Gateway::query()->where('plugin', 'test_payment')->update(['is_active' => false]);
        $this->gateway = Gateway::query()->create([
            'type' => 'payment', 'plugin' => 'stripe', 'name' => 'Stripe (test)', 'service_area_id' => $bb->id, 'is_active' => true, 'priority' => 10,
            'config' => ['secret_key' => 'sk_test_123', 'webhook_secret' => self::WHSEC],
        ]);
        $this->rider = $this->makeUser('rider');
        $this->driver = $this->makeApprovedDriver($bb);
        $this->fakeStripe();
    }

    // ---------------------------------------------------------------- fake Stripe API

    private function fakeStripe(): void
    {
        $intents = [];
        Http::fake(function (HttpRequest $req) use (&$intents) {
            $path = str_replace(StripePayment::API, '', strtok($req->url(), '?'));
            $data = $req->method() === 'GET' ? [] : $req->data();
            $this->calls[] = ['method' => $req->method(), 'path' => $path, 'data' => $data, 'headers' => $req->headers()];

            if ($path === 'customers') {
                return Http::response(['id' => 'cus_1', 'object' => 'customer']);
            }
            if ($path === 'checkout/sessions') {
                $id = $data['mode'] === 'setup' ? 'cs_setup_1' : 'cs_pay_1';

                return Http::response(['id' => $id, 'object' => 'checkout.session', 'url' => "https://checkout.stripe.com/c/pay/{$id}"]);
            }
            if ($path === 'checkout/sessions/cs_setup_1') {
                return Http::response(['id' => 'cs_setup_1', 'status' => 'complete', 'customer' => 'cus_1', 'setup_intent' => [
                    'id' => 'seti_1', 'status' => 'succeeded',
                    'payment_method' => ['id' => 'pm_1', 'customer' => 'cus_1', 'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2031], 'billing_details' => ['name' => 'Test Rider']],
                ]]);
            }
            if ($path === 'checkout/sessions/cs_pay_1') {
                return Http::response(['id' => 'cs_pay_1', 'status' => 'complete', 'payment_intent' => [
                    'id' => 'pi_owed', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 1000, 'amount_received' => 1000, 'currency' => 'bbd',
                ]]);
            }
            if ($path === 'payment_intents') {
                $n = count($intents) + 1;
                $id = ($data['capture_method'] ?? null) === 'manual' ? "pi_hold_{$n}" : "pi_charge_{$n}";
                $pi = ['id' => $id, 'object' => 'payment_intent', 'amount' => (int) $data['amount'], 'currency' => $data['currency'], 'metadata' => $data['metadata'] ?? []];
                if ($this->intentMode === 'decline') {
                    return Http::response(['error' => ['type' => 'card_error', 'code' => 'card_declined', 'message' => 'Your card was declined.',
                        'payment_intent' => $pi + ['status' => 'requires_payment_method']]], 402);
                }
                if ($this->intentMode === '3ds') {
                    $pi += ['status' => 'requires_action', 'next_action' => ['type' => 'redirect_to_url', 'redirect_to_url' => ['url' => 'https://hooks.stripe.com/3d_secure/x']]];
                } elseif (($data['capture_method'] ?? null) === 'manual') {
                    $pi += ['status' => 'requires_capture', 'amount_capturable' => (int) $data['amount'], 'amount_received' => 0];
                } else {
                    $pi += ['status' => 'succeeded', 'amount_capturable' => 0, 'amount_received' => (int) $data['amount']];
                }
                $intents[$id] = $pi;

                return Http::response($pi);
            }
            if (preg_match('#^payment_intents/([^/]+)/capture$#', $path, $m)) {
                $pi = $intents[$m[1]];
                $amt = (int) ($data['amount_to_capture'] ?? $pi['amount']);
                if ($amt > $pi['amount_capturable']) {
                    return Http::response(['error' => ['type' => 'invalid_request_error', 'message' => 'amount_to_capture exceeds amount_capturable']], 400);
                }

                return Http::response($intents[$m[1]] = array_merge($pi, ['status' => 'succeeded', 'amount_received' => $amt, 'amount_capturable' => 0]));
            }
            if (preg_match('#^payment_intents/([^/]+)/cancel$#', $path, $m)) {
                return Http::response($intents[$m[1]] = array_merge($intents[$m[1]], ['status' => 'canceled', 'amount_capturable' => 0, 'cancellation_reason' => 'requested_by_customer']));
            }
            if ($path === 'refunds') {
                return Http::response(['id' => 're_1', 'object' => 'refund', 'status' => 'succeeded', 'amount' => (int) $data['amount']]);
            }
            if ($path === 'balance') {
                return Http::response(['object' => 'balance']);
            }

            return Http::response(['error' => ['message' => "unexpected {$path}"]], 404);
        });
    }

    private function callsTo(string $path): array
    {
        return array_values(array_filter($this->calls, fn ($c) => $c['path'] === $path));
    }

    // ---------------------------------------------------------------- app flows

    private function addCard(): string
    {
        $res = $this->actingAs($this->rider)->postJson('/api/v1/me/payment-methods', ['lat' => self::BRIDGETOWN[0], 'lng' => self::BRIDGETOWN[1]])->assertCreated();
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_setup_1', $res->json('redirect_url'));
        $this->get(route('payment-methods.return', ['paymentMethod' => $res->json('payment_method.id')]).'?session_id=cs_setup_1')->assertOk()->assertSee('Card saved');

        return $res->json('payment_method.id');
    }

    private function requestCardRide(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->rider)->postJson('/api/v1/trips', $this->tripPayload(self::BRIDGETOWN, self::OISTINS, ['payment_method' => 'card']));
    }

    private function accept(Trip $trip): void
    {
        TripOffer::query()->create(['trip_id' => $trip->id, 'driver_id' => $this->driver->id, 'offered_at' => now(), 'expires_at' => now()->addSeconds(20)]);
        $this->actingAs($this->driver)->postJson("/api/v1/driver/trips/{$trip->public_id}/accept")->assertOk();
    }

    private function driveToCompletion(Trip $trip, int $minutes = 15): Trip
    {
        $this->accept($trip);
        $d = $this->actingAs($this->driver);
        $d->postJson("/api/v1/driver/trips/{$trip->public_id}/arrive")->assertOk();
        $d->postJson("/api/v1/driver/trips/{$trip->public_id}/start", ['pin' => $trip->fresh()->pin])->assertOk();
        $this->travel($minutes)->minutes();
        $d->postJson("/api/v1/driver/trips/{$trip->public_id}/complete", ['lat' => self::OISTINS[0], 'lng' => self::OISTINS[1]])->assertOk();

        return $trip->fresh();
    }

    private function signedWebhook(array $event, ?int $timestamp = null, string $secret = self::WHSEC): \Illuminate\Testing\TestResponse
    {
        $payload = json_encode($event);
        $t = $timestamp ?? time();
        $sig = hash_hmac('sha256', "{$t}.{$payload}", $secret);

        return $this->call('POST', '/api/v1/webhooks/payments/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$t},v1={$sig}",
        ], $payload);
    }

    // ---------------------------------------------------------------- tests

    public function test_card_is_saved_through_stripe_checkout(): void
    {
        $id = $this->addCard();
        $this->actingAs($this->rider)->getJson('/api/v1/me/payment-methods')->assertOk()
            ->assertJsonPath('0.id', $id)->assertJsonPath('0.last4', '4242')->assertJsonPath('0.brand', 'visa');

        $setup = $this->callsTo('checkout/sessions')[0]['data'];
        $this->assertSame('setup', $setup['mode']);
        $this->assertSame('cus_1', $setup['customer']);
        $this->assertStringContainsString('session_id={CHECKOUT_SESSION_ID}', $setup['success_url']);
    }

    public function test_hold_is_a_manual_capture_payment_intent_in_bbd(): void
    {
        $this->addCard();
        $res = $this->requestCardRide()->assertCreated()->assertJsonPath('status', 'requested');
        $trip = Trip::query()->where('public_id', $res->json('id'))->first();

        $pi = $this->callsTo('payment_intents')[0]['data'];
        $this->assertSame('bbd', $pi['currency']);
        $this->assertSame('manual', $pi['capture_method']);
        $this->assertSame((int) round($trip->hold_amount * 100), (int) $pi['amount']);
        $this->assertSame('pm_1', $pi['payment_method']);
        $this->assertSame('cus_1', $pi['customer']);
        $this->assertSame($trip->hold()->public_id, $pi['metadata']['payment']);

        $hold = $trip->hold();
        $this->assertSame('authorized', $hold->status);
        $this->assertSame('pi_hold_1', $hold->gateway_ref);
    }

    public function test_final_fare_is_captured_from_the_hold(): void
    {
        $this->addCard();
        $trip = Trip::query()->where('public_id', $this->requestCardRide()->json('id'))->first();
        $trip = $this->driveToCompletion($trip);

        $this->assertLessThanOrEqual((float) $trip->hold()->authorized_amount, (float) $trip->final_fare);
        $capture = $this->callsTo('payment_intents/pi_hold_1/capture');
        $this->assertCount(1, $capture);
        $this->assertSame((int) round($trip->payable() * 100), (int) $capture[0]['data']['amount_to_capture']);
        $this->assertSame('paid', $trip->payment_status->value);
        $this->assertCount(1, $this->callsTo('payment_intents'), 'no extra charge when the fare is within the hold');
    }

    public function test_fare_above_the_hold_captures_the_hold_and_charges_the_difference(): void
    {
        $this->addCard();
        $trip = Trip::query()->where('public_id', $this->requestCardRide()->json('id'))->first();
        $trip->hold()->update(['authorized_amount' => 5.00]); // pretend the hold was small
        $trip = $this->driveToCompletion($trip, 25);

        // Never asks Stripe to capture more than the hold…
        $this->assertSame(500, (int) $this->callsTo('payment_intents/pi_hold_1/capture')[0]['data']['amount_to_capture']);
        // …and charges the rest to the saved card as a separate payment.
        $charge = $this->callsTo('payment_intents')[1]['data'];
        $this->assertSame('true', (string) $charge['off_session']);
        $this->assertArrayNotHasKey('capture_method', $charge);
        $this->assertSame((int) round(($trip->payable() - 5.00) * 100), (int) $charge['amount']);
        $this->assertSame('paid', $trip->payment_status->value);
        $this->assertSame('captured', Payment::query()->where('trip_id', $trip->id)->where('purpose', 'top_up')->value('status'));
    }

    public function test_cancel_releases_the_hold(): void
    {
        $this->addCard();
        $trip = Trip::query()->where('public_id', $this->requestCardRide()->json('id'))->first();
        $this->actingAs($this->rider)->postJson("/api/v1/trips/{$trip->public_id}/cancel")->assertOk();

        $this->assertCount(1, $this->callsTo('payment_intents/pi_hold_1/cancel'));
        $this->assertSame('voided', $trip->hold()->status);
    }

    public function test_cancellation_fee_is_captured_from_the_hold(): void
    {
        $this->addCard();
        $trip = Trip::query()->where('public_id', $this->requestCardRide()->json('id'))->first();
        $this->accept($trip);
        $this->actingAs($this->rider)->postJson("/api/v1/trips/{$trip->public_id}/cancel")->assertOk()->assertJsonPath('payment_status', 'paid');

        $fee = (float) $trip->fresh()->cancellation_fee;
        $this->assertGreaterThan(0, $fee);
        $this->assertSame((int) round($fee * 100), (int) $this->callsTo('payment_intents/pi_hold_1/capture')[0]['data']['amount_to_capture']);
    }

    public function test_declined_card_cancels_the_request(): void
    {
        $this->addCard();
        $this->intentMode = 'decline';
        $res = $this->requestCardRide()->assertStatus(402)->assertJsonPath('trip.status', 'cancelled');
        $hold = Trip::query()->where('public_id', $res->json('trip.id'))->first()->hold();
        $this->assertSame('failed', $hold->status);
        $this->assertSame('Your card was declined.', $hold->failure_reason);
    }

    public function test_3d_secure_sends_the_rider_to_stripe(): void
    {
        $this->addCard();
        $this->intentMode = '3ds';
        $this->requestCardRide()->assertStatus(202)->assertJsonPath('status', 'pending_payment')
            ->assertJsonPath('payment_action.url', 'https://hooks.stripe.com/3d_secure/x');
        $this->assertArrayHasKey('return_url', $this->callsTo('payment_intents')[0]['data']);
    }

    public function test_signed_webhook_on_the_stripe_address_is_applied(): void
    {
        $this->addCard();
        $trip = Trip::query()->where('public_id', $this->requestCardRide()->json('id'))->first();
        $hold = $trip->hold();

        $this->signedWebhook(['id' => 'evt_1', 'type' => 'payment_intent.canceled', 'data' => ['object' => [
            'id' => 'pi_hold_1', 'object' => 'payment_intent', 'status' => 'canceled', 'amount' => 1000, 'currency' => 'bbd', 'metadata' => ['payment' => $hold->public_id],
        ]]])->assertOk()->assertJsonPath('matched', true);

        $this->assertSame('voided', $hold->fresh()->status);
    }

    public function test_all_four_registered_event_types_are_understood(): void
    {
        $plugin = new StripePayment(['secret_key' => 'sk_test_123', 'webhook_secret' => self::WHSEC]);
        $pi = ['id' => 'pi_x', 'object' => 'payment_intent', 'amount' => 2500, 'amount_capturable' => 2500, 'amount_received' => 2300, 'currency' => 'bbd'];
        $cases = [
            'payment_intent.amount_capturable_updated' => ['authorized', 25.0],
            'payment_intent.succeeded' => ['captured', 23.0],
            'payment_intent.canceled' => ['voided', null],
            'payment_intent.payment_failed' => ['failed', null],
        ];
        foreach ($cases as $type => [$status, $amount]) {
            $payload = json_encode(['id' => 'evt', 'type' => $type, 'data' => ['object' => $pi]]);
            $t = time();
            $req = \Illuminate\Http\Request::create('/x', 'POST', [], [], [], ['HTTP_STRIPE_SIGNATURE' => "t={$t},v1=".hash_hmac('sha256', "{$t}.{$payload}", self::WHSEC)], $payload);
            $r = $plugin->handleWebhook($req);
            $this->assertSame($status, $r->status, $type);
            $this->assertSame('pi_x', $r->gatewayRef);
            if ($amount !== null) {
                $this->assertSame($amount, $r->amount, $type);
            }
        }
    }

    public function test_webhook_with_a_bad_signature_is_rejected(): void
    {
        $event = ['id' => 'evt_1', 'type' => 'payment_intent.canceled', 'data' => ['object' => ['id' => 'pi_x', 'object' => 'payment_intent']]];
        $this->signedWebhook($event, secret: 'whsec_wrong')->assertStatus(400);
        $this->signedWebhook($event, timestamp: time() - 600)->assertStatus(400); // replayed / too old
        $this->call('POST', '/api/v1/webhooks/payments/stripe', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($event))->assertStatus(400);
    }

    public function test_signature_check(): void
    {
        $p = new StripePayment(['webhook_secret' => self::WHSEC]);
        $body = '{"a":1}';
        $sig = hash_hmac('sha256', "1000.{$body}", self::WHSEC);
        $this->assertTrue($p->validSignature($body, "t=1000,v1={$sig}", 1100));
        $this->assertTrue($p->validSignature($body, "t=1000,v1=deadbeef,v1={$sig}", 1100), 'any v1 may match (secret rotation)');
        $this->assertFalse($p->validSignature($body, "t=1000,v1={$sig}", 1000 + 301), 'outside tolerance');
        $this->assertFalse($p->validSignature($body.' ', "t=1000,v1={$sig}", 1100), 'body changed');
        $this->assertFalse($p->validSignature($body, 'garbage', 1100));
    }

    public function test_refund_goes_to_stripe_in_cents(): void
    {
        $this->addCard();
        $trip = $this->driveToCompletion(Trip::query()->where('public_id', $this->requestCardRide()->json('id'))->first());
        $hold = $trip->hold();
        app(\App\Services\PaymentService::class)->refund($hold, 2.50);

        $refund = $this->callsTo('refunds')[0]['data'];
        $this->assertSame('pi_hold_1', $refund['payment_intent']);
        $this->assertSame(250, (int) $refund['amount']);
    }

    public function test_requests_use_the_secret_key_and_idempotency_keys(): void
    {
        $this->addCard();
        $this->requestCardRide()->assertCreated();
        $call = $this->callsTo('payment_intents')[0];
        $this->assertSame('Bearer sk_test_123', $call['headers']['Authorization'][0]);
        $this->assertStringStartsWith('hold-', $call['headers']['Idempotency-Key'][0]);
    }

    public function test_connection_test_reports_mode(): void
    {
        $r = (new StripePayment(['secret_key' => 'sk_test_123', 'webhook_secret' => self::WHSEC]))->test();
        $this->assertTrue($r['ok']);
        $this->assertStringContainsString('test mode', $r['message']);
    }
}
