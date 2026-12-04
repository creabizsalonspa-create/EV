<?php

namespace Tests\Unit;

use App\Services\Ocpi\OcpiMessageHeaders;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OcpiMessageHeadersTest extends TestCase
{
    public function test_single_safe_trace_values_are_echoed_without_transformation(): void
    {
        $request = Request::create('/synthetic-protocol');
        $request->headers->set('X-Request-ID', 'Request-A.123');
        $request->headers->set('x-correlation-id', 'Correlation-B_456');

        $this->assertSame([
            'X-Request-ID' => 'Request-A.123',
            'X-Correlation-ID' => 'Correlation-B_456',
        ], OcpiMessageHeaders::response($request));
    }

    public static function invalidTraceValues(): array
    {
        return [
            [[]],
            [['']],
            [['first', 'second']],
            [['same', 'same']],
            [['first,second']],
            [['first, second']],
            [['space in id']],
            [["line\r\nbreak"]],
            [["control\x7f"]],
            [[str_repeat('x', 129)]],
            [['非ASCII']],
        ];
    }

    #[DataProvider('invalidTraceValues')]
    public function test_only_invalid_trace_is_replaced_with_generated_identifier(array $values): void
    {
        foreach (['X-Request-ID', 'X-Correlation-ID'] as $invalid) {
            $request = Request::create('/synthetic-protocol');
            $other = $invalid === 'X-Request-ID' ? 'X-Correlation-ID' : 'X-Request-ID';
            $request->headers->set($other, 'VALID-SINGLE-TRACE');
            if ($values !== []) {
                $request->headers->set($invalid, $values);
            }

            $result = OcpiMessageHeaders::response($request);
            $this->assertTrue(Str::isUuid($result[$invalid]));
            $this->assertNotContains($result[$invalid], $values);
            $this->assertSame('VALID-SINGLE-TRACE', $result[$other]);
        }
    }

    public function test_two_missing_headers_receive_independent_identifiers(): void
    {
        $result = OcpiMessageHeaders::response(Request::create('/synthetic-protocol'));

        $this->assertTrue(Str::isUuid($result['X-Request-ID']));
        $this->assertTrue(Str::isUuid($result['X-Correlation-ID']));
        $this->assertNotSame($result['X-Request-ID'], $result['X-Correlation-ID']);
    }
}
