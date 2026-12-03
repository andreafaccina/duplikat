<?php

namespace App\Http\Controllers;

use App\Services\Billing\StripeWebhook;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class StripeWebhookController extends Controller
{
    public function __invoke(Request $request, StripeWebhook $webhook): Response
    {
        $webhook->handle($request->getContent(), (string) $request->header('Stripe-Signature'));

        return response()->noContent()->header('Cache-Control', 'no-store');
    }
}
