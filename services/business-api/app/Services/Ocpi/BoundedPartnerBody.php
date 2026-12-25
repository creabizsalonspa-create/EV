<?php

namespace App\Services\Ocpi;

use Psr\Http\Message\StreamInterface;

/** Consume only a complete, bounded peer response; always release its stream. */
final class BoundedPartnerBody
{
    public static function read(StreamInterface $stream, int $maxBytes): string
    {
        $text = '';
        try {
            while (! $stream->eof() && strlen($text) <= $maxBytes) {
                $chunk = $stream->read(min(8192, $maxBytes + 1 - strlen($text)));
                if ($chunk === '' && ! $stream->eof()) {
                    throw new OcpiException('Operator response stream stopped before completion.');
                }
                $text .= $chunk;
            }
            if (strlen($text) > $maxBytes) {
                throw new OcpiException('Operator response exceeded the accepted size.');
            }

            return $text;
        } finally {
            $stream->close();
        }
    }
}
