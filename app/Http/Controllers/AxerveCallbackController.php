<?php

namespace App\Http\Controllers;

use App\Services\Billing\AxervePayments;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AxerveCallbackController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, AxervePayments $payments): Response
    {
        abort_if(strlen($request->getContent()) > 32768, 413);
        $data = $request->validate(['a' => 'required|string|max:80', 'paymentID' => ['required', 'string', 'regex:/^[0-9]{1,40}$/D']]);
        abort_unless(hash_equals((string) config('axerve.shop_login'), $data['a']), 422, 'Esercente Axerve non corrispondente.');
        $payments->reconcile($data['paymentID']);

        return response('', 200)->header('Cache-Control', 'no-store');
    }
}
