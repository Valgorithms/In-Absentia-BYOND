<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Realtime;

final class WebSocketHub
{
    public const VALID_TOPIC_PREFIXES = ['character:', 'zone:', 'region:'];

    public const OPCODE_TEXT = 0x01;
    public const OPCODE_CLOSE = 0x08;
    public const OPCODE_PING = 0x09;
    public const OPCODE_PONG = 0x0A;

    /** @var array<string, callable(array<string, mixed>): void> */
    private array $subscribers = [];

    /** @var array<string, array<string, true>> topic => [subscriberId => true] */
    private array $topicIndex = [];

    /** @var list<array{topic: string, event: string, payload: array<string, mixed>, timestamp: string}> */
    private array $recentEvents = [];

    /**
     * @param callable(array<string, mixed>): void $sender
     * @param list<string> $topics
     */
    public function register(string $subscriberId, callable $sender, array $topics = []): void
    {
        $this->subscribers[$subscriberId] = $sender;
        if ($topics !== []) {
            $this->subscribe($subscriberId, $topics);
        }
    }

    /**
     * @param list<string> $topics
     * @return list<string> Accepted topics
     */
    public function subscribe(string $subscriberId, array $topics): array
    {
        if (!isset($this->subscribers[$subscriberId])) {
            return [];
        }

        $accepted = [];
        foreach ($topics as $topic) {
            if (!self::isValidTopic($topic)) {
                continue;
            }
            $this->topicIndex[$topic][$subscriberId] = true;
            $accepted[] = $topic;
        }

        return $accepted;
    }

    /**
     * @param list<string> $topics
     */
    public function unsubscribe(string $subscriberId, array $topics): void
    {
        foreach ($topics as $topic) {
            unset($this->topicIndex[$topic][$subscriberId]);
            if (($this->topicIndex[$topic] ?? []) === []) {
                unset($this->topicIndex[$topic]);
            }
        }
    }

    public function disconnect(string $subscriberId): void
    {
        unset($this->subscribers[$subscriberId]);
        foreach (array_keys($this->topicIndex) as $topic) {
            unset($this->topicIndex[$topic][$subscriberId]);
            if ($this->topicIndex[$topic] === []) {
                unset($this->topicIndex[$topic]);
            }
        }
    }

    public function subscriberCount(): int
    {
        return count($this->subscribers);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function publish(string $topic, string $event, array $payload): int
    {
        $envelope = [
            'topic' => $topic,
            'event' => $event,
            'payload' => $payload,
            'timestamp' => gmdate('c'),
        ];

        $this->recentEvents[] = $envelope;
        if (count($this->recentEvents) > 200) {
            array_shift($this->recentEvents);
        }

        $delivered = 0;
        $targets = $this->topicIndex[$topic] ?? [];
        foreach (array_keys($targets) as $subscriberId) {
            $sender = $this->subscribers[$subscriberId] ?? null;
            if ($sender === null) {
                continue;
            }
            try {
                $sender($envelope);
                $delivered++;
            } catch (\Throwable) {
                $this->disconnect($subscriberId);
            }
        }

        return $delivered;
    }

    /**
     * @return list<array{topic: string, event: string, payload: array<string, mixed>, timestamp: string}>
     */
    public function recentEvents(): array
    {
        return $this->recentEvents;
    }

    public static function isValidTopic(string $topic): bool
    {
        if ($topic === 'world') {
            return true;
        }
        foreach (self::VALID_TOPIC_PREFIXES as $prefix) {
            if (str_starts_with($topic, $prefix) && strlen($topic) > strlen($prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * RFC 6455 Sec-WebSocket-Accept computation for live HTTP upgrade handling.
     */
    public static function computeAcceptKey(string $clientKey): string
    {
        return base64_encode(sha1(trim($clientKey) . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
    }

    /**
     * Encode a server-to-client unmasked RFC 6455 frame.
     */
    public static function encodeFrame(string $payload, int $opcode = self::OPCODE_TEXT): string
    {
        $first = chr(0x80 | ($opcode & 0x0F));
        $len = strlen($payload);
        if ($len <= 125) {
            return $first . chr($len) . $payload;
        }
        if ($len <= 0xFFFF) {
            return $first . chr(126) . pack('n', $len) . $payload;
        }

        return $first . chr(127) . pack('J', $len) . $payload;
    }

    public static function encodeTextFrame(string $text): string
    {
        return self::encodeFrame($text, self::OPCODE_TEXT);
    }

    /**
     * Encode a masked client-to-server RFC 6455 frame (useful for clients & tests).
     */
    public static function encodeMaskedClientFrame(string $payload, int $opcode = self::OPCODE_TEXT): string
    {
        $first = chr(0x80 | ($opcode & 0x0F));
        $len = strlen($payload);
        if ($len <= 125) {
            $header = $first . chr(0x80 | $len);
        } elseif ($len <= 0xFFFF) {
            $header = $first . chr(0x80 | 126) . pack('n', $len);
        } else {
            $header = $first . chr(0x80 | 127) . pack('J', $len);
        }

        $mask = random_bytes(4);
        $masked = '';
        for ($i = 0; $i < $len; $i++) {
            $masked .= $payload[$i] ^ $mask[$i % 4];
        }

        return $header . $mask . $masked;
    }

    /**
     * Decode all complete RFC 6455 frames from a stream buffer (updating $buffer with any trailing partial frame).
     *
     * @return list<array{opcode: int, payload: string}>
     */
    public static function decodeFrames(string &$buffer): array
    {
        $frames = [];
        while (strlen($buffer) >= 2) {
            $b1 = ord($buffer[0]);
            $b2 = ord($buffer[1]);
            $opcode = $b1 & 0x0F;
            $masked = ($b2 & 0x80) !== 0;
            $payloadLen = $b2 & 0x7F;
            $offset = 2;

            if ($payloadLen === 126) {
                if (strlen($buffer) < 4) {
                    break;
                }
                /** @var array{len: int} $u */
                $u = unpack('nlen', substr($buffer, 2, 2));
                $payloadLen = $u['len'];
                $offset = 4;
            } elseif ($payloadLen === 127) {
                if (strlen($buffer) < 10) {
                    break;
                }
                /** @var array{len: int} $u */
                $u = unpack('Jlen', substr($buffer, 2, 8));
                $payloadLen = $u['len'];
                $offset = 10;
            }

            $maskLen = $masked ? 4 : 0;
            $totalLen = $offset + $maskLen + $payloadLen;
            if (strlen($buffer) < $totalLen) {
                break;
            }

            $mask = $masked ? substr($buffer, $offset, 4) : '';
            $raw = substr($buffer, $offset + $maskLen, $payloadLen);
            $buffer = substr($buffer, $totalLen);

            if ($masked) {
                $unmasked = '';
                for ($i = 0; $i < $payloadLen; $i++) {
                    $unmasked .= $raw[$i] ^ $mask[$i % 4];
                }
                $raw = $unmasked;
            }

            $frames[] = ['opcode' => $opcode, 'payload' => $raw];
        }

        return $frames;
    }

    /**
     * Format an event envelope as a Server-Sent Events (SSE) frame.
     *
     * @param array{topic: string, event: string, payload: array<string, mixed>, timestamp: string} $envelope
     */
    public static function formatSseEvent(array $envelope): string
    {
        $event = preg_replace('/[\r\n]/', '', (string) ($envelope['event'] ?? 'message')) ?: 'message';
        $json = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return "event: {$event}\ndata: {$json}\n\n";
    }
}
