<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming;

use Prism\Prism\Exceptions\PrismException;
use Psr\Http\Message\StreamInterface;
use Stringable;

/**
 * A response body that stops at its StreamDeadline.
 *
 * Every read checks the deadline before it starts and after it returns. A read
 * that crosses the deadline is discarded: the underlying stream is closed and
 * PrismStreamDeadlineExceededException is thrown, so no partial data reaches a
 * stream handler after the deadline. A read that is already blocked waiting
 * for bytes is still bounded by the client's per-read timeout.
 */
class DeadlineStream implements StreamInterface, Stringable
{
    public function __construct(
        protected StreamInterface $stream,
        protected StreamDeadline $deadline,
    ) {}

    public function __toString(): string
    {
        if ($this->isSeekable()) {
            $this->seek(0);
        }

        return $this->getContents();
    }

    public function read(int $length): string
    {
        $this->enforce();

        $chunk = $this->stream->read($length);

        $this->enforce();

        return $chunk;
    }

    public function getContents(): string
    {
        $contents = '';

        while (! $this->eof()) {
            $chunk = $this->read(8192);

            if ($chunk === '') {
                break;
            }

            $contents .= $chunk;
        }

        return $contents;
    }

    public function close(): void
    {
        $this->stream->close();
    }

    /**
     * Refused: the detached resource could be read past the deadline.
     */
    public function detach()
    {
        throw new PrismException('A stream bounded by a deadline cannot be detached; read it through the stream instead.');
    }

    public function getSize(): ?int
    {
        return $this->stream->getSize();
    }

    public function tell(): int
    {
        return $this->stream->tell();
    }

    public function eof(): bool
    {
        return $this->stream->eof();
    }

    public function isSeekable(): bool
    {
        return $this->stream->isSeekable();
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $this->stream->seek($offset, $whence);
    }

    public function rewind(): void
    {
        $this->stream->rewind();
    }

    public function isWritable(): bool
    {
        return $this->stream->isWritable();
    }

    public function write(string $string): int
    {
        return $this->stream->write($string);
    }

    public function isReadable(): bool
    {
        return $this->stream->isReadable();
    }

    public function getMetadata(?string $key = null)
    {
        return $this->stream->getMetadata($key);
    }

    protected function enforce(): void
    {
        $this->deadline->enforce(fn () => $this->stream->close());
    }
}
