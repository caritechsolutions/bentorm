<?php

namespace App\Plugins\Payment;

use App\Enums\GatewayType;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Plugins\AbstractPlugin;
use App\Plugins\CardSetupResult;
use App\Plugins\Contracts\PaymentPlugin;
use App\Plugins\PaymentResult;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Stripe (PaymentIntents API, called directly over HTTPS — no SDK).
 *
 *   Saved cards  Checkout Session in setup mode (hosted by Stripe) → PaymentMethod pm_… on a Customer cus_…
 *   Ride hold    PaymentIntent, capture_method=manual, confirmed with the saved card (3-D Secure → redirect)
 *   Ride end     capture with amount_to_capture ≤ the hold (Stripe releases the rest). A fare above the hold is
 *                never sent to capture: PaymentService captures the hold and charges the difference separately.
 *   Cancelled    cancel the PaymentIntent (releases the hold)
 *   Owed amount  Checkout Session in payment mode (hosted page)
 *   Webhook      Stripe-Signature verified (HMAC-SHA256, 5-minute tolerance) before anything is trusted
 *
 * Every PaymentIntent carries metadata[payment] = our payment public id, so webhooks can always be matched.
 */
class StripePayment extends AbstractPlugin implements PaymentPlugin
{
    public const API = 'https://api.stripe.com/v1/';

    public const API_VERSION = '2024-06-20';

    /** Seconds a webhook signature stays valid. */
    public const TOLERANCE = 300;

    /** Currencies with no minor unit (amounts are sent as-is). */
    private const ZERO_DECIMAL = ['bif', 'clp', 'djf', 'gnf', 'jpy', 'kmf', 'krw', 'mga', 'pyg', 'rwf', 'ugx', 'vnd', 'vuv', 'xaf', 'xof', 'xpf'];

    public static function key(): string { return 'stripe'; }

    public static function name(): string { return 'Stripe'; }

    public static function type(): GatewayType { return GatewayType::Payment; }

    public static function description(): string
    {
        return 'Card payments through Stripe: saved cards, holds at booking, capture at the end, refunds. Webhook URL: /api/v1/webhooks/payments/stripe';
    }

    public static function configSchema(): array
    {
        return [
            ['key' => 'secret_key', 'label' => 'Secret key (sk_test_… or sk_live_…)', 'type' => 'secret', 'required' => true],
            ['key' => 'webhook_secret', 'label' => 'Webhook signing secret (whsec_…)', 'type' => 'secret', 'required' => true],
            ['key' => 'statement_descriptor', 'label' => 'Card statement suffix (optional, max 22 chars)', 'type' => 'string'],
        ];
    }

    public static function supportsSavedCards(): bool { return true; }

    public static function supportsRefunds(): bool { return true; }

    // ================================================================ saved cards

    public function startCardSetup(PaymentMethod $method, array $context): CardSetupResult
    {
        $customer = $this->customerFor($method, $context['customer'] ?? []);
        $return = $context['return_url'];

        $session = $this->post('checkout/sessions', [
            'mode' => 'setup',
            'customer' => $customer,
            'payment_method_types' => ['card'],
            'success_url' => $this->withParam($return, 'session_id={CHECKOUT_SESSION_ID}'),
            'cancel_url' => $this->withParam($return, 'cancelled=1'),
            'metadata' => ['payment_method' => $method->public_id],
            'setup_intent_data' => ['metadata' => ['payment_method' => $method->public_id]],
        ], 'setup-'.$method->public_id)->throw()->json();

        $method->forceFill(['payload' => array_merge($method->payload ?? [], ['customer' => $customer])])->save();

        return CardSetupResult::redirect($session['url'], $session['id']);
    }

    public function completeCardSetup(PaymentMethod $method, Request $request): CardSetupResult
    {
        if (! $method->setup_ref) {
            return CardSetupResult::failed('Card setup was not started.');
        }
        $session = $this->get('checkout/sessions/'.$method->setup_ref, ['expand' => ['setup_intent.payment_method']])->throw()->json();
        $intent = $session['setup_intent'] ?? null;

        if (($intent['status'] ?? null) !== 'succeeded') {
            if ($request->boolean('cancelled') || ($session['status'] ?? null) === 'expired') {
                return CardSetupResult::failed('Card was not saved.');
            }

            return new CardSetupResult(CardSetupResult::PENDING);
        }

        $pm = $intent['payment_method'];
        $card = $pm['card'] ?? [];
        $method->forceFill(['payload' => array_merge($method->payload ?? [], ['customer' => $session['customer'] ?? $pm['customer'] ?? null])])->save();

        return CardSetupResult::active($pm['id'], $card['brand'] ?? 'card', $card['last4'] ?? null,
            isset($card['exp_month']) ? (int) $card['exp_month'] : null, isset($card['exp_year']) ? (int) $card['exp_year'] : null,
            $pm['billing_details']['name'] ?? null);
    }

