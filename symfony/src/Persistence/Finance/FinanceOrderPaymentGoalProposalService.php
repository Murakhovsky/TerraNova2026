<?php
declare(strict_types=1);

namespace App\Persistence\Finance;

use App\Persistence\Federation\FederationGoalStore;
use App\Persistence\Federation\FederationCanonicalWorkflowBridge;
use App\Persistence\Federation\FederationCapabilityBindingResolver;
use Doctrine\DBAL\Connection;
use DomainException;
use Kernel\Tenant\Model\TenantContext;
use Kernel\Tenant\Model\TenantPermissions;
use Platform\Orchestration\Goal\CapabilityJsonInputValidator;
use Platform\Orchestration\Goal\GoalSpecification;

/** Proposal only. Native Finance Action handlers remain the monetary authority. */
final readonly class FinanceOrderPaymentGoalProposalService
{
    public function __construct(
        private Connection $db,
        private FederationGoalStore $goals,
        private FederationCanonicalWorkflowBridge $workflow,
        private FederationCapabilityBindingResolver $bindings,
    ) {}

    public function propose(TenantContext $actor,string $cap,array $input,string $key):array
    {
        if (!$actor->isManager()||!$actor->allows(TenantPermissions::MANAGE)||!$actor->allows(TenantPermissions::ACCESS)
            ||!$this->workflow->newRunsEnabled($actor)||!preg_match('/^cuw-[a-f0-9]{32}$/D',$key)
            ||!in_array($cap,['finance.order.payment.register','finance.order.payment.reconcile'],true)) {
            throw new DomainException('Finance proposal unavailable.');
        }
        $contract=$this->bindings->requireExecutable($actor,$cap);
        if ($contract->kind!=='command'||$contract->sideEffectLevel!=='financial'
            ||$contract->approvalPolicy!=='required'||$contract->executionBinding!=='action:'.$cap) {
            throw new DomainException('Finance approval binding unavailable.');
        }
        (new CapabilityJsonInputValidator())->validate($contract,$input);
        $org=$actor->organizationId()->value();
        $suffix=substr(hash('sha256',json_encode([$org,$actor->userId()->value(),$cap,$key],JSON_THROW_ON_ERROR)),0,24);
        $goal='goal-'.$suffix;$plan='plan-'.$suffix;
        return $this->db->transactional(function()use($actor,$org,$goal,$plan,$cap,$input):array{
            $existing=$this->db->fetchOne('SELECT plan_json FROM cos_federation_plans WHERE organization_id=:org AND plan_id=:plan AND goal_id=:goal FOR UPDATE',
                ['org'=>$org,'plan'=>$plan,'goal'=>$goal]);
            if (is_string($existing)) {
                $steps=json_decode($existing,true,32,JSON_THROW_ON_ERROR)['steps']??[];
                if (count($steps)!==1||($steps[0]['capability_id']??null)!==$cap||($steps[0]['input']??null)!=$input)
                    throw new DomainException('Finance proposal key conflict.');
                return ['goal_id'=>$goal,'plan_id'=>$plan];
            }
            $p=$input['parameters'];
            $operation=$cap==='finance.order.payment.register'?'Register documentary':'Reconcile documentary';
            $spec=new GoalSpecification($goal,$org,$actor->userId()->value(),
                $operation.' '.$p['kind'].' '.$p['amount'].' '.$p['currency'].' for order '.$input['target_id'],
                [['id'=>FinanceOrderRunOutcomeProvider::CRITERION,'operator'=>'at_least','expected'=>1]],[$cap],1,null,null,'',[],
                ['independent_plan','independent_action'],'always');
            $this->goals->createGoal($actor,$spec);
            $this->goals->proposePlan($actor,$plan,$goal,[
                ['id'=>'finance-order-document','capability_id'=>$cap,'capability_version'=>'1.0.0','input'=>$input],
            ]);
            return ['goal_id'=>$goal,'plan_id'=>$plan];
        });
    }
}
