<?php
declare(strict_types=1);
namespace Domains\Sales\Application\Contract;

/** Read projection only: native scheduled activities assigned to the authenticated actor. */
interface SalesPersonalWorkReadPort
{
    /** @return list<array<string,mixed>> */
    public function assignedOpen(string $org,int $owner,int $limit=25): array;
}
