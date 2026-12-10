<!doctype html>
<html lang="it">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Ricevuta Duplikat #{{ $receipt->id }}</title></head>
<body>
<main>
    <h1>Duplikat · Ricevuta di pagamento #{{ $receipt->id }}</h1>
    <p>Riepilogo di un pagamento verificato presso il provider. Questo documento non è una fattura fiscale.</p>
    <dl>
        <dt>Provider</dt><dd>{{ match ($receipt->provider) { 'stripe' => 'Stripe', 'paypal' => 'PayPal', default => 'Banca Sella / Axerve' } }}</dd>
        <dt>Riferimento del provider</dt><dd>{{ $receipt->provider_reference }}</dd>
        <dt>Importo registrato</dt><dd>{{ intdiv($receipt->amount_cents, 100) }},{{ str_pad((string) ($receipt->amount_cents % 100), 2, '0', STR_PAD_LEFT) }} {{ strtoupper($receipt->currency) }}</dd>
        <dt>Data del pagamento</dt><dd>{{ $receipt->paid_at->utc()->format('d/m/Y H:i:s') }} UTC</dd>
    </dl>
    <p>Eventuali documenti fiscali sono emessi separatamente dal soggetto tenuto all’emissione. Rimborsi successivi non modificano il pagamento originale riportato qui.</p>
    <p><a href="/">Torna al tuo account Duplikat</a></p>
</main>
</body>
</html>
