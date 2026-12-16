<?php

namespace Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use Mupy\ProvetApi\Enums\Operator;
use Mupy\ProvetApi\Paths\Query;
use PHPUnit\Framework\TestCase;

class QueryTest extends TestCase
{
    public function test_it_formats_dates_as_wall_clock_time(): void
    {
        $since = new DateTimeImmutable('2026-12-15 10:30:00', new DateTimeZone('Europe/Madrid'));

        $params = (new Query)->modifiedSince($since)->createdSince('2026-01-01 00:00:00')->toArray();

        $this->assertSame([
            'modified__gte' => '2026-12-15 10:30:00',
            'created__gte' => '2026-01-01 00:00:00',
        ], $params);
    }

    public function test_it_formats_dates_inside_where(): void
    {
        $params = (new Query)
            ->where('date', Operator::RANGE, [new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-31 23:59:59')])
            ->toArray();

        $this->assertSame(['date__range' => '2026-01-01 00:00:00,2026-01-31 23:59:59'], $params);
    }

    public function test_it_adds_raw_parameters_and_the_not_null_operator(): void
    {
        $params = (new Query)
            ->param('client', 42)
            ->where('invoice_number', Operator::NOT_NULL, true)
            ->perPage(100)
            ->toArray();

        $this->assertSame([
            'client' => '42',
            'invoice_number__not_null' => 'true',
            'page_size' => 100,
        ], $params);
    }
}
