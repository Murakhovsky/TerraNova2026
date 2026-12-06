<?php
declare(strict_types=1);

namespace Domains\Sales\Infrastructure\ReadModel\MySql;

use Domains\Sales\Application\Contract\SalesWorkspaceOperationalReadModelInterface;
use Domains\Sales\Application\Contract\SalesWorkspaceReadModelInterface;
use PDO;
use PDOException;

/**
 * EPIC 2 projection adapter.
 *
 * It deliberately composes the stable Sales read model instead of widening it.
 * Sales owns the business-facing projection while Kernel still owns actions,
 * approvals, execution and audit state.
 */
final readonly class MysqlSalesWorkspaceOperationalReadModel implements SalesWorkspaceOperationalReadModelInterface
{
    public function __construct(private PDO $connection, private SalesWorkspaceReadModelInterface $base)
    {
    }

    public function dashboard(string $organizationId, ?int $ownerId = null): array
    {
        $data = $this->base->dashboard($organizationId, $ownerId);
        $data['today'] = $this->today($organizationId, $ownerId ?? 0);
        $data['at_risk'] = $this->deals($organizationId, ['owner_id' => $ownerId, 'risk' => 'high', 'open_only'=>true, 'limit' => 8]);
        $data['new_leads'] = $this->leads($organizationId, ['owner_id' => $ownerId, 'status' => 'new', 'limit' => 8]);
        return $data;
    }

    public function leads(string $organizationId, array $filters = []): array
    {
        $where = ['l.organization_id = :organization_id'];
        $params = ['organization_id' => $organizationId];
        if (($filters['status'] ?? '') !== '') {
            $where[] = 'l.status = :status';
            $params['status'] = (string) $filters['status'];
        }
        if (($filters['source'] ?? '') !== '') {
            $where[] = 'l.source_page = :source';
            $params['source'] = (string) $filters['source'];
        }
        if (($filters['q'] ?? '') !== '') {
            $value = '%' . trim((string) $filters['q']) . '%';
            $where[] = '(l.full_name LIKE :q_name OR l.email LIKE :q_email OR l.phone LIKE :q_phone)';
            $params['q_name'] = $value;
            $params['q_email'] = $value;
            $params['q_phone'] = $value;
        }
        $ownerId = (int) ($filters['owner_id'] ?? 0);
        if ($ownerId > 0) {
            $where[] = 'l.assigned_user_id = :owner_id';
            $params['owner_id'] = $ownerId;
        }
        if (!empty($filters['unassigned'])) {
            $where[] = 'l.assigned_user_id IS NULL';
        }
        $limit = $this->limit($filters['limit'] ?? 100);

        return $this->all(
            'SELECT l.id, l.full_name name, l.phone, l.email, l.message, l.manager_note, l.source_page source, l.status, '
            . 'l.assigned_user_id owner_id, u.full_name owner_name, l.created_at, l.last_contacted_at last_contact_at, '
            . 'l.next_contact_at next_action_at, l.client_case_id deal_id, TIMESTAMPDIFF(HOUR, l.created_at, NOW()) age_hours, '
            . 'CASE WHEN l.assigned_user_id IS NULL THEN "UNASSIGNED" '
            . 'WHEN l.next_contact_at IS NOT NULL AND l.next_contact_at < NOW() THEN "FOLLOW_UP_OVERDUE" '
            . 'WHEN l.status = "new" THEN "NEW_LEAD" WHEN l.last_contacted_at IS NULL THEN "NOT_CONTACTED" ELSE NULL END attention_reason, '
            . 'CASE WHEN l.next_contact_at < NOW() THEN "HIGH" WHEN l.status = "new" THEN "MEDIUM" ELSE "NORMAL" END ai_priority '
            . 'FROM tn_leads l LEFT JOIN cos_organization_memberships um ON um.user_id=l.assigned_user_id AND um.organization_id=l.organization_id LEFT JOIN tn_users u ON u.id=um.user_id '
            . 'WHERE ' . implode(' AND ', $where) . ' ORDER BY l.created_at DESC LIMIT ' . $limit,
            $params,
        );
    }

    public function lead(string $organizationId, int $leadId): ?array
    {
        return $this->base->lead($organizationId, $leadId);
    }

    public function deals(string $organizationId, array $filters = []): array
    {
        $where = ['c.organization_id = :organization_id'];
        $params = ['organization_id' => $organizationId];
        foreach (['status' => 'c.status', 'stage_id' => 'c.stage_id', 'pipeline_id' => 'c.pipeline_id', 'priority' => 'c.priority', 'source' => 'c.source'] as $key => $column) {
            if (($filters[$key] ?? '') !== '') {
                $where[] = $column . ' = :' . $key;
                $params[$key] = (string) $filters[$key];
            }
        }
        if (($filters['q'] ?? '') !== '') {
            $value = '%' . trim((string) $filters['q']) . '%';
            $where[] = '(c.title LIKE :q_title OR c.public_id LIKE :q_public OR p.full_name LIKE :q_customer OR p.phone LIKE :q_phone OR p.email LIKE :q_email)';
            $params['q_title'] = $value;
            $params['q_public'] = $value;
            $params['q_customer'] = $value;
            $params['q_phone'] = $value;
            $params['q_email'] = $value;
        }
        $ownerId = (int) ($filters['owner_id'] ?? 0);
        if ($ownerId > 0) {
            $where[] = 'c.assigned_user_id = :owner_id';
            $params['owner_id'] = $ownerId;
        }
        if(!empty($filters['open_only']))$where[]='c.status IN ("active","paused")';
        if (($filters['risk'] ?? '') === 'high') {
            $where[] = '(c.priority IN ("high", "urgent") OR c.next_contact_at < NOW() OR c.last_activity_at IS NULL OR c.last_activity_at < NOW() - INTERVAL 48 HOUR)';
        }
        if (($filters['value_min'] ?? '') !== '' && is_numeric($filters['value_min'])) {
            $where[] = 'COALESCE(c.deal_value,c.budget_max,0) >= :value_min';
            $params['value_min'] = (float) $filters['value_min'];
        }
        if (($filters['value_max'] ?? '') !== '' && is_numeric($filters['value_max'])) {
            $where[] = 'COALESCE(c.deal_value,c.budget_max,0) <= :value_max';
            $params['value_max'] = (float) $filters['value_max'];
        }

        return $this->all(
            'SELECT c.id,c.public_id,c.title,c.status,c.priority,c.source,c.pipeline_id,c.stage_id,'
            . 'COALESCE(s.code,UPPER(c.stage)) stage_code,COALESCE(s.name,c.stage) stage_name,s.sort_order stage_order,'
            . 'p.full_name customer,p.phone customer_phone,p.email customer_email,c.assigned_user_id owner_id,u.full_name owner_name,'
            . 'c.deal_value deal_value,c.currency,COALESCE(c.probability,s.probability_default,0) probability,'
            . 'CASE WHEN COALESCE(c.probability,s.probability_default) BETWEEN 0 AND 100 THEN ROUND(c.deal_value*COALESCE(c.probability,s.probability_default)/100,2) ELSE NULL END weighted_value,'
            . 'c.last_activity_at,c.next_contact_at next_action_at,c.expected_close_at,c.created_at,c.updated_at,'
            . 'CASE WHEN h.history_quality IN ("COMPLETE","PARTIAL") AND h.entered_at<=NOW() THEN h.entered_at ELSE NULL END stage_entered_at,'
            . 'CASE WHEN h.history_quality IN ("COMPLETE","PARTIAL") AND h.entered_at<=NOW() THEN TIMESTAMPDIFF(DAY,h.entered_at,NOW()) ELSE NULL END days_in_stage,'
            . 'CASE WHEN h.history_quality="COMPLETE" AND h.entered_at<=NOW() THEN 0 ELSE 1 END stage_age_estimated,'
            . 'CASE WHEN c.next_contact_at IS NOT NULL AND c.next_contact_at<NOW() THEN "FOLLOW_UP_OVERDUE" '
            . 'WHEN c.priority IN ("high","urgent") THEN "HIGH_PRIORITY" WHEN c.last_activity_at IS NULL THEN "NO_ACTIVITY" '
            . 'WHEN c.last_activity_at<NOW()-INTERVAL 48 HOUR THEN "NO_ACTIVITY_48H" WHEN c.next_contact_at IS NULL THEN "NO_NEXT_ACTION" ELSE NULL END attention_reason,'
            . 'CASE WHEN c.priority IN ("high","urgent") OR c.next_contact_at<NOW() OR c.last_activity_at<NOW()-INTERVAL 48 HOUR THEN "HIGH" ELSE "NORMAL" END risk_level,'
            . 'CASE WHEN c.next_contact_at IS NOT NULL AND c.next_contact_at<NOW() THEN "Complete overdue follow-up" '
            . 'WHEN c.next_contact_at IS NULL THEN "Set the next customer action" '
            . 'WHEN c.last_activity_at IS NULL OR c.last_activity_at<NOW()-INTERVAL 48 HOUR THEN "Re-engage the customer" '
            . 'WHEN c.priority IN ("high","urgent") THEN "Review high-priority deal" ELSE "Continue planned next action" END ai_recommendation '
            . 'FROM tn_client_cases c INNER JOIN tn_people p ON p.id=c.person_id AND p.organization_id=c.organization_id '
            . 'LEFT JOIN cos_organization_memberships um ON um.user_id=c.assigned_user_id AND um.organization_id=c.organization_id LEFT JOIN tn_users u ON u.id=um.user_id '
            . 'LEFT JOIN sales_pipeline_stages s ON s.id=c.stage_id AND s.organization_id=c.organization_id AND s.pipeline_id=c.pipeline_id '
            . 'LEFT JOIN sales_deal_stage_history h ON h.id=(SELECT h2.id FROM sales_deal_stage_history h2 WHERE CONVERT(h2.organization_id USING utf8mb4) COLLATE utf8mb4_unicode_ci=CONVERT(c.organization_id USING utf8mb4) COLLATE utf8mb4_unicode_ci AND CONVERT(h2.deal_id USING utf8mb4) COLLATE utf8mb4_unicode_ci=CONVERT(CAST(c.id AS CHAR) USING utf8mb4) COLLATE utf8mb4_unicode_ci AND CONVERT(h2.pipeline_id USING utf8mb4) COLLATE utf8mb4_unicode_ci=CONVERT(c.pipeline_id USING utf8mb4) COLLATE utf8mb4_unicode_ci AND CONVERT(h2.to_stage_id USING utf8mb4) COLLATE utf8mb4_unicode_ci=CONVERT(c.stage_id USING utf8mb4) COLLATE utf8mb4_unicode_ci AND h2.left_at IS NULL ORDER BY COALESCE(h2.entered_at,h2.projected_at) DESC,h2.id DESC LIMIT 1) '
            . 'WHERE ' . implode(' AND ', $where) . ' ORDER BY COALESCE(s.sort_order,0),c.updated_at DESC LIMIT '
            . $this->limit($filters['limit'] ?? 100)
            . ' OFFSET ' . $this->offset($filters['offset'] ?? 0),
            $params,
        );
    }

    public function deal(string $organizationId, int $dealId): ?array
    {
        $deal = $this->base->deal($organizationId, $dealId);
        if ($deal === null) return null;
        $history = $this->safeAll(
            'SELECT entered_at,history_quality FROM sales_deal_stage_history WHERE organization_id=:organization_id AND deal_id=:deal_id AND pipeline_id=:pipeline AND to_stage_id=:stage AND left_at IS NULL ORDER BY COALESCE(entered_at,projected_at) DESC,id DESC LIMIT 1',
            ['organization_id' => $organizationId, 'deal_id' => (string)$dealId, 'pipeline'=>$deal['pipeline_id'], 'stage'=>$deal['stage_id']],
        );
        $current = $history[0] ?? null;
        $enteredAt=$current['entered_at']??null;
        $entered=is_string($enteredAt)?strtotime($enteredAt):false;
        $quality=$current['history_quality']??null;
        $known=$entered!==false&&$entered<=time()&&in_array($quality,['COMPLETE','PARTIAL'],true);
        $deal['stage_entered_at']=$known?$enteredAt:null;
        $deal['stage_age_estimated']=!$known||$quality!=='COMPLETE';
        $deal['days_in_stage']=$known?(int)floor((time()-$entered)/86400):null;
        $deal['weighted_value'] = round((float) ($deal['value'] ?? 0) * (float) ($deal['probability'] ?? 0) / 100, 2);
        $deal['attention_reason'] = $this->attentionReason($deal);
        return $deal;
    }

    public function timeline(string $organizationId, int $dealId, int $limit = 100): array
    {
        return $this->base->timeline($organizationId, $dealId, $limit);
    }

    public function metrics(string $organizationId, int $days = 30): array
    {
        return $this->base->metrics($organizationId, $days);
    }

    public function pipelines(string $organizationId,?int $ownerId=null): array
    {
        $pipelines = $this->base->pipelines($organizationId);
        if(!$this->base instanceof \Domains\Sales\Application\Contract\SalesWorkspaceSummaryReadPort)throw new \LogicException('Native pipeline summary unavailable.');
        $summary=$this->base->summary($organizationId,$ownerId);
        foreach($pipelines as &$pipeline){
            foreach($pipeline['stages'] as &$stage){
                $row=null;
                foreach($summary['stages'] as $candidate)if($candidate['pipeline_id']===$pipeline['id']&&$candidate['stage_id']===$stage['id']){$row=$candidate;break;}
                $stage['deal_count']=$row['deal_count']??0;
                $stage['money_by_currency']=$row['money_by_currency']??[];
                $single=count($stage['money_by_currency'])===1?$stage['money_by_currency'][0]:null;
                $stage['pipeline_value']=$single['pipeline_value']??null;
                $stage['weighted_value']=$single['weighted_value']??null;
                $stage['avg_days_in_stage']=null; // Exact historical aging is reported by Director, not approximated from a page.
            }
            unset($stage);
        }
        unset($pipeline);
        return $pipelines;
    }

    public function today(string $organizationId, int $ownerId): array
    {
        $today = $this->base->today($organizationId, $ownerId);
        foreach ($today as &$items) {
            foreach ($items as &$item) {
                $item['attention_reason'] ??= $this->attentionReason($item);
            }
            unset($item);
        }
        unset($items);
        $today['needs_approval'] = $this->approvals($organizationId, null, $ownerId > 0 ? $ownerId : null, 20);
        return $today;
    }

    public function communications(string $organizationId, int $dealId, int $limit = 50): array
    {
        return $this->safeAll(
            'SELECT id,deal_id,person_id,channel,direction,sender,recipient,body,external_id,metadata,occurred_at '
            . 'FROM sales_communications WHERE organization_id=:organization_id AND deal_id=:deal_id '
            . 'ORDER BY occurred_at DESC LIMIT ' . $this->limit($limit),
            ['organization_id' => $organizationId, 'deal_id' => $dealId],
        );
    }

    public function approvals(string $organizationId, ?int $dealId = null, ?int $ownerId = null, int $limit = 50): array
    {
        $where = ['ap.organization_id=:organization_id', 'ap.status="PENDING"', 'a.organization_id=ap.organization_id', 'a.type LIKE "sales.%"', 'a.target_type="deal"', 'a.status="PENDING_APPROVAL"', 'c.id IS NOT NULL'];
        $params = ['organization_id' => $organizationId];
        if ($dealId !== null) {
            $where[] = 'a.target_type IN ("deal","client_case") AND a.target_id=:deal_id';
            $params['deal_id'] = (string) $dealId;
        }
        if ($ownerId !== null && $ownerId > 0) {
            $where[] = 'ap.approver_type="USER" AND ap.approver_id=:owner_id AND c.assigned_user_id=:deal_owner_id';
            $params['deal_owner_id'] = $ownerId;
            $params['owner_id'] = (string) $ownerId;
        }
        return $this->safeAll(
            'SELECT ap.id approval_id,ap.action_id,ap.approver_type,ap.approver_id,ap.reason approval_reason,'
            . 'a.type action_type,a.target_id deal_id,a.status action_status,a.risk_level,a.parameters,a.created_at,'
            . 'c.public_id,c.title,p.full_name customer FROM cos_approvals ap INNER JOIN cos_actions a ON a.id=ap.action_id '
            . 'LEFT JOIN tn_client_cases c ON c.organization_id=ap.organization_id AND c.id=CAST(a.target_id AS UNSIGNED) '
            . 'LEFT JOIN tn_people p ON p.organization_id=c.organization_id AND p.id=c.person_id '
            . 'WHERE ' . implode(' AND ', $where) . ' ORDER BY a.created_at DESC LIMIT ' . $this->limit($limit),
            $params,
        );
    }

    public function search(string $organizationId, string $query, int $limitPerType = 6,?int $ownerId=null): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2) {
            return ['query' => $query, 'items' => [], 'groups' => ['deals' => 0, 'leads' => 0, 'people' => 0]];
        }

        $limit = max(1, min($limitPerType, 12));
        $deals = $this->deals($organizationId, ['q' => $query, 'limit' => $limit,'owner_id'=>$ownerId]);
        $leads = $this->leads($organizationId, ['q' => $query, 'limit' => $limit,'owner_id'=>$ownerId]);
        $like = '%' . $query . '%';
        $people = $ownerId!==null?[]:$this->safeAll(
            'SELECT p.id,p.full_name name,p.phone,p.email,p.telegram,'
            . '(SELECT c.id FROM tn_client_cases c WHERE c.organization_id=p.organization_id AND c.person_id=p.id ORDER BY c.updated_at DESC LIMIT 1) deal_id,'
            . '(SELECT c.public_id FROM tn_client_cases c WHERE c.organization_id=p.organization_id AND c.person_id=p.id ORDER BY c.updated_at DESC LIMIT 1) deal_public_id '
            . 'FROM tn_people p WHERE p.organization_id=:organization_id '
            . 'AND (p.full_name LIKE :q_name OR p.phone LIKE :q_phone OR p.email LIKE :q_email OR p.telegram LIKE :q_telegram) '
            . 'ORDER BY p.id DESC LIMIT ' . $limit,
            ['organization_id' => $organizationId, 'q_name' => $like, 'q_phone' => $like, 'q_email' => $like, 'q_telegram' => $like],
        );

        $items = [];
        foreach ($deals as $deal) {
            $items[] = [
                'type' => 'DEAL',
                'id' => (int) $deal['id'],
                'title' => (string) ($deal['customer'] ?: $deal['title'] ?: $deal['public_id']),
                'meta' => $this->meta([$deal['public_id'] ?? null, $deal['stage_name'] ?? null, $deal['owner_name'] ?? null]),
                'href' => '/sales/deals/' . (int) $deal['id'],
            ];
        }
        foreach ($leads as $lead) {
            $items[] = [
                'type' => 'LEAD',
                'id' => (int) $lead['id'],
                'title' => (string) ($lead['name'] ?? 'Lead'),
                'meta' => $this->meta([$lead['status'] ?? null, $lead['source'] ?? null, $lead['phone'] ?? null, $lead['email'] ?? null]),
                'href' => !empty($lead['deal_id'])
                    ? '/sales/deals/' . (int) $lead['deal_id']
                    : '/sales/leads?q=' . rawurlencode((string) ($lead['phone'] ?: $lead['email'] ?: $lead['name'] ?: $lead['id'])),
            ];
        }
        foreach ($people as $person) {
            $items[] = [
                'type' => 'PERSON',
                'id' => (int) $person['id'],
                'title' => (string) ($person['name'] ?? 'Person'),
                'meta' => $this->meta([$person['phone'] ?? null, $person['email'] ?? null, $person['telegram'] ?? null, $person['deal_public_id'] ?? null]),
                'href' => !empty($person['deal_id']) ? '/sales/deals/' . (int) $person['deal_id'] : null,
            ];
        }

        return [
            'query' => $query,
            'items' => $items,
            'groups' => ['deals' => count($deals), 'leads' => count($leads), 'people' => count($people)],
        ];
    }

    public function directorAnalytics(string $organizationId, int $days = 30): array
    {
        $days = max(1, min($days, 365));
        $deals = $this->deals($organizationId, ['limit' => 250]);
        $active = array_values(array_filter($deals, static fn (array $deal): bool => in_array((string) ($deal['status'] ?? ''), ['active', 'paused'], true)));
        $managers = [];

        foreach ($deals as $deal) {
            $ownerKey = (string) ((int) ($deal['owner_id'] ?? 0));
            $managers[$ownerKey] ??= [
                'owner_id' => (int) ($deal['owner_id'] ?? 0),
                'owner_name' => $deal['owner_name'] ?: 'Unassigned',
                'deals' => 0,
                'pipeline_value' => 0.0,
                'at_risk' => 0,
                'without_next_action' => 0,
                'lead_response_minutes' => null,
                'followup_completion_rate' => null,
            ];
            $managers[$ownerKey]['deals']++;
            $managers[$ownerKey]['pipeline_value'] += (float) ($deal['deal_value'] ?? 0);
            if (($deal['risk_level'] ?? '') === 'HIGH') $managers[$ownerKey]['at_risk']++;
            if (empty($deal['next_action_at'])) $managers[$ownerKey]['without_next_action']++;
        }

        foreach ($this->safeAll(
            'SELECT assigned_user_id owner_id,ROUND(AVG(TIMESTAMPDIFF(MINUTE,created_at,last_contacted_at)),1) lead_response_minutes '
            . 'FROM tn_leads WHERE organization_id=:organization_id AND assigned_user_id IS NOT NULL AND last_contacted_at IS NOT NULL '
            . 'AND created_at>=NOW()-INTERVAL ' . $days . ' DAY GROUP BY assigned_user_id',
            ['organization_id' => $organizationId],
        ) as $row) {
            $key = (string) ((int) ($row['owner_id'] ?? 0));
            if (isset($managers[$key])) $managers[$key]['lead_response_minutes'] = (float) ($row['lead_response_minutes'] ?? 0);
        }
        foreach ($this->safeAll(
            'SELECT user_id owner_id,ROUND(100*SUM(completed_at IS NOT NULL)/NULLIF(COUNT(*),0),1) followup_completion_rate '
            . 'FROM tn_client_case_activities WHERE organization_id=:organization_id AND user_id IS NOT NULL '
            . 'AND activity_type IN ("followup","task") AND cancelled_at IS NULL AND created_at>=NOW()-INTERVAL ' . $days . ' DAY GROUP BY user_id',
            ['organization_id' => $organizationId],
        ) as $row) {
            $key = (string) ((int) ($row['owner_id'] ?? 0));
            if (isset($managers[$key])) $managers[$key]['followup_completion_rate'] = (float) ($row['followup_completion_rate'] ?? 0);
        }

        $atRisk = array_values(array_filter($active, static fn (array $deal): bool => ($deal['risk_level'] ?? '') === 'HIGH'));
        $stale = array_values(array_filter($active, static fn (array $deal): bool => (int) ($deal['days_in_stage'] ?? 0) >= 7));

        return [
            'funnel' => $this->historicalFunnel($organizationId, $days),
            'pipeline_health' => [
                'active_deals' => count($active),
                'at_risk' => count($atRisk),
                'at_risk_revenue' => array_sum(array_map(static fn (array $deal): float => (float) ($deal['deal_value'] ?? 0), $atRisk)),
                'without_next_action' => count(array_filter($active, static fn (array $deal): bool => empty($deal['next_action_at']))),
                'stale_7d' => count($stale),
                'weighted_value' => array_sum(array_map(static fn (array $deal): float => (float) ($deal['weighted_value'] ?? 0), $active)),
            ],
            'manager_performance' => array_values($managers),
            'pending_approvals' => count($this->approvals($organizationId, null, null, 250)),
            'window_days' => $days,
        ];
    }

    private function historicalFunnel(string $organizationId, int $days): array
    {
        $rows = $this->safeAll(
            'SELECT deal_id,pipeline_id,to_stage_id stage_id,entered_at FROM sales_deal_stage_history '
            . 'WHERE organization_id=:organization_id AND history_quality IN ("COMPLETE","PARTIAL") AND entered_at>=NOW()-INTERVAL ' . $days . ' DAY '
            . 'ORDER BY pipeline_id,deal_id,entered_at,id',
            ['organization_id' => $organizationId],
        );
        $legacy = $this->safeAll(
            'SELECT COUNT(*) count FROM sales_deal_stage_history WHERE organization_id=:organization_id AND history_quality="ESTIMATED"',
            ['organization_id' => $organizationId],
        );
        $visits = [];
        foreach ($rows as $row) {
            $pipelineId = (string) ($row['pipeline_id'] ?? '');
            $dealId = (string) ($row['deal_id'] ?? '');
            $stageId = (string) ($row['stage_id'] ?? '');
            $enteredAt = (string) ($row['entered_at'] ?? '');
            if ($pipelineId === '' || $dealId === '' || $stageId === '' || $enteredAt === '') continue;
            // Rows are ordered chronologically, so the first exact visit is the
            // canonical timestamp used to prove forward conversion.
            $visits[$pipelineId][$dealId][$stageId] ??= $enteredAt;
        }

        $result = [];
        foreach ($this->base->pipelines($organizationId) as $pipeline) {
            $pipelineId = (string) ($pipeline['id'] ?? '');
            $dealVisits = $visits[$pipelineId] ?? [];
            $stages = [];
            $previousStageId = null;
            $previousEntered = null;
            foreach ($pipeline['stages'] ?? [] as $stage) {
                $stageId = (string) ($stage['id'] ?? '');
                $enteredDeals = [];
                $reachedFromPrevious = [];
                foreach ($dealVisits as $dealId => $stageVisits) {
                    $currentEnteredAt = $stageVisits[$stageId] ?? null;
                    if ($currentEnteredAt !== null) $enteredDeals[$dealId] = true;
                    if ($previousStageId !== null && $currentEnteredAt !== null) {
                        $previousEnteredAt = $stageVisits[$previousStageId] ?? null;
                        if ($previousEnteredAt !== null && strtotime((string) $currentEnteredAt) >= strtotime((string) $previousEnteredAt)) {
                            $reachedFromPrevious[$dealId] = true;
                        }
                    }
                }
                $entered = count($enteredDeals);
                $conversion = $previousStageId === null || !$previousEntered
                    ? null
                    : round(100 * count($reachedFromPrevious) / $previousEntered, 1);
                $stages[] = [
                    'stage_id' => $stageId,
                    'stage_code' => (string) ($stage['code'] ?? ''),
                    'stage_name' => (string) ($stage['name'] ?? $stage['code'] ?? 'Stage'),
                    'entered' => $entered,
                    'reached_from_previous' => count($reachedFromPrevious),
                    'conversion_from_previous' => $conversion,
                ];
                $previousStageId = $stageId;
                $previousEntered = $entered;
            }
            $result[] = [
                'pipeline_id' => $pipelineId,
                'pipeline_name' => (string) ($pipeline['name'] ?? $pipeline['code'] ?? 'Pipeline'),
                'stages' => $stages,
            ];
        }

        return [
            'kind' => 'historical_stage_transitions',
            'pipelines' => $result,
            'window_days' => $days,
            'exact_entries' => count($rows),
            'backfill_excluded' => (int) ($legacy[0]['count'] ?? 0),
        ];
    }

    private function attentionReason(array $row): ?string
    {
        $next = $row['next_action_at'] ?? $row['next_contact_at'] ?? $row['due_at'] ?? null;
        if ($next && strtotime((string) $next) < time()) return 'FOLLOW_UP_OVERDUE';
        if (in_array(strtolower((string) ($row['priority'] ?? '')), ['high', 'urgent'], true)) return 'HIGH_PRIORITY';
        if (empty($row['last_activity_at']) && empty($row['last_contact_at'])) return 'NO_ACTIVITY';
        $last = $row['last_activity_at'] ?? $row['last_contact_at'] ?? null;
        if ($last && strtotime((string) $last) < time() - 172800) return 'NO_ACTIVITY_48H';
        if ($next === null && isset($row['id'])) return 'NO_NEXT_ACTION';
        return null;
    }

    /** @param list<mixed> $values */
    private function meta(array $values): string
    {
        return implode(' · ', array_values(array_filter(array_map(
            static fn (mixed $value): string => trim((string) $value),
            $values,
        ), static fn (string $value): bool => $value !== '')));
    }

    private function limit(mixed $value): int
    {
        return max(1, min((int) $value, 250));
    }

    private function offset(mixed $value): int
    {
        return max(0, min((int) $value, 1000000));
    }

    /** @return list<array<string, mixed>> */
    private function all(string $sql, array $params = []): array
    {
        $statement = $this->connection->prepare($sql);
        $statement->execute($params);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string, mixed>> */
    private function safeAll(string $sql, array $params = []): array
    {
        try {
            return $this->all($sql, $params);
        } catch (PDOException) {
            return [];
        }
    }
}
