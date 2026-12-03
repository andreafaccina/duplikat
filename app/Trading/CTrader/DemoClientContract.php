<?php

namespace App\Trading\CTrader;

interface DemoClientContract
{
    public function connect(): void;

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function request(int $type, array $payload, int $expectedType, ?string $messageId = null): array;

    public function drain(): void;

    /** @return list<array<string, mixed>> */
    public function waitForEvents(float $timeoutSeconds): array;

    public function close(): void;
}
