<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Bridge;

final class TcpTopicTransport implements TopicTransportInterface
{
    public function sendPacket(string $host, int $port, string $encodedPacket, float $timeoutSeconds): string
    {
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client(
            sprintf('tcp://%s:%d', $host, $port),
            $errno,
            $errstr,
            $timeoutSeconds,
            STREAM_CLIENT_CONNECT
        );
        if ($socket === false) {
            throw new TopicException('byond_unreachable', "BYOND Topic TCP connect failed ({$errno}): {$errstr}", 503);
        }

        try {
            $sec = (int) floor($timeoutSeconds);
            $usec = (int) round(($timeoutSeconds - $sec) * 1_000_000);
            stream_set_timeout($socket, max(0, $sec), max(0, $usec));

            $written = fwrite($socket, $encodedPacket);
            if ($written !== strlen($encodedPacket)) {
                throw new TopicException('byond_write_failed', 'Failed to write complete BYOND Topic packet.', 502);
            }

            $header = $this->readExact($socket, 4);
            if (substr($header, 0, 2) !== TopicCodec::MAGIC) {
                throw new TopicException('byond_bad_magic', 'Unexpected BYOND Topic response magic.', 502);
            }
            /** @var array{len: int} $unpacked */
            $unpacked = unpack('nlen', substr($header, 2, 2));
            $body = $unpacked['len'] > 0 ? $this->readExact($socket, $unpacked['len']) : '';

            return $header . $body;
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param resource $socket
     */
    private function readExact($socket, int $length): string
    {
        $buf = '';
        while (strlen($buf) < $length) {
            $chunk = fread($socket, $length - strlen($buf));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($socket);
                if (!empty($meta['timed_out'])) {
                    throw new TopicException('byond_timeout', 'BYOND Topic request timed out.', 504);
                }
                throw new TopicException('byond_eof', 'BYOND Topic connection closed prematurely.', 502);
            }
            $buf .= $chunk;
        }

        return $buf;
    }
}
