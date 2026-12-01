<?php

namespace App\Trading\CTrader;

use Closure;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

class DemoClient implements DemoClientContract
{
    /** @var list<int> */
    private const MUTATIONS = [2106, 2108, 2109, 2110, 2111];

    /** @var list<int> */
    private const HISTORY_REQUESTS = [2133, 2137, 2143, 2145, 2175, 2179, 2181, 2183, 2185];

    private bool $connected = false;

    private bool $requestInProgress = false;

    private ?float $lastSentAt = null;

    private ?float $lastHistoryAt = null;

    private float $lastHeartbeatAt = 0;

    private Closure $clock;

    private Closure $pause;

    public function __construct(
        private JsonSocket $socket,
        private string $clientId,
        #[\SensitiveParameter] private string $clientSecret,
        private float $timeoutSeconds = 10,
        ?Closure $clock = null,
        ?Closure $pause = null,
    ) {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1_000_000_000;
        $this->pause = $pause ?? static fn (float $seconds) => Sleep::usleep((int) ceil($seconds * 1_000_000));
    }

    public function connect(): void
    {
        if ($this->clientId === '' || $this->clientSecret === '') {
            throw new ProtocolException('APP_NOT_CONFIGURED');
        }

        try {
            $this->socket->connect();
            $this->connected = true;
            $this->lastSentAt = null;
            $this->lastHistoryAt = null;
            $this->lastHeartbeatAt = $this->now();
            $this->request(2100, ['clientId' => $this->clientId, 'clientSecret' => $this->clientSecret], 2101);
        } catch (ProtocolException $exception) {
            $this->close();

            throw $exception;
        } catch (Throwable) {
            $this->close();

            throw new ProtocolException('CONNECTION_FAILED');
        }
    }

    /**
     * Sends exactly once. The durable caller must reconcile AmbiguousResult before deciding what to do next.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function request(int $type, #[\SensitiveParameter] array $payload, int $expectedType, ?string $messageId = null): array
    {
        if (! $this->connected) {
            throw new ProtocolException('NOT_CONNECTED');
        }
        if ($this->requestInProgress) {
            throw new ProtocolException('REQUEST_ALREADY_RUNNING');
        }

        $messageId ??= (string) Str::uuid();
        $mutation = in_array($type, self::MUTATIONS, true);
        $this->requestInProgress = true;
        $acceptedOrderId = null;
        $partiallyFilled = false;

        try {
            $this->heartbeatIfDue();
            $this->send($type, $payload, $messageId);
            $deadline = $this->now() + $this->timeoutSeconds;

            while ($this->now() < $deadline) {
                $this->heartbeatIfDue();
                $message = $this->socket->receive(min(1.0, max(0.001, $deadline - $this->now())));
                if ($message === null) {
                    continue;
                }

                $messageType = (int) ($message['payloadType'] ?? 0);
                $response = $message['payload'] ?? [];
                if (! is_array($response)) {
                    throw new ProtocolException('INVALID_MESSAGE');
                }
                if ($messageType === 2148) {
                    throw new ProtocolException('SERVER_DISCONNECTED');
                }
                if (! $this->sameAccount($payload, $response)) {
                    continue;
                }
                if ($messageType === 2147 || $messageType === 2164) {
                    throw new ProtocolException($messageType === 2147 ? 'TOKEN_INVALIDATED' : 'ACCOUNT_DISCONNECTED');
                }

                $correlated = $this->correlates($message, $messageId, $payload, $acceptedOrderId);
                if (in_array($messageType, [50, 2142], true) && ($correlated || empty($message['clientMsgId']))) {
                    if ($partiallyFilled || ($mutation && ! $correlated)) {
                        throw new AmbiguousResult($messageId);
                    }
                    throw new ProtocolException((string) ($response['errorCode'] ?? 'BROKER_ERROR'));
                }
                if (! $correlated) {
                    continue;
                }
                if ($messageType === 2132) {
                    if ($partiallyFilled) {
                        throw new AmbiguousResult($messageId);
                    }
                    throw new ProtocolException((string) ($response['errorCode'] ?? 'ORDER_REJECTED'));
                }
                if ($messageType !== $expectedType) {
                    continue;
                }
                if ($messageType === 2126) {
                    $executionType = $this->executionType($response['executionType'] ?? null);
                    if (in_array($executionType, [2, 11], true)) {
                        $acceptedOrderId = isset($response['order']['orderId']) ? (string) $response['order']['orderId'] : $acceptedOrderId;
                        $partiallyFilled = $partiallyFilled || $executionType === 11;

                        continue;
                    }
                    if (in_array($executionType, [6, 7, 8], true)) {
                        if ($partiallyFilled) {
                            throw new AmbiguousResult($messageId);
                        }
                        throw new ProtocolException((string) ($response['errorCode'] ?? match ($executionType) {
                            6 => 'ORDER_EXPIRED',
                            8 => 'ORDER_CANCEL_REJECTED',
                            default => 'ORDER_REJECTED',
                        }));
                    }
                    if ($executionType === 5 && $type !== 2108) {
                        if ($partiallyFilled) {
                            throw new AmbiguousResult($messageId);
                        }
                        throw new ProtocolException('ORDER_CANCELLED');
                    }
                    $terminalTypes = match ($type) {
                        2106, 2111 => [3],
                        2108 => [5],
                        2109, 2110 => [3, 4],
                        default => [3, 4, 5],
                    };
                    if (! in_array($executionType, $terminalTypes, true)) {
                        continue;
                    }
                }

                return $response;
            }

            if ($mutation) {
                throw new AmbiguousResult($messageId);
            }

            throw new ProtocolException('REQUEST_TIMEOUT');
        } catch (AmbiguousResult $exception) {
            $this->close();

            throw $exception;
        } catch (ProtocolException $exception) {
            if (in_array($exception->errorCode, ['INVALID_MESSAGE', 'CONNECTION_CLOSED', 'SERVER_DISCONNECTED', 'ACCOUNT_DISCONNECTED', 'TOKEN_INVALIDATED'], true)) {
                $this->close();

                if ($mutation) {
                    throw new AmbiguousResult($messageId);
                }
            }

            throw $exception;
        } catch (Throwable) {
            $this->close();

            throw $mutation ? new AmbiguousResult($messageId) : new ProtocolException('CONNECTION_LOST');
        } finally {
            $this->requestInProgress = false;
        }
    }

    public function drain(): void
    {
        if (! $this->connected || $this->requestInProgress) {
            return;
        }

        try {
            $this->heartbeatIfDue();
            for ($count = 0; $count < 100; $count++) {
                $message = $this->socket->receive(0.001);
                if ($message === null) {
                    break;
                }
                if (in_array((int) ($message['payloadType'] ?? 0), [2147, 2148, 2164], true)) {
                    throw new ProtocolException('SERVER_DISCONNECTED');
                }
            }
        } catch (Throwable) {
            $this->close();

            throw new ProtocolException('CONNECTION_LOST');
        }
    }

    public function close(): void
    {
        $this->connected = false;
        $this->socket->close();
    }

    /** @param array<string, mixed> $payload */
    private function send(int $type, array $payload, string $messageId): void
    {
        $now = $this->now();
        $nextSlot = max($now, ($this->lastSentAt ?? ($now - 0.025)) + 0.025);
        if (in_array($type, self::HISTORY_REQUESTS, true)) {
            $nextSlot = max($nextSlot, ($this->lastHistoryAt ?? ($now - 0.25)) + 0.25);
        }
        if ($nextSlot > $now) {
            ($this->pause)($nextSlot - $now);
        }

        $this->socket->send(['clientMsgId' => $messageId, 'payloadType' => $type, 'payload' => $payload]);
        $this->lastSentAt = $this->now();
        if (in_array($type, self::HISTORY_REQUESTS, true)) {
            $this->lastHistoryAt = $this->lastSentAt;
        }
    }

