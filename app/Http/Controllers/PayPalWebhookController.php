<?php

namespace App\Http\Controllers;

use App\Services\Billing\PayPalWebhook;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PayPalWebhookController extends Controller
{
    public function __invoke(Request $request, PayPalWebhook $webhook): Response
    {
        $headers = [];
        foreach (['auth_algo', 'cert_url', 'transmission_id', 'transmission_sig', 'transmission_time'] as $name) {
            $headers[$name] = $request->header('PayPal-'.str_replace('_', '-', $name));
        }
        $webhook->handle($request->getContent(), $headers);

        return response('', 204)->header('Cache-Control', 'no-store');
    }
}
