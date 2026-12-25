<?php

namespace Tests\Unit;

use App\Services\Ocpi\BoundedPartnerBody;
use App\Services\Ocpi\OcpiException;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final class BoundedPartnerBodyTest extends TestCase
{
    public function test_exact_byte_boundary_and_empty_body_release_stream(): void
    {
        foreach (['', '12345678', str_repeat('x', 16384)] as $body) {
            $stream = Utils::streamFor($body);
            $this->assertSame($body, BoundedPartnerBody::read($stream, strlen($body)));
            $this->assertFalse($stream->isReadable());
        }
    }

    public function test_oversize_body_is_rejected_and_closed(): void
    {
        $stream = Utils::streamFor('123456789');
        try {
            BoundedPartnerBody::read($stream, 8);
            $this->fail('Oversized peer response was accepted.');
        } catch (OcpiException $error) {
            $this->assertSame('Operator response exceeded the accepted size.', $error->getMessage());
            $this->assertFalse($stream->isReadable());
        }
    }

    public function test_stalled_peer_stream_fails_after_one_read_without_busy_loop(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('eof')->willReturn(false);
        $stream->expects($this->once())->method('read')->with(9)->willReturn('');
        $stream->expects($this->once())->method('close');
        $this->expectException(OcpiException::class);
        $this->expectExceptionMessage('Operator response stream stopped before completion.');
        BoundedPartnerBody::read($stream, 8);
    }

    public function test_transport_read_exception_still_closes_stream(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('eof')->willReturn(false);
        $stream->expects($this->once())->method('read')->willThrowException(new RuntimeException('Synthetic read failure'));
        $stream->expects($this->once())->method('close');
        $this->expectException(RuntimeException::class);
        BoundedPartnerBody::read($stream, 8);
    }
}
