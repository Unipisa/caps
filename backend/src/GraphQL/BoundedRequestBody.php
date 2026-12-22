<?php
declare(strict_types=1);

namespace App\GraphQL;

use Psr\Http\Message\StreamInterface;

final class BoundedRequestBody
{
    /**
     * Read at most limit + 1 bytes, returning null when the limit is exceeded.
     * An HTTP input stream can return a short read before reporting EOF.
     * Probe for additional bytes instead of treating a false EOF as oversize.
     */
    public static function read(StreamInterface $stream, int $limit): ?string
    {
        $body = '';
        while (strlen($body) <= $limit) {
            $chunk = $stream->read($limit + 1 - strlen($body));
            if ($chunk === '') {
                return $body;
            }
            $body .= $chunk;
        }

        return null;
    }
}
