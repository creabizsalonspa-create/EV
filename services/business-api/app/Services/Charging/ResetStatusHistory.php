<?php

namespace App\Services\Charging;

use DateTimeInterface;

/** Validate each consecutive observation, not only a connector's newest row. */
final class ResetStatusHistory
{
    private array $previous = [];

    public function observe(int $connector, DateTimeInterface $at, string $status, ?string $error): bool
    {
        $prior = $this->previous[$connector] ?? null;
        if ($prior !== null && ($at > $prior['at'] ||
            ($at == $prior['at'] && ($status !== $prior['status'] || $error !== $prior['error'])))) {
            return false;
        }
        $this->previous[$connector] = compact('at', 'status', 'error');

        return true;
    }
}
