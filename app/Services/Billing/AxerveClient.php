<?php

namespace App\Services\Billing;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class AxerveClient
{
    public function configured(): bool
    {
        return in_array(config('axerve.mode'), ['sandbox', 'live'], true)
            && preg_match('/^[A-Za-z0-9_-]{1,80}$/D', (string) config('axerve.shop_login')) === 1
            && strlen((string) config('axerve.api_key')) >= 10
            && ! preg_match('/[\r\n]/', (string) config('axerve.api_key'))
            && config('axerve.recurring_enabled') === true;
    }

    public function paymentId(mixed $value): string
    {
        abort_unless(is_string($value) && preg_match('/^[0-9]{1,40}$/D', $value), 422, 'Identificativo pagamento Axerve non valido.');

        return $value;
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function request(string $method, string $path, #[\SensitiveParameter] array $data = [], #[\SensitiveParameter] ?string $paymentToken = null): array
    {
        abort_unless($this->configured(), 503, 'Banca Sella / Axerve non configurata per i pagamenti ricorrenti.');
        abort_unless(in_array($path, ['/payment/create', '/payment/submit', '/payment/refund'], true) || preg_match('#^/payment/detail/[0-9]{1,40}$#D', $path), 422, 'Operazione Axerve non valida.');
        $host = config('axerve.mode') === 'sandbox' ? 'https://sandbox.gestpay.net' : 'https://ecomms2s.sella.it';
        $client = Http::baseUrl($host.'/api/v1')->acceptJson()->asJson()->connectTimeout(3)->timeout(10)->withoutRedirecting();
        if ($paymentToken === null) {
            $client = $client->withHeaders(['Authorization' => 'apikey '.config('axerve.api_key')]);
        } else {
            abort_unless(preg_match('/^[A-Za-z0-9_-]{10,256}$/D', $paymentToken), 502, 'Sessione Axerve non valida.');
            $client = $client->withHeaders(['PaymentToken' => $paymentToken]);
        }
        try {
            $response = $method === 'GET' ? $client->get($path) : $client->post($path, $data);
        } catch (ConnectionException) {
            abort(503, 'Risposta Axerve non disponibile: la richiesta rimane da verificare, senza nuovo addebito automatico.');
        }
        abort_unless($response->successful() && strlen($response->body()) <= 1048576, 502, 'Risposta Axerve non valida.');
        $result = $response->json();
        abort_unless(is_array($result) && is_array($result['payload'] ?? null) && (string) ($result['error']['code'] ?? '') === '0', 502, 'Operazione Axerve non confermata.');

        return $result['payload'];
    }

    public function hostedUrl(mixed $value): string
    {
        $parts = is_string($value) ? parse_url($value) : false;
        $host = config('axerve.mode') === 'sandbox' ? 'sandbox-web.axerve.com' : 'web.axerve.com';
        abort_unless(is_array($parts) && ($parts['scheme'] ?? null) === 'https' && ($parts['host'] ?? null) === $host
            && str_starts_with($parts['path'] ?? '', '/orchestra/checkout/') && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['port']),
            502, 'URL di pagamento Axerve non valido.');

        return $value;
    }

    public function minorUnits(mixed $value): int
    {
        abort_unless(is_string($value) && preg_match('/^[0-9]{1,9}(\.[0-9]{1,2})?$/D', $value), 422, 'Importo Axerve non valido.');
        $parts = explode('.', $value, 2);

        return (int) $parts[0] * 100 + (int) str_pad($parts[1] ?? '', 2, '0');
    }

    public function amount(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }
}
