<?php
declare(strict_types=1);

namespace Platform\Orchestration\Goal;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/** Business-outcome profile. Neither a Sale nor a Workflow receipt is inferred from a Plan. */
final class FederationCommercialGoalProfile
{
    public const METRIC = 'finance.confirmed_sales';
    public const SALES_TASK = 'sales.create_task';
    public const DISCOVERY = 'growth.market.discovery';
    public const CAPABILITIES = [self::SALES_TASK, self::DISCOVERY];

    public static function supports(GoalSpecification $goal): bool
    {
        return count($goal->criteria) === 1
            && ($goal->criteria[0]['id'] ?? null) === self::METRIC
            && ($goal->criteria[0]['operator'] ?? null) === 'at_least'
            && is_int($goal->criteria[0]['expected'] ?? null)
            && $goal->criteria[0]['expected'] > 0;
    }

    /** New sales placed from Goal creation through the end of the promised Kyiv business day.
     * A historical baseline uses its own period, never the Goal's target.
     * @return array{DateTimeImmutable,DateTimeImmutable}
     */
    public static function window(DateTimeImmutable $created, ?string $deadline, DateTimeImmutable $now): array
    {
        $utc = new DateTimeZone('UTC');
        $start = $created->setTimezone($utc);
        $end = $now->setTimezone($utc);
        if ($deadline !== null) {
            $day = DateTimeImmutable::createFromFormat('!Y-m-d', $deadline, new DateTimeZone('Europe/Kyiv'));
            if ($day === false || $day->format('Y-m-d') !== $deadline) {
                throw new DomainException('Invalid commercial Goal deadline.');
            }
            $cutoff = $day->modify('+1 day')->setTimezone($utc);
            if ($cutoff < $end) $end = $cutoff;
        }
        if ($start >= $end) throw new DomainException('Commercial Goal outcome window has not started.');
        return [$start, $end];
    }
}
