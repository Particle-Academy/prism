<?php

declare(strict_types=1);

namespace Prism\Prism\Streaming;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * A response body whose read fails once it waited out its timeout. PHP reports
 * that as an empty read of a stream that has not ended, so a reader that waits
 * for the end would wait forever.
 *
 * @internal
 */
class SilentStream implements StreamInterface
{
    use StreamDecoratorTrait;

    protected StreamInterface $stream;

    public function read(int $length): string
    {
        $read = $this->stream->read($length);

        if ($read === '' && $this->stream->getMetadata('timed_out') === true) {
            throw new RuntimeException('The stream sent nothing for a whole read timeout.');
        }

        return $read;
    }
}
