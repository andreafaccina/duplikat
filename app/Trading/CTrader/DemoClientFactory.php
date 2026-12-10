<?php

namespace App\Trading\CTrader;

class DemoClientFactory
{
    public function make(): DemoClientContract
    {
        return $this->makeEnvironment('demo');
    }

    public function makeEnvironment(string $environment): DemoClientContract
    {
        return new DemoClient(
            new JsonSocket($environment),
            (string) config('ctrader.client_id'),
            (string) config('ctrader.client_secret'),
            max(1.0, min(30.0, (float) config('ctrader.request_timeout_seconds', config('ctrader.request_timeout', 10)))),
            environment: $environment,
        );
    }
}
