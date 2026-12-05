<?php
declare(strict_types=1);

namespace Domains\Finance\Domain;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/**
 * Deterministic period metric over immutable native Sales and independently
 * reconciled Finance evidence. It counts orders, never payments or revenue.
 * A physical return is conservatively excluded even before its refund arrives.
 */
final class ConfirmedSaleEvidence
{
    public static function time(mixed $raw): DateTimeImmutable
    {
        if (!is_string($raw)) throw new DomainException('Missing evidence time.');
        $utc = new DateTimeZone('UTC');
        foreach (['Y-m-d\\TH:i:s.u\\Z', 'Y-m-d\\TH:i:s\\Z', 'Y-m-d H:i:s.u', 'Y-m-d H:i:s'] as $format) {
            $value = DateTimeImmutable::createFromFormat('!'.$format, $raw, $utc);
            if ($value !== false && $value->format($format) === $raw) return $value;
        }
        throw new DomainException('Invalid UTC evidence time.');
    }

    /** @return list<string>|null Null means a verified nonqualifying order, not a missing source. */
    public static function qualify(
        string $org, string $order, array $placement, array $events, array $reconciliations,
        string $currency, int $total, DateTimeImmutable $from, DateTimeImmutable $to,
    ): ?array {
        if ($org === '' || $to <= $from || CommerceOrderMoney::id($order) !== $order
            || ($placement['organization_id'] ?? null) !== $org
            || ($placement['order_id'] ?? null) !== $order
            || ($placement['event_type'] ?? null) !== 'sales.commerce.order.placed'
            || ($placement['schema_version'] ?? null) !== '1.0.0'
            || ($placement['currency'] ?? null) !== CommerceOrderMoney::currency($currency)
            || CommerceOrderMoney::amount($placement['order_total'] ?? null, true) !== $total) {
            throw new DomainException('Commercial placement or terms do not match Finance.');
        }
        $placementId = CommerceOrderMoney::id($placement['event_id'] ?? null);
        $placed = self::time($placement['occurred_at'] ?? null);
        if ($placed < $from || $placed >= $to || $total === 0) return null;
        $status = 'placed';
        $previousAt = $placed;
        $lastSalesId = $placementId;
        $revision = 1;
        $returned = false;
        foreach ($events as $event) {
            $at = self::time($event['occurred_at'] ?? null);
            if ($at < $previousAt || ($event['organization_id'] ?? null) !== $org
                || ($event['order_id'] ?? null) !== $order
                || ($event['revision'] ?? null) !== ++$revision
                || ($event['previous_status'] ?? null) !== $status
                || !in_array($event['status'] ?? null, ['placed','confirmed','completed','cancelled'], true)
                || !in_array($event['event_type'] ?? null, ['sales.commerce.order.confirm','sales.commerce.order.allocate',
                    'sales.commerce.order.release','sales.commerce.order.fulfill','sales.commerce.order.cancel','sales.commerce.order.return'], true)) {
                throw new DomainException('Invalid contiguous Sales evidence.');
            }
            if ($at >= $to) break;
            if ($event['event_type'] === 'sales.commerce.order.return') $returned = true;
            $status = $event['status'];
            $lastSalesId = CommerceOrderMoney::id($event['event_id'] ?? null);
            $previousAt = $at;
        }
        if (!in_array($status, ['confirmed','completed'], true) || $returned) return null;

        $balance = ['captured_minor'=>0,'refunded_minor'=>0,'chargeback_minor'=>0];
        $revision = 0;
        $last = null;
        $previousAt = $placed;
        $operations = [];
        foreach ($reconciliations as $row) {
            $at = self::time($row['created_at'] ?? null);
            $receipt = CommerceOrderMoney::id($row['reconciliation_id'] ?? null);
            $op = CommerceOrderMoney::id($row['operation_id'] ?? null);
            $kind = CommerceOrderMoney::kind($row['kind'] ?? null);
            $amount = filter_var($row['amount_minor'] ?? null, FILTER_VALIDATE_INT);
            if ($at < $previousAt || $at >= $to || (int)($row['revision'] ?? 0) !== ++$revision
                || ($row['organization_id'] ?? null) !== $org || ($row['order_id'] ?? null) !== $order
                || isset($operations[$op]) || !$amount || $amount < 1 || $amount > 99999999999999
                || !is_string($row['actor_id'] ?? null) || $row['actor_id'] === ''
                || !is_string($row['registration_actor'] ?? null) || $row['registration_actor'] === ''
                || $row['actor_id'] === $row['registration_actor']
                || !is_string($row['source_account'] ?? null) || $row['source_account'] === ''
                || $row['source_account'] !== ($row['registration_account'] ?? null)) {
                throw new DomainException('Invalid independently reconciled collection journal.');
            }
            $parent = $row['parent_id'] ?? null;
            $available = 0;
            if ($kind === 'capture') {
                if ($parent !== null) throw new DomainException('Unexpected capture parent.');
            } else {
                $p = $operations[CommerceOrderMoney::id($parent)] ?? null;
                if ($p === null || $p['kind'] !== ($kind === 'chargeback_reversal' ? 'chargeback' : 'capture')
                    || $p['account'] !== $row['source_account']) throw new DomainException('Invalid reconciled parent.');
                $available = $p['available'];
                // Refunds/chargebacks consume a capture; reversal restores only the associated capture.
                $operations[$parent]['available'] -= $amount;
                if ($kind === 'chargeback_reversal') {
                    $capture = $p['parent'];
                    if (!isset($operations[$capture])) throw new DomainException('Missing chargeback capture.');
                    $operations[$capture]['available'] += $amount;
                }
            }
            $balance = CommerceOrderMoney::apply($balance, $kind, $amount, $available);
            $operations[$op] = ['kind'=>$kind,'available'=>$amount,'parent'=>$parent,'account'=>$row['source_account']];
            $last = $receipt;
            $previousAt = $at;
        }
        $net = $balance['captured_minor'] - $balance['refunded_minor'] - $balance['chargeback_minor'];
        if ($last === null || $net < $total) return null;
        return ['sales:order:'.$order, 'sales:placement:'.$placementId,
            'sales:lifecycle:'.$lastSalesId, 'finance:reconciliation:'.$last];
    }
}
