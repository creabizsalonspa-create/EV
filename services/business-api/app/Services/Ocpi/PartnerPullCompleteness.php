<?php

namespace App\Services\Ocpi;

/** Verify advertised partner pagination totals before accepting a complete pull. */
final class PartnerPullCompleteness
{
    private ?int $total = null;

    public function __construct(private array $initialQuery, private int $recordLimit) {}

    private static function integer(mixed $value, bool $positive = false): int
    {
        if (! is_string($value) || preg_match('/^(0|[1-9][0-9]{0,18})$/D', $value) !== 1
            || (string) (int) $value !== $value || ($positive && $value === '0')) {
            throw new OcpiException('Invalid partner pagination count.');
        }

        return (int) $value;
    }

    private static function header(array $values, bool $positive = false): ?int
    {
        if ($values === []) {
            return null;
        }
        if (count($values) !== 1) {
            throw new OcpiException('Ambiguous partner pagination count.');
        }

        return self::integer($values[0], $positive);
    }

    private function initialOffset(): int
    {
        // A noninitial cursor or page does not identify how many records
        // precede the requested window. Never guess an authoritative total.
        if (isset($this->initialQuery['cursor'])
            || (isset($this->initialQuery['page']) && $this->initialQuery['page'] !== ['page', '1'])) {
            throw new OcpiException('Partner pagination total cannot be verified for the initial cursor.');
        }
        if (! isset($this->initialQuery['offset'])) {
            return 0;
        }
        [$name, $value] = $this->initialQuery['offset'];
        if ($name !== 'offset') {
            throw new OcpiException('Ambiguous partner pagination offset.');
        }

        return self::integer($value);
    }

    public function observe(array $totalHeaders, array $limitHeaders, int $pageCount, int $received, bool $hasNext): void
    {
        $total = self::header($totalHeaders);
        $limit = self::header($limitHeaders, true);
        if ($pageCount < 0 || $received < $pageCount || $received > $this->recordLimit
            || ($limit !== null && $pageCount > $limit)) {
            throw new OcpiException('Partner pagination exceeded the advertised or configured limit.');
        }
        if ($total === null) {
            if ($this->total !== null) {
                throw new OcpiException('Partner pagination total disappeared during the pull.');
            }

            return;
        }
        if ($this->total !== null && $this->total !== $total) {
            throw new OcpiException('Partner pagination total changed during the pull.');
        }
        $this->total = $total;
        $remaining = max(0, $total - $this->initialOffset());
        if ($remaining > $this->recordLimit || $received > $remaining
            || ($hasNext && ($received === $remaining || $pageCount === 0))
            || (! $hasNext && $received !== $remaining)) {
            throw new OcpiException('Partner pagination did not establish a complete bounded source window.');
        }
    }
}
