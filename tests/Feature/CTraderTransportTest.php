<?php

namespace Tests\Feature;

use App\Trading\CTrader\AmbiguousResult;
use App\Trading\CTrader\DemoClient;
use App\Trading\CTrader\DemoClientFactory;
use App\Trading\CTrader\JsonSocket;
use App\Trading\CTrader\ProtocolException;
use Closure;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class CTraderTransportTest extends TestCase
{
    public function test_connect_authenticates_the_application_and_preserves_account_response(): void
    {
        [$client, $socket] = $this->client([
            $this->reply(2101),
            $this->reply(2150, ['ctidTraderAccount' => [['ctidTraderAccountId' => 42, 'isLive' => false]]]),
        ]);

        $client->connect();
        $response = $client->request(2149, ['accessToken' => 'private-token'], 2150, 'account-list');

        $this->assertSame(['ctidTraderAccount' => [['ctidTraderAccountId' => 42, 'isLive' => false]]], $response);
        $this->assertSame([2100, 2149], array_column($socket->sent, 'payloadType'));
        $this->assertSame(['clientId' => 'test-app', 'clientSecret' => 'test-secret'], $socket->sent[0]['payload']);
        $this->assertSame('account-list', $socket->sent[1]['clientMsgId']);
    }

    public function test_unsolicited_events_and_responses_for_other_accounts_do_not_complete_the_request(): void
    {
        [$client] = $this->client([
            $this->reply(2101),
            ['payloadType' => 2125, 'clientMsgId' => 'other-request', 'payload' => ['position' => ['wrong']]],
            $this->reply(2125, ['ctidTraderAccountId' => 99, 'position' => ['foreign']]),
            $this->reply(2125, ['ctidTraderAccountId' => 42, 'position' => [['positionId' => 10]]]),
        ]);
        $client->connect();

        $response = $client->request(2124, ['ctidTraderAccountId' => 42], 2125, 'snapshot');

        $this->assertSame([['positionId' => 10]], $response['position']);
    }

    public function test_accepted_and_partial_fill_are_not_reported_as_a_complete_fill(): void
    {
        [$client, $socket] = $this->client([
            $this->reply(2101),
            $this->reply(2126, ['ctidTraderAccountId' => 42, 'executionType' => 'ORDER_ACCEPTED', 'order' => ['orderId' => 71]]),
            ['payloadType' => 2126, 'payload' => ['ctidTraderAccountId' => 42, 'executionType' => 11, 'order' => ['orderId' => 71], 'deal' => ['volume' => 5000]]],
            ['payloadType' => 2126, 'payload' => ['ctidTraderAccountId' => 42, 'executionType' => 'ORDER_FILLED', 'order' => ['orderId' => 71], 'position' => ['positionId' => 13]]],
        ]);
        $client->connect();

        $response = $client->request(2106, ['ctidTraderAccountId' => 42, 'clientOrderId' => 'copy-1'], 2126, 'open');

        $this->assertSame('ORDER_FILLED', $response['executionType']);
        $this->assertSame(13, $response['position']['positionId']);
        $this->assertCount(2, $socket->sent);
    }

    public function test_final_execution_can_correlate_by_stable_client_order_id(): void
    {
        [$client] = $this->client([
            $this->reply(2101),
            ['payloadType' => 2126, 'payload' => ['ctidTraderAccountId' => 42, 'executionType' => 3, 'order' => ['clientOrderId' => 'copy-uuid'], 'position' => ['positionId' => 30]]],
        ]);
        $client->connect();

        $response = $client->request(2106, ['ctidTraderAccountId' => 42, 'clientOrderId' => 'copy-uuid'], 2126, 'open');

        $this->assertSame(30, $response['position']['positionId']);
    }

    public function test_amend_can_complete_with_order_replaced(): void
    {
        [$client] = $this->client([
            $this->reply(2101),
            $this->reply(2126, ['ctidTraderAccountId' => 42, 'executionType' => 'ORDER_REPLACED', 'position' => ['positionId' => 30, 'stopLoss' => 1.08]]),
        ]);
        $client->connect();

        $response = $client->request(2110, ['ctidTraderAccountId' => 42, 'positionId' => 30, 'stopLoss' => 1.08], 2126, 'amend');

        $this->assertSame(1.08, $response['position']['stopLoss']);
    }

    public function test_order_timeout_is_unknown_closes_socket_and_does_not_resend(): void
    {
        [$client, $socket] = $this->client([$this->reply(2101)]);
        $client->connect();

        try {
            $client->request(2111, ['ctidTraderAccountId' => 42, 'positionId' => 30, 'volume' => 10000], 2126, 'close');
            $this->fail('A close without a broker result must stay unknown.');
        } catch (AmbiguousResult $exception) {
            $this->assertSame('close', $exception->messageId);
            $this->assertSame('RESULT_UNKNOWN', $exception->errorCode);
        }

        $this->assertSame([2100, 2111], array_column($socket->sent, 'payloadType'));
        $this->assertTrue($socket->closed);
    }

    public function test_disconnect_after_sending_order_is_unknown_without_leaking_socket_details(): void
    {
        [$client, $socket] = $this->client([$this->reply(2101), new RuntimeException('private-token and test-secret')]);
        $client->connect();

        try {
            $client->request(2106, ['ctidTraderAccountId' => 42, 'clientOrderId' => 'copy-uuid'], 2126, 'open');
            $this->fail('Expected an ambiguous result.');
        } catch (AmbiguousResult $exception) {
            $this->assertSame('cTrader: RESULT_UNKNOWN.', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertCount(2, $socket->sent);
        $this->assertTrue($socket->closed);
    }

    public function test_partial_fill_followed_by_rejection_stays_unknown_for_reconciliation(): void
    {
        [$client] = $this->client([
            $this->reply(2101),
            $this->reply(2126, ['executionType' => 11, 'order' => ['orderId' => 71]]),
            ['payloadType' => 2132, 'payload' => ['orderId' => 71, 'errorCode' => 'TRADING_BAD_VOLUME']],
        ]);
        $client->connect();

        $this->expectException(AmbiguousResult::class);
        $client->request(2106, ['ctidTraderAccountId' => 42], 2126, 'partial');
    }

    public function test_rejected_order_reports_only_a_sanitized_error_code(): void
    {
        [$client] = $this->client([
            $this->reply(2101),
            $this->reply(2132, ['errorCode' => 'TRADING_BAD_VOLUME', 'description' => 'Contains private-token']),
        ]);
        $client->connect();

        try {
            $client->request(2106, ['ctidTraderAccountId' => 42], 2126, 'bad-order');
            $this->fail('Expected a rejected order.');
        } catch (ProtocolException $exception) {
            $this->assertNotInstanceOf(AmbiguousResult::class, $exception);
            $this->assertSame('TRADING_BAD_VOLUME', $exception->errorCode);
            $this->assertSame('cTrader: TRADING_BAD_VOLUME.', $exception->getMessage());
        }

        $this->assertSame('BROKER_ERROR', (new ProtocolException('INVALID private-token'))->errorCode);
    }

    public function test_uncorrelated_generic_errors_leave_mutations_unknown_without_leaking_details(): void
    {
        foreach ([50, 2142] as $errorType) {
            [$client, $socket] = $this->client([
                $this->reply(2101),
                ['payloadType' => $errorType, 'payload' => ['ctidTraderAccountId' => 42, 'errorCode' => 'ACCESS_DENIED', 'description' => 'private-token test-secret']],
            ]);
            $client->connect();

            try {
                $client->request(2106, ['ctidTraderAccountId' => 42], 2126, 'unconfirmed-open');
                $this->fail('An uncorrelated error does not prove that this order was rejected.');
            } catch (AmbiguousResult $exception) {
                $this->assertSame('cTrader: RESULT_UNKNOWN.', $exception->getMessage());
                $this->assertNull($exception->getPrevious());
            }

            $this->assertCount(2, $socket->sent);
            $this->assertTrue($socket->closed);
        }
    }

    public function test_correlated_generic_error_remains_a_known_rejection(): void
    {
        [$client] = $this->client([
            $this->reply(2101),
            $this->reply(2142, ['ctidTraderAccountId' => 42, 'errorCode' => 'ACCESS_DENIED']),
        ]);
        $client->connect();

        try {
            $client->request(2106, ['ctidTraderAccountId' => 42], 2126, 'rejected-open');
            $this->fail('Expected a known rejection.');
        } catch (ProtocolException $exception) {
            $this->assertNotInstanceOf(AmbiguousResult::class, $exception);
            $this->assertSame('ACCESS_DENIED', $exception->errorCode);
        }
    }

    public function test_request_timeout_does_not_describe_an_unsent_read_as_an_unknown_trade(): void
    {
        [$client] = $this->client([$this->reply(2101)]);
        $client->connect();

        try {
            $client->request(2124, ['ctidTraderAccountId' => 42], 2125, 'read');
            $this->fail('Expected a read timeout.');
        } catch (ProtocolException $exception) {
            $this->assertNotInstanceOf(AmbiguousResult::class, $exception);
            $this->assertSame('REQUEST_TIMEOUT', $exception->errorCode);
        }
    }

    public function test_heartbeats_continue_during_a_slow_broker_response(): void
    {
        [$client, $socket, $time] = $this->client([$this->reply(2101)], 15);
        $socket->responses[] = function (ScriptedCTraderSocket $socket, TransportClock $time): ?array {
            $time->seconds += 8.1;

            return null;
        };
        $socket->responses[] = $this->reply(2125, ['position' => []]);
        $client->connect();

        $response = $client->request(2124, ['ctidTraderAccountId' => 42], 2125, 'slow');

        $this->assertSame([], $response['position']);
        $this->assertSame([2100, 2124, 51], array_column($socket->sent, 'payloadType'));
        $this->assertLessThan(10, $socket->sentAt[2]);
    }

    public function test_historical_requests_are_spaced_and_connection_request_rate_is_bounded(): void
    {
        [$client, $socket] = $this->client([
            $this->reply(2101), $this->reply(2176), $this->reply(2134), $this->reply(2125),
        ]);
        $client->connect();

        $client->request(2175, ['ctidTraderAccountId' => 42], 2176);
        $client->request(2133, ['ctidTraderAccountId' => 42], 2134);
        $client->request(2124, ['ctidTraderAccountId' => 42], 2125);

        $this->assertGreaterThanOrEqual(0.25, $socket->sentAt[2] - $socket->sentAt[1]);
        $this->assertGreaterThanOrEqual(0.02499, $socket->sentAt[3] - $socket->sentAt[2]);
        $this->assertGreaterThanOrEqual(0.025, $socket->sentAt[1]);
    }

    public function test_factory_refuses_to_connect_without_application_credentials(): void
    {
        config(['ctrader.client_id' => '', 'ctrader.client_secret' => '']);

        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('APP_NOT_CONFIGURED');
        (new DemoClientFactory)->make()->connect();
    }

    public function test_execution_received_during_a_snapshot_is_buffered_even_for_another_account(): void
    {
        $event = ['payloadType' => 2126, 'payload' => ['ctidTraderAccountId' => 99, 'executionType' => 3, 'position' => ['positionId' => 71]]];
        [$client] = $this->client([$this->reply(2101), $event, $this->reply(2125, ['ctidTraderAccountId' => 42, 'position' => []])]);
        $client->connect();

        $client->request(2124, ['ctidTraderAccountId' => 42], 2125, 'snapshot');

        $this->assertSame([$event], $client->waitForEvents(0));
        $this->assertSame([], $client->waitForEvents(0));
    }

    public function test_drain_preserves_execution_and_account_disconnect_events_in_order(): void
    {
        [$client, $socket] = $this->client([$this->reply(2101)]);
        $client->connect();
        $events = [
            ['payloadType' => 2126, 'payload' => ['ctidTraderAccountId' => 42, 'executionType' => 3]],
            ['payloadType' => 2164, 'payload' => ['ctidTraderAccountId' => 42]],
        ];
        $socket->responses = $events;

        $client->drain();

        $this->assertSame($events, $client->waitForEvents(0));
    }

    public function test_wait_returns_a_burst_without_sleeping_or_losing_events_across_batches(): void
    {
        [$client, $socket, $time] = $this->client([$this->reply(2101)]);
        $client->connect();
        $events = [];
        for ($position = 1; $position <= 300; $position++) {
            $events[] = ['payloadType' => 2126, 'payload' => ['ctidTraderAccountId' => 42, 'executionType' => 3, 'position' => ['positionId' => $position]]];
        }
        $socket->responses = $events;
        $received = [];

        while (count($received) < 300) {
            $received = [...$received, ...$client->waitForEvents(1)];
        }

        $this->assertSame($events, $received);
        $this->assertLessThan(0.01, $time->seconds);
    }

    public function test_event_buffer_overflow_fails_closed_instead_of_silently_discarding_changes(): void
    {
        [$client, $socket] = $this->client([$this->reply(2101)]);
        $client->connect();
        $socket->responses = array_fill(0, 1025, ['payloadType' => 2126, 'payload' => ['ctidTraderAccountId' => 42, 'executionType' => 3]]);

        try {
            $client->request(2124, ['ctidTraderAccountId' => 42], 2125, 'overflow');
            $this->fail('Overflow must require a reconnect and authoritative reconciliation.');
        } catch (ProtocolException $exception) {
            $this->assertSame('EVENT_BUFFER_OVERFLOW', $exception->errorCode);
        }

        $this->assertTrue($socket->closed);
        $this->assertCount(1024, $client->waitForEvents(0));
    }

    public function test_account_authorization_is_cached_per_token_and_invalidated_for_disconnected_account(): void
    {
        [$client, $socket] = $this->client([
            $this->reply(2101), $this->reply(2103, ['ctidTraderAccountId' => 42]),
            $this->reply(2103, ['ctidTraderAccountId' => 99]), $this->reply(2103, ['ctidTraderAccountId' => 42]),
        ]);
        $client->connect();
        $client->request(2102, ['ctidTraderAccountId' => 42, 'accessToken' => 'first-token'], 2103);
        $client->request(2102, ['ctidTraderAccountId' => 42, 'accessToken' => 'first-token'], 2103);
        $client->request(2102, ['ctidTraderAccountId' => 99, 'accessToken' => 'first-token'], 2103);
        $client->request(2102, ['ctidTraderAccountId' => 42, 'accessToken' => 'rotated-token'], 2103);
        $socket->responses = [['payloadType' => 2164, 'payload' => ['ctidTraderAccountId' => 42]]];
        $client->drain();
        $socket->responses = [$this->reply(2103, ['ctidTraderAccountId' => 42])];

        $cached = $client->request(2102, ['ctidTraderAccountId' => 99, 'accessToken' => 'first-token'], 2103);
        $client->request(2102, ['ctidTraderAccountId' => 42, 'accessToken' => 'rotated-token'], 2103);

        $this->assertSame(['ctidTraderAccountId' => 99], $cached);
        $this->assertSame([2100, 2102, 2102, 2102, 2102], array_column($socket->sent, 'payloadType'));
        $this->assertSame([42, 99, 42, 42], array_column(array_column(array_slice($socket->sent, 1), 'payload'), 'ctidTraderAccountId'));
    }

    public function test_reconnect_does_not_reuse_authorization_from_the_old_socket(): void
    {
        [$client, $socket] = $this->client([$this->reply(2101), $this->reply(2103, ['ctidTraderAccountId' => 42])]);
        $client->connect();
        $client->request(2102, ['ctidTraderAccountId' => 42, 'accessToken' => 'same-token'], 2103);
        $client->close();
        $socket->responses = [$this->reply(2101), $this->reply(2103, ['ctidTraderAccountId' => 42])];

        $client->connect();
        $client->request(2102, ['ctidTraderAccountId' => 42, 'accessToken' => 'same-token'], 2103);

        $this->assertSame([2100, 2102, 2100, 2102], array_column($socket->sent, 'payloadType'));
    }

    public function test_own_correlated_execution_does_not_create_a_self_triggered_reconciliation_loop(): void
    {
        [$client] = $this->client([$this->reply(2101), $this->reply(2126, ['ctidTraderAccountId' => 42, 'executionType' => 3, 'position' => ['positionId' => 71]])]);
        $client->connect();

        $client->request(2106, ['ctidTraderAccountId' => 42, 'clientOrderId' => 'copy-1'], 2126, 'copy-1');

        $this->assertSame([], $client->waitForEvents(0));
    }

    public function test_disconnect_during_an_order_is_buffered_and_keeps_the_order_unknown(): void
    {
        $event = ['payloadType' => 2164, 'payload' => ['ctidTraderAccountId' => 42]];
        [$client, $socket] = $this->client([$this->reply(2101), $event]);
        $client->connect();

        try {
            $client->request(2111, ['ctidTraderAccountId' => 42, 'positionId' => 71, 'volume' => 10000], 2126, 'close');
            $this->fail('A disconnect must not turn a possibly executed close into a known rejection.');
        } catch (AmbiguousResult $exception) {
            $this->assertSame('close', $exception->messageId);
        }

        $this->assertTrue($socket->closed);
        $this->assertSame([$event], $client->waitForEvents(0));
    }

    public function test_idle_event_wait_keeps_heartbeats_active_without_a_polling_sleep(): void
    {
        [$client, $socket, $time] = $this->client([$this->reply(2101)]);
        $client->connect();

        $events = $client->waitForEvents(17);

        $this->assertSame([], $events);
        $this->assertSame([2100, 51, 51], array_column($socket->sent, 'payloadType'));
        $this->assertSame(17.0, $time->seconds);
    }

    /** @return array{DemoClient, ScriptedCTraderSocket, TransportClock} */
    private function client(array $responses, float $timeout = 3): array
    {
        $time = new TransportClock;
        $socket = new ScriptedCTraderSocket($responses, $time);
        $client = new DemoClient($socket, 'test-app', 'test-secret', $timeout, fn (): float => $time->seconds, function (float $seconds) use ($time): void {
            $time->seconds += $seconds;
        });

        return [$client, $socket, $time];
    }

    private function reply(int $type, array $payload = []): Closure
    {
        return static function (ScriptedCTraderSocket $socket) use ($type, $payload): array {
            $requests = array_values(array_filter($socket->sent, fn (array $message): bool => $message['payloadType'] !== 51));

            return ['clientMsgId' => $requests[array_key_last($requests)]['clientMsgId'], 'payloadType' => $type, 'payload' => $payload];
        };
    }
}

class TransportClock
{
    public float $seconds = 0;
}

class ScriptedCTraderSocket extends JsonSocket
{
    public array $sent = [];

    public array $sentAt = [];

    public bool $closed = false;

    public function __construct(public array $responses, private TransportClock $clock) {}

    public function connect(): void {}

    public function send(array $message): void
    {
        $this->sent[] = $message;
        $this->sentAt[] = $this->clock->seconds;
    }

    public function receive(float $timeout): ?array
    {
        if ($this->responses === []) {
            $this->clock->seconds += $timeout;

            return null;
        }

        $response = array_shift($this->responses);
        if ($response instanceof Throwable) {
            throw $response;
        }

        return $response instanceof Closure ? $response($this, $this->clock) : $response;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
