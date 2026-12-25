<?php

namespace Tests\Unit;

use App\Services\Charging\FirmwareReviewEvidence;
use App\Services\Charging\SourceJson;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FirmwareReviewEvidenceTest extends TestCase
{
    public static function shapes(): array
    {
        $cases = [];
        foreach (['ChargingStations', 'OCPPMessages'] as $field) {
            foreach ([
                ['[]', true],
                ['[{"id":1}]', true],
                ['[{"id":2147483647,"payload":{"status":"Installed","requestId":1}}]', true],
                ['{}', false],
                ['{"0":{"id":1}}', false],
                ['[[]]', false],
                ['[null]', false],
                ['[{"id":0}]', false],
                ['[{"id":-1}]', false],
                ['[{"id":2147483648}]', false],
                ['[{"id":"1"}]', false],
                ['[{"id":1.0}]', false],
                ['[{"id":1,"payload":[]}]', false],
                ['[{"id":1,"payload":null}]', false],
                ['[{"id":1,"payload":"Installed"}]', false],
            ] as [$rows, $expected]) {
                $cases[] = ['{"'.$field.'":'.$rows.'}', $expected];
            }
        }

        return $cases;
    }

    #[DataProvider('shapes')]
    public function test_only_exact_json_types_and_bounded_source_ids_are_accepted(string $body, bool $expected): void
    {
        $decoded = SourceJson::decode($body, 65536, 32);
        $this->assertInstanceOf(\stdClass::class, $decoded);
        $this->assertSame($expected, FirmwareReviewEvidence::valid($decoded));
    }
}
