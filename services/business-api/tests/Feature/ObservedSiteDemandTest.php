<?php

namespace Tests\Feature;

use App\Services\Charging\ObservedSiteDemand;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ObservedSiteDemandTest extends TestCase
{
    public function test_concurrent_distinct_evses_sum_only_during_overlap_and_adjacent_intervals_do_not_overlap(): void
    {
        $report = app(ObservedSiteDemand::class)->project([[0, 10, 1, 100], [5, 15, 2, 200], [15, 20, 2, 400]]);
        $this->assertSame(400, $report['maximum_observed_site_interval_average_w']);
        $this->assertSame(20, $report['demand_observed_seconds']);
        $this->assertSame(0, $report['demand_ambiguous_evse_seconds']);
        $overlap = app(ObservedSiteDemand::class)->project([[0, 10, 1, 100], [5, 15, 2, 200]]);
        $this->assertSame(300, $overlap['maximum_observed_site_interval_average_w']);
    }

    public function test_conflicting_same_evse_sessions_are_excluded_while_other_evses_remain_observed(): void
    {
        $report = app(ObservedSiteDemand::class)->project([[0, 10, 1, 100], [0, 10, 1, 200], [0, 10, 2, 50]]);
        $this->assertSame(50, $report['maximum_observed_site_interval_average_w']);
        $this->assertSame(10, $report['demand_ambiguous_evse_seconds']);
        $this->assertSame(10, $report['demand_observed_seconds']);
        $missing = app(ObservedSiteDemand::class)->project([[0, 10, 1, 100], [0, 10, 1, 100]]);
        $this->assertNull($missing['maximum_observed_site_interval_average_w']);
        $this->assertSame(0, $missing['demand_observed_seconds']);
        $this->assertNull(app(ObservedSiteDemand::class)->project([])['maximum_observed_site_interval_average_w']);
        $this->assertSame(0, app(ObservedSiteDemand::class)->project([[0, 10, 1, 0]])['maximum_observed_site_interval_average_w']);
    }

    public function test_simultaneous_evse_handoff_removes_previous_power_before_checked_addition(): void
    {
        $maximum = 9_007_199_254_740_991;
        $report = app(ObservedSiteDemand::class)->project([
            [10, 20, 2, $maximum],
            [0, 10, 1, $maximum],
        ]);

        $this->assertSame($maximum, $report['maximum_observed_site_interval_average_w']);
        $this->assertSame(20, $report['demand_observed_seconds']);
        $this->assertSame(0, $report['demand_ambiguous_evse_seconds']);
    }

    public function test_staggered_overlaps_restore_each_evse_and_preserve_measured_zero(): void
    {
        $report = app(ObservedSiteDemand::class)->project([
            [0, 20, 1, 100], [5, 10, 1, 300],
            [0, 20, 2, 0], [8, 12, 2, 200],
            [22, 24, 2, 0],
        ]);

        $this->assertSame(100, $report['maximum_observed_site_interval_average_w']);
        $this->assertSame(20, $report['demand_observed_seconds']);
        $this->assertSame(9, $report['demand_ambiguous_evse_seconds']);
    }

    public function test_projection_matches_independent_per_second_oracle_for_staggered_overlaps(): void
    {
        for ($seed = 0; $seed < 64; $seed++) {
            $spans = [];
            for ($i = 0; $i < 24; $i++) {
                $start = ($i * 13 + $seed * 7) % 24;
                $spans[] = [$start, $start + 1 + ($i * 7 + $seed) % 8, ($i + $seed) % 5, ($i * 19 + $seed) % 101];
            }
            $maximum = null;
            $observed = 0;
            $ambiguous = 0;
            for ($second = 0; $second < 32; $second++) {
                $groups = [];
                foreach ($spans as [$start, $end, $evse, $watts]) {
                    if ($start <= $second && $second < $end) {
                        $groups[$evse][] = $watts;
                    }
                }
                $known = [];
                foreach ($groups as $readings) {
                    if (count($readings) === 1) {
                        $known[] = $readings[0];
                    } else {
                        $ambiguous++;
                    }
                }
                if ($known !== []) {
                    $observed++;
                    $sum = array_sum($known);
                    $maximum = $maximum === null ? $sum : max($maximum, $sum);
                }
            }
            $expected = ['maximum_observed_site_interval_average_w' => $maximum, 'demand_observed_seconds' => $observed, 'demand_ambiguous_evse_seconds' => $ambiguous];
            $this->assertSame($expected, app(ObservedSiteDemand::class)->project($spans));
            $this->assertSame($expected, app(ObservedSiteDemand::class)->project(array_reverse($spans)));
        }
    }

    public function test_ambiguous_evse_seconds_cannot_exceed_exact_report_bounds(): void
    {
        $maximum = 9_007_199_254_740_991;
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Report exceeds exact numeric bounds.');
        app(ObservedSiteDemand::class)->project([
            [0, $maximum, 1, 0], [0, $maximum, 1, 1],
            [0, $maximum, 2, 0], [0, $maximum, 2, 1],
        ]);
    }

    public function test_invalid_interval_cannot_leave_phantom_active_power(): void
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Invalid accepted demand interval.');
        app(ObservedSiteDemand::class)->project([[0, 10, 1, 100], [5, 5, 2, 200]]);
    }

    public function test_concurrent_sum_rejects_inexact_numbers_instead_of_overflowing(): void
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionMessage('Report exceeds exact numeric bounds.');
        app(ObservedSiteDemand::class)->project([[0, 10, 1, 9007199254740991], [0, 10, 2, 1]]);
    }
}
