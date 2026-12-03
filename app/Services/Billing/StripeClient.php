<?php

namespace App\Services\Billing;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class StripeClient
{
    public function configured(): bool
    {
        $mode = config('billing.stripe.mode');
        $secret = (string) config('billing.stripe.secret');
        $webhookSecret = (string) config('billing.stripe.webhook_secret');

        return in_array($mode, ['test', 'live'], true)
            && str_starts_with($webhookSecret, 'whsec_') && strlen($webhookSecret) > 10
            && preg_match('/^(sk|rk)_'.($mode === 'live' ? 'live' : 'test').'_[A-Za-z0-9_]+$/D', $secret) === 1;
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, #[\SensitiveParameter] array $data = [], ?string $idempotencyKey = null): array
    {
        abort_unless($this->configured(), 503, 'Pagamenti non configurati sul server.');
        abort_unless(preg_match('#^/[A-Za-z0-9_/-]+$#D', $path), 502, 'Richiesta al provider non valida.');
        $client = Http::baseUrl('https://api.stripe.com/v1')->acceptJson()->asForm()
            ->withToken((string) config('billing.stripe.secret'))
            ->withHeaders(['Stripe-Version' => config('billing.stripe.api_version')])
            ->connectTimeout(3)->timeout(8)->withoutRedirecting();
        if ($idempotencyKey !== null) {
            $client = $client->withHeaders(['Idempotency-Key' => $idempotencyKey]);
        }
        try {
            $response = $method === 'GET' ? $client->get($path, $data) : $client->post($path, $data);
        } catch (ConnectionException) {
            abort(503, 'Provider pagamenti temporaneamente non disponibile. Riprova la stessa richiesta.');
        }
        abort_unless($response->successful() && strlen($response->body()) <= 1048576, 502, 'Risposta del provider pagamenti non valida.');
        $result = $response->json();
        abort_unless(is_array($result), 502, 'Risposta del provider pagamenti non valida.');
        if (array_key_exists('livemode', $result)) {
            abort_unless($result['livemode'] === (config('billing.stripe.mode') === 'live'), 502, 'Ambiente del provider pagamenti non corrispondente.');
        }

        return $result;
    }

    public function identifier(mixed $value, string $prefix): string
    {
        $id = is_array($value) ? ($value['id'] ?? '') : $value;
        abort_unless(is_string($id) && preg_match('/^'.preg_quote($prefix, '/').'_[A-Za-z0-9_]{1,220}$/D', $id), 502, 'Identificativo del provider non valido.');

        return $id;
    }

    public function hostedUrl(mixed $value, string $host): string
    {
        $parts = is_string($value) ? parse_url($value) : false;
        abort_unless(is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ($parts['host'] ?? '') === $host
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port']), 502, 'URL del provider non valido.');

        return $value;
    }

    /** @param array<string, mixed> $price
     * @param  array<string, mixed>  $plan
     */
    public function assertPrice(array $price, array $plan, bool $requireActive = false): void
    {
        abort_unless(($price['id'] ?? null) === $plan['stripe_price_id'] && ($price['currency'] ?? null) === $plan['currency']
            && ($price['unit_amount'] ?? null) === $plan['monthly_price_cents'] && ($price['type'] ?? null) === 'recurring'
            && ($price['billing_scheme'] ?? null) === 'per_unit' && empty($price['transform_quantity']) && empty($price['custom_unit_amount'])
            && ($price['recurring']['interval'] ?? null) === 'month' && ($price['recurring']['interval_count'] ?? null) === 1
            && ($price['recurring']['usage_type'] ?? null) === 'licensed' && (! $requireActive || ($price['active'] ?? null) === true),
            422, 'Il prezzo Stripe non corrisponde al piano mensile configurato.');
        abort_unless(($price['livemode'] ?? null) === (config('billing.stripe.mode') === 'live'), 422, 'Ambiente del prezzo Stripe non corrispondente.');
    }
}
