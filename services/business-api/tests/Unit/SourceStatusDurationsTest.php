<?php

namespace Tests\Unit;

use App\Services\Charging\OperationalAnalytics;
use App\Services\Charging\SourceStatusDurations;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class SourceStatusDurationsTest extends TestCase
{
    public function test_protocol_vocabulary_and_explicit_legacy_clearance(): void
    {
        foreach (['Available', 'Preparing', 'Charging', 'SuspendedEVSE', 'SuspendedEV', 'Finishing', 'Reserved', 'Unavailable'] as $status) {
            self::assertSame($status, SourceStatusDurations::observedStatus('1.6', $status, 'NoError'));
            self::assertNull(SourceStatusDurations::observedStatus('1.6', $status, null));
        }
        foreach (['Available', 'Occupied', 'Reserved', 'Unavailable', 'Faulted'] as $status) {
            self::assertSame($status, SourceStatusDurations::observedStatus('2.0.1', $status, null));
        }
        self::assertNull(SourceStatusDurations::observedStatus('2.0.1', 'Charging', null));
        self::assertNull(SourceStatusDurations::observedStatus('1.6', 'Occupied', 'NoError'));
        self::assertSame('Faulted', SourceStatusDurations::observedStatus('1.6', 'Faulted', null));
        self::assertSame('Faulted', SourceStatusDurations::observedStatus('1.6', 'Available', 'GroundFailure'));
    }

    public function test_source_progression_is_exact_and_disagreement_is_sticky(): void
    {
        foreach ([true, 1.0, '01', '+1', ' 1', 2147483648, '2147483648', 0] as $bad) {
            self::assertFalse(SourceStatusDurations::followsSourceEvent($bad, 0));
        }
        self::assertTrue(SourceStatusDurations::followsSourceEvent('2147483647', 2147483646));
        self::assertFalse(SourceStatusDurations::followsSourceEvent(2, 2));
        $first = SourceStatusDurations::mergeObservation(null, '1.6', 'Faulted', 'GroundFailure');
        self::assertFalse($first['ambiguous']);
        $next = SourceStatusDurations::mergeObservation($first, '1.6', 'Faulted', 'InternalError');
        self::assertTrue($next['ambiguous']);
        self::assertTrue(SourceStatusDurations::mergeObservation($next, '1.6', 'Faulted', 'GroundFailure')['ambiguous']);
    }

    public function test_meter_source_rejects_noncanonical_integer_text(): void
    {
        $method = new \ReflectionMethod(OperationalAnalytics::class, 'sourceInteger');
        $report = new OperationalAnalytics;
        foreach ([0, '0', 12, '12', 9007199254740991, '9007199254740991'] as $valid) {
            self::assertSame((int) $valid, $method->invoke($report, $valid));
        }
        foreach ([null, true, 1.0, '-0', '01', '+1', ' 1', '1 ', '1e2', '9007199254740992'] as $invalid) {
            try {
                $method->invoke($report, $invalid);
                self::fail('Noncanonical meter source accepted.');
            } catch (HttpException $error) {
                self::assertSame(409, $error->getStatusCode());
            }
        }
    }
}
