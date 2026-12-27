<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Realtime;

use Evenement\EventEmitter;
use React\Socket\ConnectionInterface;
use React\Stream\Util;
use React\Stream\WritableStreamInterface;

/**
 * Wraps a ReactPHP ConnectionInterface to replay initial peeked header bytes into HttpServer.
 */
final class BufferedReplayConnection extends EventEmitter implements ConnectionInterface
{
    private string $buffered;

    public function __construct(
        private readonly ConnectionInterface $inner,
        string $initialBytes,
    ) {
        $this->buffered = $initialBytes;
        $this->inner->on('data', fn (string $d) => $this->emit('data', [$d]));
        $this->inner->on('end', fn () => $this->emit('end'));
        $this->inner->on('close', fn () => $this->emit('close'));
        $this->inner->on('error', fn (\Throwable $e) => $this->emit('error', [$e]));
        $this->inner->on('drain', fn () => $this->emit('drain'));
    }

    public function flushBuffered(): void
    {
        if ($this->buffered !== '') {
            $chunk = $this->buffered;
            $this->buffered = '';
            $this->emit('data', [$chunk]);
        }
    }

    public function getRemoteAddress(): ?string
    {
        return $this->inner->getRemoteAddress();
    }

    public function getLocalAddress(): ?string
    {
        return $this->inner->getLocalAddress();
    }

    public function isReadable(): bool
    {
        return $this->inner->isReadable();
    }

    public function isWritable(): bool
    {
        return $this->inner->isWritable();
    }

    public function pause(): void
    {
        $this->inner->pause();
    }

    public function resume(): void
    {
        $this->inner->resume();
    }

    public function pipe(WritableStreamInterface $dest, array $options = []): WritableStreamInterface
    {
        return Util::pipe($this, $dest, $options);
    }

    public function write($data): bool
    {
        return $this->inner->write($data);
    }

    public function end($data = null): void
    {
        $this->inner->end($data);
    }

    public function close(): void
    {
        $this->inner->close();
    }
}
