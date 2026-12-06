<?php
declare(strict_types=1);

namespace App\Infrastructure\Automation;

use DomainException;
use Kernel\Action\Action;
use Kernel\Approval\Approval;
use PDO;

/**
 * Federation's independent Plan Approval gate, before ApprovalService
 * records a decision. This is deliberately NOT a Domain Action handler.
 * Other action families keep their existing authority policies.
 */
final readonly class FederationPlanApprovalAuthority implements \Kernel\Approval\Contract\ApprovalAuthorityInterface
{
    public function __construct(private PDO $connection) {}

    public function assertCanDecide(
        string $organizationId,
        string $userId,
        Approval $approval,
        Action $action,
    ): void {
        // Canonical Workflow Actions carry a reserved wf: idempotency key.
        // Apply the same independent human gate before a decision is persisted,
        // not only later at worker admission. Product-specific gates stay intact.
        if (!str_starts_with($action->idempotencyKey ?? '', 'wf:')
            && $action->type !== 'cos.federation.plan.approval'
            && !in_array($action->type, \Domains\ProductManagement\Automation\Action\ProductGovernedOperationHandler::types(),true)
            && !in_array($action->type,['product_management.stock.count.apply','product_management.stock.count.session.apply','product_management.import.apply','product_management.shopify.import.apply','product_management.shopify.draft.writeback','product_management.shopify.channel.publish'],true)) return;

        if ($action->sourceType !== 'USER'
            || $action->sourceId === $userId
            || !ctype_digit($userId)
            || (int) $userId <= 0
            || $approval->approverType !== 'ROLE'
            || $approval->approverId !== 'manager'
        ) {
            throw new DomainException('Approved Plan, Workflow or Product Action requires an independent tenant manager.');
        }

        $query = $this->connection->prepare(
            "SELECT 1 FROM cos_organization_memberships m
             INNER JOIN tn_users u ON u.id=m.user_id
             WHERE m.organization_id=:org AND m.user_id=:user
               AND m.status='ACTIVE' AND m.role IN ('admin','manager')
               AND u.status='active'
             LIMIT 1"
        );
        $query->execute(['org'=>$organizationId,'user'=>(int) $userId]);
        if ($query->fetchColumn() === false) {
            throw new DomainException('Approver must be an active manager in this tenant.');
        }
    }
}
