<?php
declare(strict_types=1);

namespace Domains\Sales\Application\Support;

use Domains\Sales\Application\Contract\ClientCaseCommandRepositoryInterface;
use RuntimeException;

final class ClientCasePeople
{
    public static function findOrCreate(
        ClientCaseCommandRepositoryInterface $repository,
        string $organizationId,
        array $person,
    ): int {
        // Never collapse two different existing customers because an inquiry
        // contains one customer's email and another customer's phone.
        $emailMatch = $repository->findPerson($organizationId, $person['email'] ?? null, null);
        $phoneMatch = $repository->findPerson($organizationId, null, $person['phone'] ?? null);
        if ($emailMatch && $phoneMatch && (int)$emailMatch['id'] !== (int)$phoneMatch['id']) {
            throw new \DomainException('Contact identifiers match different customers.');
        }
        $existing = $emailMatch ?? $phoneMatch;
        if ($existing) {
            $personId = (int) $existing['id'];
            if (!$repository->refreshPerson($organizationId, $personId, [
                'full_name' => $person['full_name'],
                'phone' => $person['phone'],
                'email' => $person['email'],
                'telegram' => $person['telegram'],
            ])) {
                throw new RuntimeException('Existing person could not be refreshed.');
            }
            return $personId;
        }
        return $repository->createPerson($organizationId, $person);
    }
}