    private function heartbeatIfDue(): void
    {
        if ($this->now() - $this->lastHeartbeatAt >= 8.0) {
            $this->send(51, [], (string) Str::uuid());
            $this->lastHeartbeatAt = $this->now();
        }
    }

    /**
     * @param  array<string, mixed>  $request
     * @param  array<string, mixed>  $response
     */
    private function sameAccount(array $request, array $response): bool
    {
        return ! isset($request['ctidTraderAccountId'], $response['ctidTraderAccountId'])
            || (string) $request['ctidTraderAccountId'] === (string) $response['ctidTraderAccountId'];
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, mixed>  $request
     */
    private function correlates(array $message, string $messageId, array $request, ?string $acceptedOrderId): bool
    {
        if (isset($message['clientMsgId']) && (string) $message['clientMsgId'] === $messageId) {
            return true;
        }

        $order = $message['payload']['order'] ?? [];
        if (isset($request['clientOrderId'], $order['clientOrderId']) && (string) $request['clientOrderId'] === (string) $order['clientOrderId']) {
            return true;
        }

        $orderId = $order['orderId'] ?? $message['payload']['orderId'] ?? null;

        return $acceptedOrderId !== null && $orderId !== null && (string) $orderId === $acceptedOrderId;
    }

    private function executionType(mixed $type): int
    {
        return is_numeric($type) ? (int) $type : match ($type) {
            'ORDER_ACCEPTED' => 2,
            'ORDER_FILLED' => 3,
            'ORDER_REPLACED' => 4,
            'ORDER_CANCELLED' => 5,
            'ORDER_EXPIRED' => 6,
            'ORDER_REJECTED' => 7,
            'ORDER_CANCEL_REJECTED' => 8,
            'ORDER_PARTIAL_FILL' => 11,
            default => 0,
        };
    }

    private function now(): float
    {
        return ($this->clock)();
    }
}