    // ================================================================ holds & charges

    /** Hold the amount on the saved card: PaymentIntent with capture_method=manual, confirmed now. */
    public function authorize(Payment $payment, PaymentMethod $method, array $context): PaymentResult
    {
        return $this->intent($payment, $method, [
            'capture_method' => 'manual',
            'return_url' => $context['return_url'],
            'description' => $context['description'] ?? null,
        ], 'hold-'.$payment->public_id);
    }

    /** Capture the final amount (≤ the hold). The uncaptured remainder is released by Stripe. */
    public function capture(Payment $payment, float $amount): PaymentResult
    {
        if ($amount > (float) $payment->authorized_amount + 0.001) {
            // Never ask Stripe for more than the hold; the caller charges any difference separately.
            return PaymentResult::failed('Capture exceeds the authorised amount.', $payment->gateway_ref);
        }
        $res = $this->post("payment_intents/{$payment->gateway_ref}/capture", [
            'amount_to_capture' => $this->minor($amount, $payment->currency),
        ], 'capture-'.$payment->public_id);

        return $this->fromIntentResponse($res, $payment->currency);
    }

    /** Release the hold. */
    public function void(Payment $payment): PaymentResult
    {
        $res = $this->post("payment_intents/{$payment->gateway_ref}/cancel", ['cancellation_reason' => 'requested_by_customer'], 'cancel-'.$payment->public_id);
        $body = $res->json() ?? [];
        // Already cancelled (e.g. expired) counts as released.
        if ($res->failed() && ($body['error']['payment_intent']['status'] ?? null) === 'canceled') {
            return PaymentResult::voided($payment->gateway_ref);
        }

        return $this->fromIntentResponse($res, $payment->currency);
    }

    /** Charge the saved card now (fare above the hold, tips, cancellation fees, amounts owed). */
    public function charge(Payment $payment, PaymentMethod $method, array $context): PaymentResult
    {
        return $this->intent($payment, $method, [
            'off_session' => 'true',
            'description' => $context['description'] ?? null,
        ], 'charge-'.$payment->public_id);
    }

    // ================================================================ one-off hosted payment

