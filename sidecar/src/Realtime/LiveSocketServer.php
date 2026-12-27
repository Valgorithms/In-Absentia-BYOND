<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Realtime;

use Evenement\EventEmitter;
use InAbsentia\Sidecar\Database\Uuid;
use React\Socket\ConnectionInterface;
use React\Socket\ServerInterface;

/**
 * Multiplexes raw TCP connections on a single port so RFC 6455 WebSocket upgrades
 * on `/api/v1/ws` are served natively alongside standard ReactPHP HttpServer traffic.
 */
final class LiveSocketServer extends EventEmitter implements ServerInterface
{
    /** @var callable(array<string, string>, array<string, string>): (array<string, mixed>|null) */
    private $authenticator;

    /**
     * @param callable(array<string, string>, array<string, string>): (array<string, mixed>|null) $authenticator
     */
    public function __construct(
        private readonly ServerInterface $inner,
        private readonly WebSocketHub $wsHub,
        callable $authenticator,
    ) {
        $this->authenticator = $authenticator;
        $this->inner->on('connection', function (ConnectionInterface $conn): void {
            $this->inspectConnection($conn);
        });
        $this->inner->on('error', function (\Throwable $e): void {
            $this->emit('error', [$e]);
        });
    }

    public function getAddress(): ?string
    {
        return $this->inner->getAddress();
    }

    public function pause(): void
    {
        $this->inner->pause();
    }

    public function resume(): void
    {
        $this->inner->resume();
    }

    public function close(): void
    {
        $this->inner->close();
    }

    private function inspectConnection(ConnectionInterface $conn): void
    {
        $buf = '';
        $decided = false;

        $onData = null;
        $onData = function (string $chunk) use ($conn, &$buf, &$decided, &$onData): void {
            if ($decided) {
                return;
            }
            $buf .= $chunk;
            $headerEnd = strpos($buf, "\r\n\r\n");
            if ($headerEnd === false) {
                if (strlen($buf) > 16384) {
                    $decided = true;
                    $conn->removeListener('data', $onData);
                    $conn->end("HTTP/1.1 431 Request Header Fields Too Large\r\nConnection: close\r\n\r\n");
                }

                return;
            }

            $decided = true;
            $conn->removeListener('data', $onData);

            $headerBlock = substr($buf, 0, $headerEnd);
            $remainder = substr($buf, $headerEnd + 4);
            $lines = explode("\r\n", $headerBlock);
            $requestLine = $lines[0] ?? '';

            $headers = [];
            for ($i = 1, $n = count($lines); $i < $n; $i++) {
                $colon = strpos($lines[$i], ':');
                if ($colon !== false) {
                    $name = strtolower(trim(substr($lines[$i], 0, $colon)));
                    $headers[$name] = trim(substr($lines[$i], $colon + 1));
                }
            }

            if (
                preg_match('/^GET\s+(\/api\/v1\/ws(?:\?[^\s]*)?)\s+HTTP\/1\.[01]$/i', $requestLine, $m) === 1
                && strtolower($headers['upgrade'] ?? '') === 'websocket'
                && !empty($headers['sec-websocket-key'])
            ) {
                $this->handleWebSocketUpgrade($conn, $m[1], $headers, $remainder);

                return;
            }

            // Standard HTTP request: replay buffered bytes onto HttpServer via a tiny wrapper
            $replay = new BufferedReplayConnection($conn, $buf);
            $this->emit('connection', [$replay]);
            $replay->flushBuffered();
        };

        $conn->on('data', $onData);
    }

    /**
     * @param array<string, string> $headers
     */
    private function handleWebSocketUpgrade(ConnectionInterface $conn, string $target, array $headers, string $initialRemainder): void
    {
        $query = [];
        $qPos = strpos($target, '?');
        if ($qPos !== false) {
            parse_str(substr($target, $qPos + 1), $query);
        }

        $auth = ($this->authenticator)($headers, $query);
        if ($auth === null) {
            $body = json_encode(['error' => 'UNAUTHORIZED', 'detail' => 'Valid Bearer JWT, X-API-Key, or ?token is required for WebSocket.']);
            $conn->end(
                "HTTP/1.1 401 Unauthorized\r\n"
                . "Content-Type: application/json\r\n"
                . 'Content-Length: ' . strlen((string) $body) . "\r\n"
                . "Connection: close\r\n\r\n"
                . $body
            );

            return;
        }

        $accept = WebSocketHub::computeAcceptKey($headers['sec-websocket-key']);
        $conn->write(
            "HTTP/1.1 101 Switching Protocols\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Accept: {$accept}\r\n\r\n"
        );

        $subId = 'ws:' . Uuid::v4();
        $initialTopics = [];
        if (isset($query['topics']) && is_string($query['topics'])) {
            foreach (explode(',', $query['topics']) as $t) {
                $trimmed = trim($t);
                if ($trimmed !== '') {
                    $initialTopics[] = $trimmed;
                }
            }
        }
        if ($initialTopics === []) {
            $initialTopics = ['world'];
        }

        $this->wsHub->register($subId, static function (array $envelope) use ($conn): void {
            $json = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $conn->write(WebSocketHub::encodeTextFrame($json));
        }, $initialTopics);

        $conn->write(WebSocketHub::encodeTextFrame(json_encode([
            'event' => 'ws.connected',
            'subscriber_id' => $subId,
            'subscribed' => $initialTopics,
            'timestamp' => gmdate('c'),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));

        $frameBuf = $initialRemainder;
        $processFrames = function () use (&$frameBuf, $conn, $subId): void {
            foreach (WebSocketHub::decodeFrames($frameBuf) as $frame) {
                $opcode = $frame['opcode'];
                if ($opcode === WebSocketHub::OPCODE_CLOSE) {
                    $conn->end(WebSocketHub::encodeFrame('', WebSocketHub::OPCODE_CLOSE));
                    $this->wsHub->disconnect($subId);

                    return;
                }
                if ($opcode === WebSocketHub::OPCODE_PING) {
                    $conn->write(WebSocketHub::encodeFrame($frame['payload'], WebSocketHub::OPCODE_PONG));
                    continue;
                }
                if ($opcode === WebSocketHub::OPCODE_TEXT) {
                    $msg = json_decode($frame['payload'], true);
                    if (!is_array($msg)) {
                        continue;
                    }
                    if (isset($msg['subscribe']) && is_array($msg['subscribe'])) {
                        $accepted = $this->wsHub->subscribe($subId, array_map('strval', $msg['subscribe']));
                        $conn->write(WebSocketHub::encodeTextFrame(json_encode([
                            'event' => 'ws.subscribed',
                            'topics' => $accepted,
                            'timestamp' => gmdate('c'),
                        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
                    }
                    if (isset($msg['unsubscribe']) && is_array($msg['unsubscribe'])) {
                        $this->wsHub->unsubscribe($subId, array_map('strval', $msg['unsubscribe']));
                    }
                }
            }
        };

        if ($frameBuf !== '') {
            $processFrames();
        }

        $conn->on('data', static function (string $chunk) use (&$frameBuf, $processFrames): void {
            $frameBuf .= $chunk;
            $processFrames();
        });
        $conn->on('close', function () use ($subId): void {
            $this->wsHub->disconnect($subId);
        });
        $conn->on('error', function () use ($subId): void {
            $this->wsHub->disconnect($subId);
        });
    }
}
