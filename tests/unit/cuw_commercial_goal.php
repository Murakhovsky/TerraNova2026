<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/vendor/autoload.php';

use Domains\Finance\Domain\ConfirmedSaleEvidence;
use Platform\Orchestration\Goal\FederationCommercialGoalProfile as Profile;
use Platform\Orchestration\Goal\FederationCommercialGoalPlanFactory;
use Platform\Orchestration\Goal\GoalSpecification;

(static function():void {
    $check=static function(bool $ok,string $message):void { if (!$ok) throw new RuntimeException($message); };
    $deny=static function(callable $fn)use($check):void { try {$fn();}catch(DomainException){return;} $check(false,'Invalid commercial evidence accepted.'); };
    $org='test-organization';$order=str_repeat('a',32);$base=str_repeat('b',32);
    $placement=['organization_id'=>$org,'order_id'=>$order,'schema_version'=>'1.0.0',
        'event_type'=>'sales.commerce.order.placed','event_id'=>$base,'currency'=>'EUR','order_total'=>'100.00',
        'occurred_at'=>'2030-01-02T00:00:00Z'];
    $confirm=['organization_id'=>$org,'order_id'=>$order,'revision'=>2,'previous_status'=>'placed','status'=>'confirmed',
        'event_type'=>'sales.commerce.order.confirm','event_id'=>str_repeat('c',32),'occurred_at'=>'2030-01-02T01:00:00.000000Z'];
    $start=new DateTimeImmutable('2030-01-01T00:00:00Z');$end=new DateTimeImmutable('2030-02-01T00:00:00Z');
    $operation=static fn(int $rev,string $kind,int $amount,?string $parent=null):array=>[
        'organization_id'=>$org,'order_id'=>$order,'revision'=>$rev,
        'reconciliation_id'=>str_pad(dechex(100+$rev),32,'0',STR_PAD_LEFT),
        'operation_id'=>str_pad(dechex($rev),32,'0',STR_PAD_LEFT),
        'created_at'=>'2030-01-02 02:00:0'.$rev.'.000000','actor_id'=>'102','registration_actor'=>'101',
        'source_account'=>'bank','registration_account'=>'bank','kind'=>$kind,'amount_minor'=>(string)$amount,'parent_id'=>$parent];
    $cap1=$operation(1,'capture',4000);$cap2=$operation(2,'capture',6000);
    $observe=static fn(array $events,array $rows,?DateTimeImmutable $from=null,?DateTimeImmutable $to=null):?array=>
        ConfirmedSaleEvidence::qualify($org,$order,$placement,$events,$rows,'EUR',10000,$from??$start,$to??$end);
    $check($observe([],[$cap1,$cap2])===null,'Placed but unconfirmed order counted.');
    $check($observe([$confirm],[])===null,'Pending registration counted.');
    $check($observe([$confirm],[$cap1])===null,'Partial collection counted.');
    $proof=$observe([$confirm],[$cap1,$cap2]);
    $check($proof===['sales:order:'.$order,'sales:placement:'.$base,'sales:lifecycle:'.$confirm['event_id'],
        'finance:reconciliation:'.$cap2['reconciliation_id']],'Exact fully reconciled sale proof missing.');
    $refund=$operation(3,'refund',1000,$cap2['operation_id']);
    $check($observe([$confirm],[$cap1,$cap2,$refund])===null,'Refunded collection counted.');
    $dispute=$operation(3,'chargeback',1000,$cap2['operation_id']);
    $reverse=$operation(4,'chargeback_reversal',1000,$dispute['operation_id']);
    $check($observe([$confirm],[$cap1,$cap2,$dispute])===null,'Disputed collection counted.');
    $check($observe([$confirm],[$cap1,$cap2,$dispute,$reverse])!==null,'Independently reversed chargeback not recovered.');
    $cancel=[...$confirm,'revision'=>3,'previous_status'=>'confirmed','status'=>'cancelled',
        'event_id'=>str_repeat('d',32),'event_type'=>'sales.commerce.order.cancel','occurred_at'=>'2030-01-03T01:00:00.000000Z'];
    $return=[...$confirm,'revision'=>3,'previous_status'=>'confirmed','status'=>'confirmed',
        'event_id'=>str_repeat('e',32),'event_type'=>'sales.commerce.order.return','occurred_at'=>'2030-01-03T01:00:00.000000Z'];
    $check($observe([$confirm,$cancel],[$cap1,$cap2])===null,'Cancelled order counted.');
    $check($observe([$confirm,$return],[$cap1,$cap2])===null,'Physical return counted before refund.');
    $check($observe([$confirm,$cancel],[$cap1,$cap2],$start,new DateTimeImmutable('2030-01-03T00:00:00Z'))===$proof,
        'Later cancellation rewrote an earlier evidence period.');
    $check($observe([$confirm],[$cap1,$cap2],new DateTimeImmutable('2030-01-03T00:00:00Z'),$end)===null,'Old order counted in new cohort.');
    $deny(fn()=>$observe([$confirm],[$cap1,[...$cap2,'actor_id'=>'101']]));
    $deny(fn()=>$observe([$confirm],[$cap1,[...$cap2,'organization_id'=>'foreign']]));
    $deny(fn()=>$observe([$confirm],[$cap1,[...$cap2,'revision'=>3]]));
    $deny(fn()=>$observe([$confirm],[$cap1,[...$cap2,'operation_id'=>$cap1['operation_id']]]));
    $deny(fn()=>$observe([$confirm],[$cap1,$cap2,[...$refund,'amount_minor'=>'7000']]));
    $deny(fn()=>$observe([$confirm],[$cap1,$cap2,[...$refund,'source_account'=>'other']]));
    $deny(fn()=>ConfirmedSaleEvidence::time('2030-02-31T00:00:00Z'));

    $goal=new GoalSpecification('goal-confirmed',$org,'101','Ten confirmed sales',
        [['id'=>Profile::METRIC,'operator'=>'at_least','expected'=>10]],Profile::CAPABILITIES,1,'2030-01-31');
    [$from,$to]=Profile::window($start,$goal->deadline,new DateTimeImmutable('2030-02-02T00:00:00Z'));
    $check($from==$start&&$to==new DateTimeImmutable('2030-01-31T22:00:00Z'),'Kyiv deadline or Goal start wrong.');
    $factory=new FederationCommercialGoalPlanFactory();
    $discovery=['universe_id'=>'source-1','limit'=>3];$task=['deal_id'=>'42','title'=>'Follow up','due_in_minutes'=>60];
    $plan=$factory->build($goal,$discovery,$task);
    $check(count($plan['steps'])===2&&$plan['steps'][0]['capability_id']===Profile::DISCOVERY
        &&$plan['steps'][1]['capability_id']===Profile::SALES_TASK&&$plan['steps'][1]['depends_on']===['discovery']
        &&$plan===$factory->build($goal,$discovery,$task),'Canonical mixed plan or replay differs.');
    $check($plan['plan_id']!==$factory->build($goal,$discovery,[...$task,'title'=>'Edited'])['plan_id'],'Plan revision cannot be distinguished.');
    $check(count($factory->build($goal,null,$task)['steps'])===1,'Manual Sales fallback unavailable.');
    $deny(fn()=>$factory->build($goal,null,null));
    $deny(fn()=>$factory->build($goal,[...$discovery,'limit'=>201],$task));
    $deny(fn()=>$factory->build($goal,$discovery,[...$task,'deal_id'=>'foreign']));
    $restricted=new GoalSpecification('goal-restricted',$org,'101','Restricted',
        $goal->criteria,[Profile::SALES_TASK]);
    $deny(fn()=>$factory->build($restricted,$discovery,$task));
    $intent=['kind'=>\Platform\Orchestration\Goal\FederationCommercialPlanIntent::KIND,
        'goal_id'=>'goal-'.str_repeat('c',24),'goal_version'=>1,'rationale'=>'Follow up on available opportunities',
        'discovery'=>$discovery,'task'=>$task];
    $normalize=static fn($p)=>\Platform\Orchestration\Goal\FederationCommercialPlanIntent::normalize($p);
    $check($normalize($intent)===$normalize(array_reverse($intent,true)),'Intent canonical digest depends on JSON field order.');
    $deny(fn()=>$normalize([...$intent,'execution_authority'=>'execute']));
    $deny(fn()=>$normalize([...$intent,'goal_version'=>'1']));
    $deny(fn()=>$normalize([...$intent,'discovery'=>null,'task'=>null]));
    $deny(fn()=>$normalize([...$intent,'task'=>[...$task,'capability_id'=>'finance.order.payment.register']]));
    $deny(fn()=>$normalize([...$intent,'discovery'=>[...$discovery,'limit'=>1000]]));
    echo "CUW commercial Goal evidence, exact period, exclusions and typed cross-Domain Plan PASS.\n";
})();
