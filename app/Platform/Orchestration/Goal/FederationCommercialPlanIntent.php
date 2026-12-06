<?php
declare(strict_types=1);

namespace Platform\Orchestration\Goal;

use DomainException;

/** Strict provider-neutral proposal envelope. It grants no execution or tenant identity. */
final class FederationCommercialPlanIntent
{
    public const KIND='federation.commercial_plan.v1';

    public static function normalize(mixed $payload): array
    {
        if (!is_array($payload) || array_is_list($payload) || count($payload)!==6
            || ($payload['kind']??null)!==self::KIND
            || !is_string($payload['goal_id']??null) || !preg_match('/^goal-[a-f0-9]{24}$/D',$payload['goal_id'])
            || !is_int($payload['goal_version']??null) || $payload['goal_version']<1
            || $payload['goal_version']>2147483647
            || !is_string($payload['rationale']??null) || trim($payload['rationale'])==='' || mb_strlen($payload['rationale'])>600
            || !array_key_exists('discovery',$payload) || !array_key_exists('task',$payload)) {
            throw new DomainException('Invalid typed commercial AI proposal.');
        }
        $d=$payload['discovery'];$t=$payload['task'];
        if ($d===null && $t===null) throw new DomainException('Commercial AI proposal has no operation.');
        if ($d!==null) {
            if (!is_array($d) || count($d)!==2 || !is_string($d['universe_id']??null)
                || trim($d['universe_id'])==='' || mb_strlen($d['universe_id'])>80
                || !is_int($d['limit']??null) || $d['limit']<1 || $d['limit']>200) {
                throw new DomainException('Invalid AI discovery proposal.');
            }
            $d=['universe_id'=>$d['universe_id'],'limit'=>$d['limit']];
        }
        if ($t!==null) {
            if (!is_array($t) || count($t)!==3 || !is_string($t['deal_id']??null)
                || !preg_match('/^[1-9][0-9]{0,18}$/D',$t['deal_id'])
                || !is_string($t['title']??null) || trim($t['title'])==='' || mb_strlen($t['title'])>220
                || !is_int($t['due_in_minutes']??null) || $t['due_in_minutes']<1 || $t['due_in_minutes']>43200) {
                throw new DomainException('Invalid AI Sales task proposal.');
            }
            $t=['deal_id'=>$t['deal_id'],'title'=>trim($t['title']),'due_in_minutes'=>$t['due_in_minutes']];
        }
        return ['kind'=>self::KIND,'goal_id'=>$payload['goal_id'],'goal_version'=>$payload['goal_version'],
            'rationale'=>trim($payload['rationale']),'discovery'=>$d,'task'=>$t];
    }
}
