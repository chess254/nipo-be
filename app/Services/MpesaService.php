<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Order;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Safaricom Daraja integration — STK push collections and the
 * callback webhook that settles orders.
 *
 * Flow: order placed → stkPush() sends the customer an M-Pesa prompt
 * → Daraja POSTs the result to /api/webhooks/mpesa → we settle the
 * order through the same OrderService path the dev confirm endpoint
 * uses, so ledger/ticket issuance is identical either way.
 */
class MpesaService
{
    private const SANDBOX_BASE = 'https://sandbox.safaricom.co.ke';

    private const PRODUCTION_BASE = 'https://api.safaricom.co.ke';

    /** True when all credentials needed for a live push are present. */
    public function isConfigured(): bool
    {
        $c = config('services.mpesa');

        return ! empty($c['consumer_key'])
            && ! empty($c['consumer_secret'])
            && ! empty($c['shortcode'])
            && ! empty($c['passkey']);
    }

    /**
     * Sends an STK push for a pending order and stores Daraja's
     * CheckoutRequestID on the order — that ID is the idempotency key
     * the callback uses to find the order.
     */
    public function stkPush(Order $order): void
    {
        if (! $this->isConfigured()) {
            throw ApiException::unprocessable('M-Pesa is not configured.');
        }

        $phone = $this->normalizePhone($order->phone);
        $timestamp = now()->format('YmdHis');
        $password = base64_encode(
            $this->shortCode().$this->passkey().$timestamp
        );

        $response = Http::withToken($this->accessToken())
            ->acceptJson()
            ->post($this->baseUrl().'/mpesa/stkpush/v1/processrequest', [
                'BusinessShortCode' => $this->shortCode(),
                'Password' => $password,
                'Timestamp' => $timestamp,
                'TransactionType' => 'CustomerPayBillOnline',
                'Amount' => (int) round((float) $order->total),
                'PartyA' => $phone,
                'PartyB' => $this->shortCode(),
                'PhoneNumber' => $phone,
                'CallBackURL' => $this->callbackUrl(),
                'AccountReference' => $order->order_code,
                'TransactionDesc' => 'Nipo '.$order->order_code,
            ]);

        $data = $response->json() ?? [];

        if (! $response->successful() || ($data['ResponseCode'] ?? '0') !== '0') {
            Log::warning('M-Pesa STK push failed', [
                'order' => $order->order_code,
                'response' => $data,
            ]);
            throw ApiException::unprocessable(
                $data['errorMessage'] ?? 'Could not reach M-Pesa. Try again.'
            );
        }

        $order->update(['checkout_request_id' => $data['CheckoutRequestID']]);
    }

    /**
     * Handles the Daraja callback. Always acknowledges with 200 so
     * Daraja doesn't retry storms; unknown orders are logged, not fatal.
     *
     * @return array{settled: bool, order_code: string|null}
     */
    public function handleCallback(array $payload): array
    {
        $callback = $payload['Body']['stkCallback'] ?? null;

        if (! is_array($callback)) {
            Log::warning('M-Pesa callback missing stkCallback', ['payload' => $payload]);

            return ['settled' => false, 'order_code' => null];
        }

        $checkoutRequestId = $callback['CheckoutRequestID'] ?? null;
        $resultCode = (string) ($callback['ResultCode'] ?? '1');
        $success = $resultCode === '0';

        $order = $checkoutRequestId
            ? Order::where('checkout_request_id', $checkoutRequestId)->first()
            : null;

        if (! $order) {
            Log::warning('M-Pesa callback for unknown checkout request', [
                'checkout_request_id' => $checkoutRequestId,
            ]);

            return ['settled' => false, 'order_code' => null];
        }

        // Idempotent: only pending orders settle — Daraja retries and
        // duplicate callbacks are no-ops.
        if (! $order->isPending()) {
            return ['settled' => false, 'order_code' => $order->order_code];
        }

        app(OrderService::class)->confirmPayment($order, $order->user, $success);

        return ['settled' => true, 'order_code' => $order->order_code];
    }

    /** +254712345678 / 0712345678 / 254712345678 → 254712345678 */
    private function normalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';

        if (str_starts_with($digits, '0')) {
            $digits = '254'.substr($digits, 1);
        } elseif (str_starts_with($digits, '7') || str_starts_with($digits, '1')) {
            $digits = '254'.$digits;
        }

        return $digits;
    }

    private function accessToken(): string
    {
        return Cache::remember('mpesa.access_token', 3300, function () {
            $response = Http::withBasicAuth(
                $this->consumerKey(),
                $this->consumerSecret()
            )->get($this->baseUrl().'/oauth/v1/generate?grant_type=client_credentials');

            $token = $response->json('access_token');

            if (! $token) {
                throw ApiException::unprocessable('M-Pesa authentication failed.');
            }

            return $token;
        });
    }

    private function callbackUrl(): string
    {
        return config('services.mpesa.callback_url')
            ?: route('webhooks.mpesa');
    }

    private function baseUrl(): string
    {
        return config('services.mpesa.env') === 'production'
            ? self::PRODUCTION_BASE
            : self::SANDBOX_BASE;
    }

    private function shortCode(): string
    {
        return (string) config('services.mpesa.shortcode');
    }

    private function passkey(): string
    {
        return (string) config('services.mpesa.passkey');
    }

    private function consumerKey(): string
    {
        return (string) config('services.mpesa.consumer_key');
    }

    private function consumerSecret(): string
    {
        return (string) config('services.mpesa.consumer_secret');
    }
}
