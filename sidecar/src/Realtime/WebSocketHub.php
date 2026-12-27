<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Realtime;

final class WebSocketHub
{
    public const VALID_TOPIC_PREFIXES = ['character:', 'zone:'];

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
     * Encode a server-to-client unmasked RFC 6455 text frame.
     */
    public static function encodeTextFrame(string $text): string
    {
        $len = strlen($text);
        if ($len <= 125) {
            return "\x81" . chr($len) . $text;
        }
        if ($len <= 0xFFFF) {
            return "\x81" . chr(126) . pack('n', $len) . $text;
        }

        return "\x81" . chr(127) . pack('J', $len) . $text;
    }
}