    public function initiate(Payment $payment, array $context): PaymentResult
    {
        $return = $context['return_url'];
        $session = $this->post('checkout/sessions', array_filter([
            'mode' => 'payment',
            'payment_method_types' => ['card'],
            'customer_email' => $context['customer']['email'] ?? null,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => $this->currency($payment->currency),
                    'unit_amount' => $this->minor((float) $payment->amount, $payment->currency),
                    'product_data' => ['name' => $context['description'] ?? 'Ride Coop'],
                ],
            ]],
            'payment_intent_data' => array_filter([
                'metadata' => ['payment' => $payment->public_id],
                'statement_descriptor_suffix' => $this->descriptor(),
            ]),
            'metadata' => ['payment' => $payment->public_id],
            'success_url' => $this->withParam($return, 'session_id={CHECKOUT_SESSION_ID}'),
            'cancel_url' => $this->withParam($return, 'cancelled=1'),
        ]), 'checkout-'.$payment->public_id)->throw()->json();

        return PaymentResult::redirect($session['url'], $session['id']);
    }

    public function verifyReturn(Payment $payment, Request $request): PaymentResult
    {
        $ref = (string) $payment->gateway_ref;

        if (str_starts_with($ref, 'cs_')) {
            $session = $this->get("checkout/sessions/{$ref}", ['expand' => ['payment_intent']])->throw()->json();
            $intent = $session['payment_intent'] ?? null;
            if (is_array($intent)) {
                return $this->fromIntent($intent, $payment->currency);
            }

            return ($session['status'] ?? null) === 'expired' || $request->boolean('cancelled')
                ? PaymentResult::failed('Payment was not completed.', $ref)
                : PaymentResult::pending($ref);
        }

        return $this->fromIntentResponse($this->get("payment_intents/{$ref}"), $payment->currency);
    }

    // ================================================================ webhook

    public function handleWebhook(Request $request): ?PaymentResult
    {
        $payload = $request->getContent();
        if (! $this->validSignature($payload, (string) $request->header('Stripe-Signature'))) {
            Log::warning('Stripe webhook rejected: bad signature');
            abort(400, 'Invalid signature.');
        }

        $event = json_decode($payload, true) ?: [];
        $type = $event['type'] ?? '';
        $object = $event['data']['object'] ?? [];
        Log::info('Stripe webhook received', ['event' => $event['id'] ?? null, 'type' => $type, 'object' => $object['id'] ?? null]);

        if (($object['object'] ?? null) !== 'payment_intent') {
            return null;
        }
        $currency = $object['currency'] ?? 'bbd';

        return match ($type) {
            'payment_intent.amount_capturable_updated' => ($object['amount_capturable'] ?? 0) > 0
                ? PaymentResult::authorized($this->major($object['amount_capturable'], $currency), $object['id'], $this->rawOf($object))
                : null,
            'payment_intent.succeeded' => PaymentResult::captured($object['id'], $this->rawOf($object), $this->major($object['amount_received'] ?? 0, $currency)),
            'payment_intent.canceled' => PaymentResult::voided($object['id'], $this->rawOf($object)),
            'payment_intent.payment_failed' => PaymentResult::failed($object['last_payment_error']['message'] ?? 'Payment failed.', $object['id'], $this->rawOf($object)),
            default => null,
        };
    }

    /** Stripe-Signature: "t=…,v1=…[,v1=…]" — HMAC-SHA256 of "{t}.{payload}" with the endpoint's signing secret. */
    public function validSignature(string $payload, string $header, ?int $now = null): bool
    {
        $secret = (string) $this->cfg('webhook_secret');
        if ($secret === '' || $header === '') {
            return false;
        }
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't') {
                $timestamp = ctype_digit($v) ? (int) $v : null;
            } elseif ($k === 'v1') {
                $signatures[] = $v;
            }
        }
        if ($timestamp === null || ! $signatures || abs(($now ?? time()) - $timestamp) > self::TOLERANCE) {
            return false;
        }
        $expected = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
        foreach ($signatures as $sig) {
            if (hash_equals($expected, $sig)) {
                return true;
            }
        }

        return false;
    }

    // ================================================================ refunds

    public function refund(Payment $payment, float $amount): PaymentResult
    {
        $res = $this->post('refunds', [
            'payment_intent' => $payment->gateway_ref,
            'amount' => $this->minor($amount, $payment->currency),
            'metadata' => ['payment' => $payment->public_id],
        ], 'refund-'.$payment->public_id.'-'.$this->minor($amount, $payment->currency).'-'.now()->timestamp);

        $body = $res->json() ?? [];
        if ($res->failed() || in_array($body['status'] ?? null, ['failed', 'canceled'], true)) {
            return PaymentResult::failed($body['error']['message'] ?? 'Refund failed.', $payment->gateway_ref);
        }

        return PaymentResult::refunded($payment->gateway_ref, $amount);
    }

    public function test(array $context = []): array
    {
        $key = (string) $this->cfg('secret_key');
        if ($key === '') {
            return ['ok' => false, 'message' => 'Secret key is missing.'];
        }
        $res = $this->get('balance');
        if ($res->failed()) {
            return ['ok' => false, 'message' => 'Stripe rejected the key: '.($res->json('error.message') ?? 'HTTP '.$res->status())];
        }
        $mode = str_starts_with($key, 'sk_live_') || str_starts_with($key, 'rk_live_') ? 'LIVE' : 'test';
        $hook = $this->cfg('webhook_secret') ? 'webhook secret set' : 'webhook secret MISSING';

        return ['ok' => (bool) $this->cfg('webhook_secret'), 'message' => "Connected to Stripe ({$mode} mode); {$hook}."];
    }

    // ================================================================ internals

    /** Create and confirm a PaymentIntent on a saved card. */
    private function intent(Payment $payment, PaymentMethod $method, array $extra, string $idempotency): PaymentResult
    {
        $customer = $method->payload['customer'] ?? null;
        $res = $this->post('payment_intents', array_filter([
            'amount' => $this->minor((float) $payment->amount, $payment->currency),
            'currency' => $this->currency($payment->currency),
            'customer' => $customer,
            'payment_method' => $method->token,
            'payment_method_types' => ['card'],
            'confirm' => 'true',
            'metadata' => array_filter([
                'payment' => $payment->public_id,
                'purpose' => $payment->purpose,
                'trip' => $payment->trip?->public_id,
                'order' => $payment->order_id ? (string) $payment->order_id : null,
            ]),
            'statement_descriptor_suffix' => $this->descriptor(),
        ] + array_filter($extra)), $idempotency);

        return $this->fromIntentResponse($res, $payment->currency);
    }

    private function fromIntentResponse(Response $res, ?string $currency): PaymentResult
    {
        $body = $res->json() ?? [];
        if ($res->successful()) {
            return $this->fromIntent($body, $currency);
        }
        $error = $body['error'] ?? [];
        // Card errors (402) carry the PaymentIntent; anything else is a gateway/config problem.
        if (isset($error['payment_intent']) && is_array($error['payment_intent'])) {
            $intent = $error['payment_intent'];
            if (($intent['status'] ?? null) === 'requires_action') {
                return $this->fromIntent($intent, $currency);
            }

            return PaymentResult::failed($error['message'] ?? 'Card declined.', $intent['id'] ?? null, $this->rawOf($intent));
        }
        if ($res->status() >= 500 || $res->status() === 429) {
            $res->throw(); // network-ish: PaymentService turns this into "could not be reached"
        }
        Log::warning('Stripe request rejected', ['status' => $res->status(), 'error' => $error['message'] ?? null, 'code' => $error['code'] ?? null]);

        return PaymentResult::failed($error['message'] ?? 'The payment was not accepted.');
    }

    private function fromIntent(array $pi, ?string $currency): PaymentResult
    {
        $id = $pi['id'] ?? null;
        $currency = $pi['currency'] ?? $currency;
        $raw = $this->rawOf($pi);

        return match ($pi['status'] ?? null) {
            'requires_capture' => PaymentResult::authorized($this->major($pi['amount_capturable'] ?? $pi['amount'] ?? 0, $currency), $id, $raw),
            'succeeded' => PaymentResult::captured($id, $raw, $this->major($pi['amount_received'] ?? $pi['amount'] ?? 0, $currency)),
            'canceled' => PaymentResult::voided($id, $raw),
            'requires_action' => ($url = $pi['next_action']['redirect_to_url']['url'] ?? null)
                ? PaymentResult::redirect($url, $id, $raw)
                : PaymentResult::failed('This card needs the cardholder to confirm the payment.', $id, $raw),
            'processing' => PaymentResult::pending($id, $raw),
            default => PaymentResult::failed($pi['last_payment_error']['message'] ?? 'Card declined.', $id, $raw),
        };
    }

    /** One Stripe customer per rider per gateway, reused across their cards. */
    private function customerFor(PaymentMethod $method, array $customer): string
    {
        $existing = PaymentMethod::query()->where('user_id', $method->user_id)->where('gateway_id', $method->gateway_id)
            ->whereKeyNot($method->id)->get()->map(fn (PaymentMethod $m) => $m->payload['customer'] ?? null)->filter()->first();
        if ($existing) {
            return $existing;
        }

        return $this->post('customers', array_filter([
            'name' => $customer['name'] ?? null,
            'email' => $customer['email'] ?? null,
            'phone' => $customer['phone'] ?? null,
            'metadata' => ['user' => (string) ($customer['id'] ?? $method->user_id)],
        ]), 'customer-'.$method->user_id.'-'.$method->gateway_id)->throw()->json('id');
    }

    /** Only what we need from Stripe objects (no card data is stored). */
    private function rawOf(array $o): array
    {
        return array_filter([
            'id' => $o['id'] ?? null,
            'status' => $o['status'] ?? null,
            'amount' => $o['amount'] ?? null,
            'amount_capturable' => $o['amount_capturable'] ?? null,
            'amount_received' => $o['amount_received'] ?? null,
            'currency' => $o['currency'] ?? null,
            'metadata' => $o['metadata'] ?? null,
        ], fn ($v) => $v !== null);
    }

    private function http()
    {
        return Http::withToken((string) $this->cfg('secret_key'))
            ->withHeaders(['Stripe-Version' => self::API_VERSION])
            ->acceptJson()->asForm()->timeout(30)->connectTimeout(10);
    }

    private function post(string $path, array $data, ?string $idempotencyKey = null): Response
    {
        $req = $this->http();
        if ($idempotencyKey) {
            $req = $req->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }

        return $req->post(self::API.$path, $data);
    }

    private function get(string $path, array $query = []): Response
    {
        return $this->http()->get(self::API.$path, $query);
    }

    private function currency(?string $c): string
    {
        return strtolower($c ?: 'BBD');
    }

    public function minor(float $amount, ?string $currency): int
    {
        return in_array($this->currency($currency), self::ZERO_DECIMAL, true) ? (int) round($amount) : (int) round($amount * 100);
    }

    public function major(int|float $minor, ?string $currency): float
    {
        return in_array($this->currency($currency), self::ZERO_DECIMAL, true) ? (float) $minor : round($minor / 100, 2);
    }

    private function descriptor(): ?string
    {
        $d = trim((string) $this->cfg('statement_descriptor'));

        return $d === '' ? null : mb_substr(preg_replace('/[<>\\\\\'"*]/', '', $d), 0, 22);
    }

    private function withParam(string $url, string $param): string
    {
        return $url.(str_contains($url, '?') ? '&' : '?').$param;
    }
}
