<?php

namespace PulseOps\LaravelSdk\Transport;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Bounded in-memory PSR-7 stream sink for Guzzle HTTP response reception.
 *
 * Enforces a hard maximum decoded byte count during write() callbacks (including
 * libcurl's CURLOPT_WRITEFUNCTION and Guzzle's StreamHandler), aborting oversized
 * transfers immediately before the response can be buffered into memory.
 */
final class BoundedResponseSink implements StreamInterface
{
    private string $buffer = '';
    private int $position = 0;
    private int $bytesWritten = 0;
    private bool $closed = false;
    private bool $exceeded = false;

    public function __construct(
        private readonly int $maxBytes = 16384
    ) {
    }

    public function hasExceededLimit(): bool
    {
        return $this->exceeded;
    }

    public function getBytesWritten(): int
    {
        return $this->bytesWritten;
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function __toString(): string
    {
        if ($this->closed || $this->exceeded) {
            return '';
        }

        return $this->buffer;
    }

    public function close(): void
    {
        $this->buffer = '';
        $this->position = 0;
        $this->closed = true;
    }

    public function detach()
    {
        $this->close();

        return null;
    }

    public function getSize(): ?int
    {
        return $this->closed ? null : strlen($this->buffer);
    }

    public function tell(): int
    {
        if ($this->closed) {
            throw new RuntimeException('Stream is closed.');
        }

        return $this->position;
    }

    public function eof(): bool
    {
        return $this->closed || $this->position >= strlen($this->buffer);
    }

    public function isSeekable(): bool
    {
        return ! $this->closed;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        if ($this->closed) {
            throw new RuntimeException('Stream is closed.');
        }

        $length = strlen($this->buffer);
        $newPos = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => $length + $offset,
            default => throw new RuntimeException('Invalid seek whence.'),
        };

        if ($newPos < 0) {
            throw new RuntimeException('Cannot seek before start of stream.');
        }

        $this->position = min($newPos, $length);
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return ! $this->closed;
    }

    public function write(string $string): int
    {
        if ($this->closed) {
            throw new RuntimeException('Cannot write to a closed stream.');
        }

        $chunkLength = strlen($string);

        if (($this->bytesWritten + $chunkLength) > $this->maxBytes) {
            $this->exceeded = true;
            $this->close();

            throw new ResponseSizeExceededException('HTTP response body exceeded bounded reception limit.');
        }

        $this->buffer .= $string;
        $this->bytesWritten += $chunkLength;
        $this->position = strlen($this->buffer);

        return $chunkLength;
    }

    public function isReadable(): bool
    {
        return ! $this->closed;
    }

    public function read(int $length): string
    {
        if ($this->closed) {
            throw new RuntimeException('Stream is closed.');
        }

        if ($length <= 0 || $this->eof()) {
            return '';
        }

        $chunk = substr($this->buffer, $this->position, $length);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        if ($this->closed) {
            throw new RuntimeException('Stream is closed.');
        }

        $remaining = substr($this->buffer, $this->position);
        $this->position = strlen($this->buffer);

        return $remaining;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
