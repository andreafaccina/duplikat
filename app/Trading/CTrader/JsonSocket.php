<?php

namespace App\Trading\CTrader;

use App\Trading\TradingEnvironment;
use JsonException;
use Phrity\Net\Context;
use Throwable;
use WebSocket\Client;
use WebSocket\Configuration;
use WebSocket\Exception\ConnectionTimeoutException;
use WebSocket\Message\Close;
use WebSocket\Message\Text;
use WebSocket\Middleware\CloseHandler;
use WebSocket\Middleware\PingResponder;

class JsonSocket
{
    public const ENDPOINT = 'wss://demo.ctraderapi.com:5036';

    private Client $client;

    public function __construct(string $environment = 'demo')
    {
        if (! app(TradingEnvironment::class)->enabled($environment)) {
            throw new ProtocolException('ENVIRONMENT_DISABLED');
        }
        $context = new Context;
        $context->setOptions(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false]]);
        $this->client = new Client($environment === 'live' ? 'wss://live.ctraderapi.com:5036' : self::ENDPOINT, new Configuration(
            context: $context,
            timeout: 10,
            maxReceivedFrameSize: 8 * 1024 * 1024,
            maxReceivedMessageSize: 16 * 1024 * 1024,
        ));
        $this->client->addMiddleware(new PingResponder);
        $this->client->addMiddleware(new CloseHandler);
    }

    public function connect(): void
    {
        $this->client->connect();
    }

    /** @param array{clientMsgId: string, payloadType: int, payload: array<string, mixed>} $message */
    public function send(#[\SensitiveParameter] array $message): void
    {
        $this->client->getConfiguration()->setTimeout(1.0);
        if ($message['payload'] === []) {
            $message['payload'] = (object) [];
        }

        $this->client->text(json_encode($message, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed>|null */
    public function receive(float $timeout): ?array
    {
        $this->client->getConfiguration()->setTimeout($timeout);

        try {
            $message = $this->client->receive();
        } catch (ConnectionTimeoutException) {
            return null;
        }

        if ($message instanceof Close) {
            throw new ProtocolException('CONNECTION_CLOSED');
        }
        if (! $message instanceof Text) {
            return null;
        }

        try {
            $decoded = json_decode($message->getContent(), true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new ProtocolException('INVALID_MESSAGE');
        }

        if (is_array($decoded) && (int) ($decoded['payloadType'] ?? 0) === 51 && ! isset($decoded['payload'])) {
            $decoded['payload'] = [];
        }
        if (! is_array($decoded) || ! isset($decoded['payloadType']) || ! is_array($decoded['payload'] ?? null)) {
            throw new ProtocolException('INVALID_MESSAGE');
        }

        return $decoded;
    }

    public function close(): void
    {
        try {
            $this->client->disconnect();
        } catch (Throwable) {
            // Closing must not hide an execution's original, possibly ambiguous result.
        }
    }
}
