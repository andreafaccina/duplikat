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

    /** @var list<int> */
    private const CHANGE_EVENTS = [2107, 2126, 2147, 2148, 2164];

    /** @var list<array<string, mixed>> */
    private array $pendingEvents = [];

    private int $pendingEventBytes = 0;

    /** @var array<string, string> Account ID => access token fingerprint. */
    private array $authenticatedAccounts = [];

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
            $this->pendingEvents = [];
            $this->pendingEventBytes = 0;
            $this->authenticatedAccounts = [];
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
        $authenticationKey = $type === 2102 && $expectedType === 2103 && isset($payload['ctidTraderAccountId'], $payload['accessToken'])
            ? (string) $payload['ctidTraderAccountId'] : null;
        $tokenFingerprint = $authenticationKey !== null ? hash('sha256', (string) $payload['accessToken']) : null;
        if ($authenticationKey !== null && ($this->authenticatedAccounts[$authenticationKey] ?? null) === $tokenFingerprint) {
            return ['ctidTraderAccountId' => $payload['ctidTraderAccountId']];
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
                $correlated = $this->correlates($message, $messageId, $payload, $acceptedOrderId);
                if (in_array($messageType, self::CHANGE_EVENTS, true)
                    && ($messageType !== 2126 || ! $correlated || $expectedType !== 2126)) {
                    $this->rememberEvent($message);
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

                if ($authenticationKey !== null && isset($response['ctidTraderAccountId'])
                    && (string) $response['ctidTraderAccountId'] === $authenticationKey) {
                    $this->authenticatedAccounts[$authenticationKey] = $tokenFingerprint;
                }
                if ($type === 2162 && isset($payload['ctidTraderAccountId'])) {
                    unset($this->authenticatedAccounts[(string) $payload['ctidTraderAccountId']]);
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
            if (in_array($exception->errorCode, ['INVALID_MESSAGE', 'CONNECTION_CLOSED', 'SERVER_DISCONNECTED', 'ACCOUNT_DISCONNECTED', 'TOKEN_INVALIDATED', 'EVENT_BUFFER_OVERFLOW'], true)) {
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
                if (in_array((int) ($message['payloadType'] ?? 0), self::CHANGE_EVENTS, true)) {
                    $this->rememberEvent($message);
                }
            }
        } catch (Throwable) {
            $this->close();

            throw new ProtocolException('CONNECTION_LOST');
        }
    }

    /** @return list<array<string, mixed>> */
    public function waitForEvents(float $timeoutSeconds): array
    {
        if ($this->pendingEvents !== []) {
            return $this->takeEvents();
        }
        if (! $this->connected) {
            throw new ProtocolException('NOT_CONNECTED');
        }
        if ($this->requestInProgress) {
            throw new ProtocolException('REQUEST_ALREADY_RUNNING');
        }

        $deadline = $this->now() + max(0.0, min(30.0, $timeoutSeconds));
        try {
            while ($this->now() < $deadline) {
                $this->heartbeatIfDue();
                $message = $this->socket->receive(min(1.0, max(0.001, $deadline - $this->now())));
                if ($message !== null && in_array((int) ($message['payloadType'] ?? 0), self::CHANGE_EVENTS, true)) {
                    $this->rememberEvent($message);
                    $this->drain();

                    return $this->takeEvents();
                }
            }
        } catch (ProtocolException $exception) {
            $this->close();

            throw $exception;
        } catch (Throwable) {
            $this->close();

            throw new ProtocolException('CONNECTION_LOST');
        }

        return [];
    }

    public function close(): void
    {
        $this->connected = false;
        $this->authenticatedAccounts = [];
        $this->socket->close();
    }

    /** @param array<string, mixed> $message */
    private function rememberEvent(array $message): void
    {
        $type = (int) $message['payloadType'];
        $payload = $message['payload'] ?? [];
        if ($type === 2148) {
            $this->authenticatedAccounts = [];
        } elseif ($type === 2147) {
            $accountIds = $payload['ctidTraderAccountIds'] ?? [];
            if ($accountIds === []) {
                $this->authenticatedAccounts = [];
            }
            foreach ($accountIds as $accountId) {
                unset($this->authenticatedAccounts[(string) $accountId]);
            }
        } elseif ($type === 2164 && isset($payload['ctidTraderAccountId'])) {
            unset($this->authenticatedAccounts[(string) $payload['ctidTraderAccountId']]);
        }

        $bytes = strlen(json_encode($message, JSON_THROW_ON_ERROR));
        if (count($this->pendingEvents) >= 1024 || $this->pendingEventBytes + $bytes > 8 * 1024 * 1024) {
            throw new ProtocolException('EVENT_BUFFER_OVERFLOW');
        }
        $this->pendingEvents[] = $message;
        $this->pendingEventBytes += $bytes;
    }

    /** @return list<array<string, mixed>> */
    private function takeEvents(): array
    {
        $events = $this->pendingEvents;
        $this->pendingEvents = [];
        $this->pendingEventBytes = 0;

        return $events;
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
