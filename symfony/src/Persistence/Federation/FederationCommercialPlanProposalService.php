<?php
declare(strict_types=1);

namespace App\Persistence\Federation;

use App\Application\Sales\Query\GetSalesDealsCollectionQuery;
use Doctrine\DBAL\Connection;
use DomainException;
use Domains\Growth\Application\Contract\GrowthMarketDiscoveryBoundary;
use Kernel\Application\Bus\QueryBusInterface;
use Kernel\Tenant\Model\TenantContext;
use Kernel\Tenant\Model\TenantPermissions;
use Platform\Orchestration\Goal\FederationCommercialGoalPlanFactory;
use Platform\Orchestration\Goal\FederationCommercialGoalProfile;

/** One immutable canonical Plan on a saved Goal, with an ordinary independent approval gate. */
final readonly class FederationCommercialPlanProposalService
{
    public function __construct(
        private Connection $db,
        private FederationGoalStore $goals,
        private FederationCapabilityBindingResolver $bindings,
        private GrowthMarketDiscoveryBoundary $growth,
        private QueryBusInterface $queries,
        private FederationCommercialGoalPlanFactory $factory,
    ) {}

    public function propose(TenantContext $actor,string $goalId,?array $discovery,?array $task,?int $expectedGoalVersion=null):array
    {
        if (!$actor->isManager() || !$actor->allows(TenantPermissions::MANAGE)
            || !preg_match('/^[a-z0-9][a-z0-9_:-]{0,63}$/D',$goalId)) {
            throw new DomainException('Manager authorization required for commercial Goal.');
        }
        $org=$actor->organizationId()->value();
        return $this->db->transactional(function()use($actor,$org,$goalId,$discovery,$task,$expectedGoalVersion):array {
            $locked=$this->db->fetchOne('SELECT owner_id FROM cos_federation_goals
                WHERE organization_id=:org AND BINARY organization_id=BINARY :exact_org AND goal_id=:goal FOR UPDATE',['org'=>$org,'exact_org'=>$org,'goal'=>$goalId]);
            if ($locked===false || (string)$locked!==$actor->userId()->value()) throw new DomainException('Goal owner required.');
            $goal=$this->goals->specification($actor,$goalId);
            if ($goal===null || $goal->organizationId!==$org || $goal->ownerId!==$actor->userId()->value()) throw new DomainException('Goal not found.');
            if ($expectedGoalVersion!==null && $goal->version!==$expectedGoalVersion) throw new DomainException('Stale commercial Goal version.');
            $plan=$this->factory->build($goal,$discovery,$task);
            if ($discovery!==null) {
                $this->bindings->requireExecutable($actor,FederationCommercialGoalProfile::DISCOVERY);
                $universe=$this->growth->universeBrief($org,$discovery['universe_id'])['universe']??null;
                if (!is_array($universe) || ($universe['organization_id']??null)!==$org
                    || ($universe['universe_id']??null)!==$discovery['universe_id']
                    || ($universe['target_domain']??null)!=='sales' || !(bool)($universe['enabled']??false)) {
                    throw new DomainException('Enabled tenant Sales Growth universe required.');
                }
            }
            if ($task!==null) {
                $this->bindings->requireExecutable($actor,FederationCommercialGoalProfile::SALES_TASK);
                $source=$this->queries->ask(new GetSalesDealsCollectionQuery($actor->organizationId(),'',[],1,200));
                $valid=false;
                foreach ($source['items']??[] as $row) {
                    if ((string)($row['id']??'')===$task['deal_id'] && (string)($row['title']??'')!=='') {$valid=true;break;}
                }
                if (!$valid) throw new DomainException('Task deal unavailable in tenant.');
            }
            $existing=$this->db->fetchAssociative('SELECT state FROM cos_federation_plans
                WHERE organization_id=:org AND goal_id=:goal AND plan_id=:plan',
                ['org'=>$org,'goal'=>$goalId,'plan'=>$plan['plan_id']]);
            if ($existing) return ['plan_id'=>$plan['plan_id'],'state'=>$existing['state'],'operations'=>count($plan['steps'])];
            $version=1+(int)$this->db->fetchOne('SELECT COALESCE(MAX(plan_version),0) FROM cos_federation_plans
                WHERE organization_id=:org AND goal_id=:goal',['org'=>$org,'goal'=>$goalId]);
            $this->goals->proposePlan($actor,$plan['plan_id'],$goalId,$plan['steps'],$version);
            return ['plan_id'=>$plan['plan_id'],'state'=>'proposed','operations'=>count($plan['steps'])];
        });
    }
}
