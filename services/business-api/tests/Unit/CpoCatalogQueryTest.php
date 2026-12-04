<?php

namespace Tests\Unit;

use App\Services\Ocpi\CpoCatalogQuery;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CpoCatalogQueryTest extends TestCase
{
    public function test_empty_and_exact_scalar_query_preserve_wire_order_and_offsets(): void
    {
        $this->assertSame([], CpoCatalogQuery::parse(''));
        $this->assertSame([
            'date_from' => '2026-11-21T12:00:00.000001+04:00',
            'limit' => '25',
            'offset' => '0',
        ], CpoCatalogQuery::parse('date%5Ffrom=2026-11-21T12%3A00%3A00.000001%2B04%3A00&limit=25&offset=0'));
    }

    public static function malformedQueries(): array
    {
        return [
            ['limit=1&limit=100'],
            ['limit=1&l%69mit=100'],
            ['date_from=x&date.from=y'],
            ['date+from=x'],
            ['limit%5B%5D=1'],
            ['LIMIT=1'],
            ['limit=1;offset=2'],
            ['limit=%ZZ'],
            ['limit=%00'],
            ['limit=+1'],
            ['limit='],
            ['limit'],
            ['limit=1&'],
            ['limit=1&&offset=0'],
            ['limit='.str_repeat('1', 81)],
            [str_repeat('x', 2049)],
            ['unapproved=1'],
            ['limit=1%0A'],
            ['limit=1&offset=0&offset=0'],
        ];
    }

    #[DataProvider('malformedQueries')]
    public function test_ambiguous_or_unbounded_query_is_rejected(string $query): void
    {
        $this->expectException(InvalidArgumentException::class);
        CpoCatalogQuery::parse($query);
    }
}
