<?php
declare(strict_types=1);

namespace App\Test\TestCase\GraphQL;

use App\GraphQL\BoundedRequestBody;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

final class BoundedRequestBodyTest extends TestCase
{
    public function testSmallHttpBodyWithDelayedEof(): void
    {
        $body = '{"query":"{ apiVersion }"}';
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('eof')->willReturn(false);
        $stream->expects(self::exactly(2))->method('read')
            ->willReturnOnConsecutiveCalls($body, '');
        self::assertSame($body, BoundedRequestBody::read($stream, 16384));
    }

    public function testMultipleShortReadsAtExactLimit(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $reads = [[5, 'ab'], [3, 'cd'], [1, '']];
        $stream->expects(self::exactly(3))->method('read')
            ->willReturnCallback(static function (int $length) use (&$reads): string {
                [$expected, $chunk] = array_shift($reads);
                self::assertSame($expected, $length);

                return $chunk;
            });
        self::assertSame('abcd', BoundedRequestBody::read($stream, 4));
    }

    public function testOversizedBodyRejectedEvenWhenSplit(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->expects(self::exactly(2))->method('read')
            ->willReturnOnConsecutiveCalls('abcd', 'x');
        self::assertNull(BoundedRequestBody::read($stream, 4));
    }
}
