<?php
declare(strict_types=1);

namespace Domains\Sales\Bootstrap;

use Domains\Sales\Application\Contract\SalesTeamAdministrationInterface;
use Kernel\Configuration\Service\ConfigurationProvisioner;
use Kernel\Module\Contract\ModuleConfigurationProvisionerInterface;

final readonly class SalesModuleConfigurationProvisioner implements ModuleConfigurationProvisionerInterface
{
    public function __construct(private ConfigurationProvisioner $configuration, private ?SalesTeamAdministrationInterface $teams = null)
    {
    }

    public function provision(string $organizationId, string $actorId): array
    {
        $result=$this->configuration->provisionDomain($organizationId,'sales',$actorId);
        // An organization created after the team migration has no DEFAULT team.
        // Provision via the existing Sales administration/revision authority.
        if ($this->teams!==null && preg_match('/^company-[a-f0-9]{24}$/D',$organizationId) &&
            ctype_digit($actorId) && $this->teams->teams($organizationId)===[]) {
            $team=$this->teams->createTeam($organizationId,['name'=>'Sales','code'=>'DEFAULT','assignment_mode'=>'MANUAL'],$actorId);
            $this->teams->setMember($organizationId,(string)$team['id'],(int)$actorId,
                ['role'=>'LEAD','status'=>'ACTIVE','assignment_enabled'=>true,'approval_enabled'=>true,'assignment_weight'=>1],$actorId);
        }
        return $result;
    }
}
