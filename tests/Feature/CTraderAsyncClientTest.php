<?php

namespace Tests\Feature;

use App\Trading\CTrader\DemoClient;
use App\Trading\CTrader\JsonSocket;
use App\Trading\CTrader\ProtocolException;
use Tests\TestCase;

class CTraderAsyncClientTest extends TestCase
{
    public function test_async_history_is_routed_while_a_copy_order_waits_for_its_own_confirmation(): void
    {
        [$client,$socket,$clock] = $this->client();
        $before = $clock->time;
        $id = $client->beginRead(2133, ['ctidTraderAccountId' => 42, 'fromTimestamp' => 0, 'toTimestamp' => 1, 'maxRows' => 200], 2134);
        $this->assertIsString($id);
        $this->assertSame($before, $clock->time);
        $this->assertNull($client->beginRead(2133, ['ctidTraderAccountId' => 42], 2134));
        $socket->responses[] = ['clientMsgId' => $id, 'payloadType' => 2134, 'payload' => ['ctidTraderAccountId' => 42, 'deal' => [], 'hasMore' => false]];
        $socket->responses[] = fn () => ['clientMsgId' => 'order-1', 'payloadType' => 2126, 'payload' => ['ctidTraderAccountId' => 42, 'executionType' => 3, 'position' => ['positionId' => 100]]];
        $order = $client->request(2106, ['ctidTraderAccountId' => 42, 'clientOrderId' => 'copy-id'], 2126, 'order-1');
        $this->assertSame(100, $order['position']['positionId']);
        $this->assertSame(['id' => $id, 'response' => ['ctidTraderAccountId' => 42, 'deal' => [], 'hasMore' => false], 'error' => null], $client->takeRead());
        $this->assertSame([2100, 2102, 2133, 2106], array_column($socket->sent, 'payloadType'));
    }

    public function test_copy_events_have_priority_and_read_rate_slots_never_sleep(): void
    {
        [$client,$socket,$clock] = $this->client();
        $id = $client->beginRead(2133, ['ctidTraderAccountId' => 42], 2134);
        $event = ['payloadType' => 2126, 'payload' => ['ctidTraderAccountId' => 42, 'executionType' => 3]];
        $socket->responses[] = $event;
        $socket->responses[] = ['clientMsgId' => $id, 'payloadType' => 2134, 'payload' => ['ctidTraderAccountId' => 42, 'deal' => [], 'hasMore' => false]];
        $this->assertSame([$event], $client->waitForEvents(1));
        $this->assertSame($id, $client->takeRead()['id']);
        $before = $clock->time;
        $this->assertNull($client->beginRead(2143, ['ctidTraderAccountId' => 42], 2144));
        $this->assertSame($before, $clock->time);
        $clock->time += 0.25;
        $this->assertIsString($client->beginRead(2143, ['ctidTraderAccountId' => 42], 2144));
    }

    public function test_read_timeout_does_not_resend_or_mark_an_order_unknown(): void
    {
        [$client,$socket,$clock] = $this->client();
        $id = $client->beginRead(2133, ['ctidTraderAccountId' => 42], 2134);
        $clock->time += 4;
        $this->assertSame(['id' => $id, 'response' => null, 'error' => 'financial_read_timeout'], $client->takeRead());
        $this->assertCount(3, $socket->sent);
        $this->assertIsString($client->beginRead(2133, ['ctidTraderAccountId' => 42], 2134));
    }

    public function test_async_mutations_are_forbidden_and_wrong_account_reads_are_rejected(): void
    {
        [$client,$socket] = $this->client();
        $id = $client->beginRead(2133, ['ctidTraderAccountId' => 42], 2134);
        $socket->responses[] = ['clientMsgId' => $id, 'payloadType' => 2134, 'payload' => ['ctidTraderAccountId' => 99, 'deal' => [], 'hasMore' => false]];
        $client->waitForEvents(1);
        $this->assertSame('financial_read_rejected', $client->takeRead()['error']);
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('ASYNC_READ_NOT_ALLOWED');
        $client->beginRead(2106, ['ctidTraderAccountId' => 42], 2126);
    }

    private function client(): array
    {
        $clock = (object) ['time' => 0.0];
        $socket = new AutonomousAsyncSocket($clock);
        $socket->responses[] = fn () => ['clientMsgId' => $socket->sent[array_key_last($socket->sent)]['clientMsgId'], 'payloadType' => 2101, 'payload' => []];
        $socket->responses[] = fn () => ['clientMsgId' => $socket->sent[array_key_last($socket->sent)]['clientMsgId'], 'payloadType' => 2103, 'payload' => ['ctidTraderAccountId' => 42]];
        $client = new DemoClient($socket, 'fake-app', 'fake-secret', 3, fn () => $clock->time, function (float $seconds) use ($clock): void {
            $clock->time += $seconds;
        });
        $client->connect();
        $client->request(2102, ['ctidTraderAccountId' => 42, 'accessToken' => 'fake-token'], 2103);
        $clock->time += 0.25;

        return [$client, $socket, $clock];
    }
}

class AutonomousAsyncSocket extends JsonSocket
{
    public array $responses = [];

    public array $sent = [];

    public function __construct(private object $clock) {}

    public function connect(): void {}

    public function close(): void {}

    public function send(array $message): void
    {
        $this->sent[] = $message;
    }

    public function receive(float $timeout): ?array
    {
        $response = array_shift($this->responses);
        if ($response === null) {
            $this->clock->time += $timeout;

            return null;
        }

        return is_callable($response) ? $response() : $response;
    }
}
