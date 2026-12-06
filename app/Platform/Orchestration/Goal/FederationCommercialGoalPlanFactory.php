<?php
declare(strict_types=1);

namespace Platform\Orchestration\Goal;

use DomainException;

/** Bounded human proposal, with independently selected native targets.
 * No automatic discovery-to-customer association, provider launch or money mutation.
 */
final class FederationCommercialGoalPlanFactory
{
    /** @return array{plan_id:string,steps:list<array<string,mixed>>} */
    public function build(GoalSpecification $goal, ?array $discovery, ?array $task): array
    {
        if (!FederationCommercialGoalProfile::supports($goal) || ($discovery===null && $task===null)) {
            throw new DomainException('Choose at least one operation for a commercial Goal.');
        }
        $steps=[];
        if ($discovery!==null) {
            $id=$discovery['universe_id']??null;
            $limit=$discovery['limit']??null;
            if (!in_array(FederationCommercialGoalProfile::DISCOVERY,$goal->allowedCapabilities,true)
                || !ctype_digit($goal->ownerId) || (int)$goal->ownerId<1
                || !is_string($id) || $id==='' || mb_strlen($id)>80
                || !is_int($limit) || $limit<1 || $limit>200) {
                throw new DomainException('Commercial discovery universe or limit is invalid.');
            }
            $steps[]=['id'=>'discovery','depends_on'=>[],
                'capability_id'=>FederationCommercialGoalProfile::DISCOVERY,'capability_version'=>'1.0.0',
                'input'=>['target_type'=>'growth_market_universe','target_id'=>$id,'parameters'=>['limit'=>$limit]]];
        }
        if ($task!==null) {
            $id=$task['deal_id']??null;$title=$task['title']??null;$minutes=$task['due_in_minutes']??null;
            if (!in_array(FederationCommercialGoalProfile::SALES_TASK,$goal->allowedCapabilities,true)
                || !is_string($id) || !preg_match('/^[1-9][0-9]{0,18}$/D',$id)
                || !is_string($title) || trim($title)==='' || mb_strlen($title)>220
                || !is_int($minutes) || $minutes<1 || $minutes>43200) {
                throw new DomainException('Commercial task target or deadline is invalid.');
            }
            $steps[]=['id'=>'task-1','depends_on'=>$discovery!==null?['discovery']:[],
                'capability_id'=>FederationCommercialGoalProfile::SALES_TASK,'capability_version'=>'1.0.0',
                'input'=>['target_type'=>'deal','target_id'=>$id,
                    'parameters'=>['title'=>trim($title),'due_in_minutes'=>$minutes]]];
        }
        return ['plan_id'=>'plan-'.substr(hash('sha256',json_encode([
            'commercial-goal-plan-v1',$goal->organizationId,$goal->goalId,$goal->version,$steps,
        ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),0,24),'steps'=>$steps];
    }
}
