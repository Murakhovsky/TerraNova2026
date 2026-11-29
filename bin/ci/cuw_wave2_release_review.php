<?php
declare(strict_types=1);

/**
 * UX-09 evidence PACKET validator, not an action, credential probe or release
 * authority. In particular, a structurally valid packet is never a production
 * deployment authorization and cannot certify its own external receipts.
 */
final class CuwWave2ReleaseReview
{
    public const PIPELINES = ['CI', 'Runtime', 'Frontend', 'Documentation', 'L2 Recovery Smoke'];

    public static function assess(array $packet, string $candidateSha): array
    {
        if (preg_match('/^[0-9a-f]{40}$/D', $candidateSha) !== 1) {
            throw new InvalidArgumentException('Expected full candidate SHA.');
        }
        $problems = [];
        $check = static function (bool $accepted, string $code) use (&$problems): void {
            if (!$accepted) $problems[] = $code;
        };
        $check(($packet['schema'] ?? null) === 'cos.cuw.wave2.operator_evidence.v1'
            && ($packet['candidate_sha'] ?? null) === $candidateSha, 'exact_source_and_schema');

        $ci = $packet['pipelines'] ?? [];
        $ci = is_array($ci) ? $ci : [];
        $names = [];
        foreach ($ci as $row) {
            if (!is_array($row)) continue;
            $name = $row['name'] ?? null;
            if (!is_string($name) || isset($names[$name])) continue;
            $names[$name] = $row;
        }
        $check(count($ci) === count(self::PIPELINES)
            && array_keys($names) === self::PIPELINES, 'all_five_unique_pipelines');
        foreach (self::PIPELINES as $name) {
            $row = $names[$name] ?? [];
            $check(($row['source_sha'] ?? null) === $candidateSha
                && ($row['conclusion'] ?? null) === 'success'
                && self::secureEvidence($row['evidence_url'] ?? null), 'pipeline_'.$name);
        }

        $witness = $packet['operator_witness'] ?? [];
        $witness = is_array($witness) ? $witness : [];
        $tenant = $witness['tenant'] ?? null;
        $operator = $witness['operator'] ?? null;
        $reviewer = $witness['independent_reviewer'] ?? null;
        $check(($witness['source_sha'] ?? null) === $candidateSha
            && ($witness['environment'] ?? null) === 'staging'
            && is_string($tenant) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D', $tenant) === 1
            && is_string($operator) && trim($operator) !== ''
            && is_string($reviewer) && trim($reviewer) !== '' && $reviewer !== $operator
            && ($witness['rollback_exercised'] ?? null) === true
            && ($witness['feature_flag_default_off'] ?? null) === true
            && ($witness['worker_admission_observed'] ?? null) === true
            && self::secureEvidence($witness['evidence_url'] ?? null), 'independent_staging_witness_and_rollback');

        $ac = $packet['acceptance'] ?? [];
        $ac = is_array($ac) ? $ac : [];
        $ids = [];
        foreach ($ac as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null)) continue;
            if (isset($ids[$row['id']])) {
                $problems[] = 'duplicate_'.$row['id'];
                continue;
            }
            $ids[$row['id']] = $row;
        }
        $required = array_map(static fn (int $i): string => sprintf('AC-%02d', $i), range(1, 18));
        $check(count($ac) === 18 && count($ids) === 18
            && array_keys($ids) === $required, 'ac_01_18_full_ordered_set');
        foreach ($required as $id) {
            $row = $ids[$id] ?? [];
            $check(($row['result'] ?? null) === 'PASS'
                && ($row['source_sha'] ?? null) === $candidateSha
                && ($row['tenant'] ?? null) === $tenant
                && ($row['environment'] ?? null) === 'staging'
                && ($row['independent_reviewer'] ?? null) === $reviewer
                && in_array($row['evidence_type'] ?? null,
                    ['NATIVE_READBACK', 'BROWSER_E2E', 'HUMAN_OBSERVATION', 'PROVIDER_RECEIPT'], true)
                && self::secureEvidence($row['evidence_url'] ?? null), $id.'_independent_evidence');
        }

        $pilot = $packet['commercial_pilot'] ?? [];
        $pilot = is_array($pilot) ? $pilot : [];
        $check(($pilot['source_sha'] ?? null) === $candidateSha
            && ($pilot['tenant'] ?? null) === $tenant
            && ($pilot['result'] ?? null) === 'INDEPENDENT_READBACK_PASS'
            && ($pilot['shopify_native_readback'] ?? null) === true
            && ($pilot['finance_spend_reconciled'] ?? null) === true
            && ($pilot['business_goal_evaluated'] ?? null) === true
            && ($pilot['unknown_external_outcome'] ?? null) === false
            && self::secureEvidence($pilot['evidence_url'] ?? null), 'r6_native_business_outcome');
        if (($pilot['meta_in_scope'] ?? null) === true) {
            $check(($pilot['meta_approved_test_write'] ?? null) === true
                && ($pilot['meta_independent_receipt'] ?? null) === true
                && ($pilot['meta_sandbox_only'] ?? null) === true, 'meta_operator_gate');
        } else {
            $check(($pilot['meta_in_scope'] ?? null) === false
                && ($pilot['meta_status'] ?? null) === 'EXCLUDED_BLOCKED'
                && ($pilot['meta_approved_test_write'] ?? null) !== true,
                'meta_out_of_scope_must_remain_blocked');
        }

        return [
            'schema' => 'cos.cuw.wave2.review_result.v1',
            'candidate_sha' => $candidateSha,
            'status' => $problems === [] ? 'EVIDENCE_PACKET_READY_FOR_MANUAL_REVIEW' : 'BLOCKED',
            'reasons' => array_values(array_unique($problems)),
            'release_authorized' => false,
            'external_writes_authorized' => false,
            'review_needed' => true,
        ];
    }

    private static function secureEvidence(mixed $url): bool
    {
        if (!is_string($url) || strlen($url) > 2048) return false;
        $parts = parse_url($url);
        return is_array($parts) && ($parts['scheme'] ?? null) === 'https'
            && isset($parts['host']) && $parts['host'] !== ''
            && !isset($parts['user']) && !isset($parts['pass']);
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $sha = $argv[1] ?? '';
        $file = $argv[2] ?? '';
        $packet = $file !== '' ? json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) : [];
        if (!is_array($packet)) throw new InvalidArgumentException('Expected evidence packet object.');
        $review = CuwWave2ReleaseReview::assess($packet, $sha);
        echo json_encode($review, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        if (in_array('--strict', $argv, true) && $review['status'] === 'BLOCKED') exit(2);
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage()."\n");
        exit(2);
    }
}
