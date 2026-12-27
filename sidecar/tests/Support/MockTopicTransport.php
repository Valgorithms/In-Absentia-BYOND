<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Tests\Support;

use InAbsentia\Sidecar\Bridge\TopicCodec;
use InAbsentia\Sidecar\Bridge\TopicTransportInterface;

final class MockTopicTransport implements TopicTransportInterface
{
    /** @var list<array{host: string, port: int, query: string, params: array<string, mixed>, args: array<string, mixed>}> */
    public array $calls = [];

    /** @var callable(string, array<string, mixed>, array<string, mixed>): array<string, mixed> */
    private $responder;

    public bool $padSwift = true;

    /**
     * @param callable(string, array<string, mixed>, array<string, mixed>): array<string, mixed>|null $responder
     */
    public function __construct(?callable $responder = null)
    {
        $this->responder = $responder ?? static function (string $action, array $args): array {
            return [
                'ok' => true,
                'action' => $action,
                'result' => array_merge(['accepted' => true], $args),
            ];
        };
    }

    public function setResponder(callable $responder): void
    {
        $this->responder = $responder;
    }

    public function sendPacket(string $host, int $port, string $encodedPacket, float $timeoutSeconds): string
    {
        $query = TopicCodec::decodeRequest($encodedPacket);
        parse_str(ltrim($query, '?'), $params);
        $args = [];
        if (isset($params['args']) && is_string($params['args']) && $params['args'] !== '') {
            $decoded = json_decode($params['args'], true);
            if (is_array($decoded)) {
                $args = $decoded;
            }
        }

        $this->calls[] = [
            'host' => $host,
            'port' => $port,
            'query' => $query,
            'params' => $params,
            'args' => $args,
        ];

        $action = (string) ($params['action'] ?? '');
        $replyPayload = ($this->responder)($action, $args, $params);
        $json = json_encode($replyPayload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if ($this->padSwift && ($params['swift'] ?? '') === '1' && strlen($json) < 4200) {
            $json .= str_repeat(' ', 4200 - strlen($json));
        }

        return TopicCodec::encodeStringReply($json);
    }
}
