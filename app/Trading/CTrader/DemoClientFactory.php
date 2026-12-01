<?php

namespace App\Trading\CTrader;

class DemoClientFactory
{
    public function make(): DemoClientContract
    {
        return new DemoClient(
            new JsonSocket,
            (string) config('ctrader.client_id'),
            (string) config('ctrader.client_secret'),
            max(1.0, min(30.0, (float) config('ctrader.request_timeout_seconds', config('ctrader.request_timeout', 10)))),
        );
    }
}
