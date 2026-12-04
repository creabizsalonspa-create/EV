<?php

namespace Tests\Unit;

use App\Services\Charging\CommandTransportReceipt;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommandTransportReceiptTest extends TestCase
{
    public static function malformed(): array
    {
        return [
            ['{"0":{"success":true}}'],
            ['[{"success":false,"success":true}]'],
            ['[{"success":false,"\u0073uccess":true}]'],
            ['[{"success":true,"detail":{"key":1,"\u006bey":2}}]'],
            ['[{"success":"true"}]'],
            ['[{"success":1}]'],
            ['[{"success":null}]'],
            ['[]'],
            ['[null]'],
            ['[{"success":true},{"success":false}]'],
            ['[{"success":true,"detail":"'.str_repeat('a', 32768).'"}]'],
            ['[{"success":true,"detail":"'.chr(255).'"}]'],
            ['[{"success":true,"detail":'.str_repeat('[', 16).'0'.str_repeat(']', 16).'}]'],
        ];
    }

    #[DataProvider('malformed')]
    public function test_ambiguous_or_unbounded_receipt_is_not_authoritative(string $raw): void
    {
        $this->assertNull(CommandTransportReceipt::decode($raw));
    }

    public function test_typed_receipts_preserve_existing_adapter_contracts(): void
    {
        $this->assertSame([['success' => true]], CommandTransportReceipt::decode('[{"success":true}]'));
        $this->assertSame([['success' => false]], CommandTransportReceipt::decode('[{"success":false}]'));
        $this->assertSame([['success' => true, 'detail' => ['x' => 1]]],
            CommandTransportReceipt::decode('[{"success":true,"detail":{"x":1}}]'));
        $prefix = '[{"success":true,"detail":"';
        $suffix = '"}]';
        $boundary = $prefix.str_repeat('a', 32768 - strlen($prefix) - strlen($suffix)).$suffix;
        $this->assertNotNull(CommandTransportReceipt::decode($boundary));
        $this->assertNull(CommandTransportReceipt::decode($boundary.' '));
    }
}
