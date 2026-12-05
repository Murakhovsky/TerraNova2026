<?php
declare(strict_types=1);

namespace Domains\Marketing\Application\Contract;

/** A bounded owner read, not a Growth handoff or an execution admission. */
interface MarketingGrowthOpportunityReadPort
{
    /** @return array<string,mixed> A verified native source snapshot, or throw when unavailable. */
    public function snapshot(string $organizationId,string $candidateId): array;
}
