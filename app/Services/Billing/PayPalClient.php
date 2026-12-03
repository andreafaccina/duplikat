<?php

namespace App\Services\Billing;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class PayPalClient
{
    private ?string $accessToken = null;

    public function configured(): bool
    {
        return in_array(config('paypal.mode'), ['sandbox', 'live'], true)
            && is_string(config('paypal.client_id')) && strlen((string) config('paypal.client_id')) >= 3
            && is_string(config('paypal.secret')) && strlen((string) config('paypal.secret')) >= 3
            && preg_match('/^[A-Za-z0-9_-]{3,160}$/D', (string) config('paypal.webhook_id')) === 1;
    }

    public function origin(): string
    {
        return config('paypal.mode') === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, #[\SensitiveParameter] array $data = [], ?string $requestId = null): array
    {
        abort_unless($this->configured(), 503, 'PayPal non configurato sul server.');
        abort_unless(preg_match('#^/v1/[A-Za-z0-9_/-]+$#D', $path), 502, 'Richiesta PayPal non valida.');
        $client = Http::baseUrl($this->origin())->acceptJson()->asJson()->withToken($this->token())
            ->withHeaders(['Prefer' => 'return=representation'])
            ->connectTimeout(3)->timeout(8)->withoutRedirecting();
        if ($requestId !== null) {
            $client = $client->withHeaders(['PayPal-Request-Id' => $requestId]);
        }
        try {
            $response = $method === 'GET' ? $client->get($path, $data) : $client->post($path, $data);
        } catch (ConnectionException) {
            abort(503, 'PayPal temporaneamente non disponibile. Riprova la stessa richiesta.');
        }
        abort_unless($response->successful() && strlen($response->body()) <= 1048576, 502, 'Risposta PayPal non valida.');
        if ($response->status() === 204) {
            return [];
        }
        $result = $response->json();
        abort_unless(is_array($result), 502, 'Risposta PayPal non valida.');

        return $result;
    }

    public function identifier(mixed $value, string $prefix = 'I'): string
    {
        abort_unless(is_string($value) && preg_match('/^'.preg_quote($prefix, '/').'[-][A-Z0-9]{3,60}$/D', $value), 502, 'Identificativo PayPal non valido.');

        return $value;
    }

    public function approvalUrl(mixed $value): string
    {
        $parts = is_string($value) ? parse_url($value) : false;
        $host = config('paypal.mode') === 'live' ? 'www.paypal.com' : 'www.sandbox.paypal.com';
        abort_unless(is_array($parts) && ($parts['scheme'] ?? null) === 'https' && ($parts['host'] ?? null) === $host
            && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port']), 502, 'URL PayPal non valido.');

        return $value;
    }

    public function minorUnits(mixed $value): int
    {
        abort_unless(is_string($value) && preg_match('/^([0-9]{1,10})(?:\.([0-9]{1,2}))?$/D', $value, $matches), 422, 'Importo PayPal non valido.');

        return ((int) $matches[1]) * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    /** @param array<string, mixed> $remote
     * @param  array<string, mixed>  $snapshot
     */
    public function assertPlan(array $remote, array $snapshot, bool $requireActive = true): void
    {
        $cycles = $remote['billing_cycles'] ?? [];
        abort_unless(($remote['id'] ?? null) === ($snapshot['paypal_plan_id'] ?? null)
            && ($requireActive ? ($remote['status'] ?? null) === 'ACTIVE' : in_array($remote['status'] ?? null, ['ACTIVE', 'INACTIVE'], true))
            && is_array($cycles) && count($cycles) === 1 && ($cycles[0]['tenure_type'] ?? null) === 'REGULAR'
            && ($cycles[0]['sequence'] ?? null) === 1 && ($cycles[0]['total_cycles'] ?? null) === 0
            && ($cycles[0]['frequency']['interval_unit'] ?? null) === 'MONTH' && ($cycles[0]['frequency']['interval_count'] ?? null) === 1
            && ($remote['payment_preferences']['auto_bill_outstanding'] ?? null) === false
            && ! isset($cycles[0]['pricing_scheme']['pricing_model']) && empty($cycles[0]['pricing_scheme']['tiers'])
            && empty($remote['quantity_supported'])
            && (empty($remote['taxes']) || preg_match('/^0(?:\.0+)?$/D', (string) ($remote['taxes']['percentage'] ?? ''))), 422, 'Il piano PayPal deve essere mensile fisso, senza prove gratuite o supplementi.');
        $price = $cycles[0]['pricing_scheme']['fixed_price'] ?? [];
        abort_unless(($price['currency_code'] ?? null) === strtoupper($snapshot['currency'])
            && $this->minorUnits($price['value'] ?? null) === (int) $snapshot['monthly_price_cents'], 422, 'Il prezzo PayPal non corrisponde al piano configurato.');
        $setup = $remote['payment_preferences']['setup_fee'] ?? null;
        abort_if(is_array($setup) && $this->minorUnits($setup['value'] ?? null) !== 0, 422, 'I costi di attivazione PayPal non sono supportati.');
    }

    private function token(): string
    {
        if ($this->accessToken !== null) {
            return $this->accessToken;
        }
        try {
            $response = Http::asForm()->acceptJson()->withBasicAuth((string) config('paypal.client_id'), (string) config('paypal.secret'))
                ->connectTimeout(3)->timeout(8)->withoutRedirecting()->post($this->origin().'/v1/oauth2/token', ['grant_type' => 'client_credentials']);
        } catch (ConnectionException) {
            abort(503, 'PayPal temporaneamente non disponibile.');
        }
        $value = strlen($response->body()) <= 16384 ? $response->json('access_token') : null;
        abort_unless($response->successful() && is_string($value) && strlen($value) >= 3 && strlen($value) <= 8192
            && ($response->json('token_type') === 'Bearer'), 502, 'Autorizzazione PayPal non valida.');

        return $this->accessToken = $value;
    }
}
