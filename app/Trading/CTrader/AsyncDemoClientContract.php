<?php

namespace App\Trading\CTrader;

interface AsyncDemoClientContract extends DemoClientContract
{
    /** Starts at most one read without waiting for a response or a rate-limit slot. Mutations are forbidden. */
    public function beginRead(int $type, array $payload, int $expectedType): ?string;

    /** @return array{id:string,response:?array,error:?string}|null */
    public function takeRead(): ?array;
}
