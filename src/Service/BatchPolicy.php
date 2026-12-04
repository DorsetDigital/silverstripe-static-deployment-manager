<?php

declare(strict_types=1);

namespace DorsetDigital\StaticDeployment\Service;

/**
 * A fixed consolidation window starts at the oldest ordinary request.
 * Explicit schedules are deadlines for dispatch, never early execution.
 */
final class BatchPolicy
{
    /**
     * @param list<array{id:int, eligibleAt:int, scheduled:bool}> $requests
     * @return list<int>
     */
    public function select(array $requests, int $now, int $window = 300, bool $force = false): array
    {
        if ($window < 0) {
            throw new \InvalidArgumentException('Window must be non-negative');
        }
        $eligible = array_values(array_filter(
            $requests,
            static fn(array $r): bool => $r['eligibleAt'] <= $now
        ));
        if (!$eligible) {
            return [];
        }
        $ready = $force;
        foreach ($eligible as $request) {
            if ($request['scheduled'] || $request['eligibleAt'] + $window <= $now) {
                $ready = true;
                break;
            }
        }
        return $ready ? array_column($eligible, 'id') : [];
    }
}
