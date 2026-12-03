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

    // Gate 5: bounded Product UI pilot BEFORE wider Workspace / R6 / GA.
    // These are review scenarios, not a new route registry or a Domain passport.
    public const PRODUCT_READ = 'P0_NATIVE_PRODUCT_READ';
    public const PRODUCT_WRITE = 'P0_NATIVE_PRODUCT_WRITE';
    private const READ_CHECKS = [
        'staging_s0_environment', 'staging_s1_query', 'staging_s4_modes', 'staging_s5_observability',
        'shell_navigation_tabler', 'product_catalog_detail_variants_pricing', 'product_inventory_read',
        'shopify_read_or_blocked', 'tenant_role_denial', 'empty_error_recovery_ai_down',
        'mobile_keyboard_locale_theme', 'sales_property_read_regression',
    ];
    private const WRITE_CHECKS = [
        'staging_s2_human_command', 'staging_s3_bulk', 'product_csv_preview',
        'product_native_approved_command', 'product_receipt_independent_readback',
        'csrf_replay_no_duplicate_write', 'sales_property_mutation_regression',
    ];

    public static function requiredScopedChecks(string $scope): array
    {
        return match ($scope) {
            self::PRODUCT_READ => self::READ_CHECKS,
            self::PRODUCT_WRITE => array_merge(self::READ_CHECKS, self::WRITE_CHECKS),
            default => throw new InvalidArgumentException('Unknown CUW review scope.'),
        };
    }

    /** Only an explicit, independently selected scope can use the scoped schema.
     * The full UX-09 v1 contract below remains binding and unchanged.
     * A READY result is packet completeness for a bounded manual review ONLY.
     */
    public static function assessScoped(array $packet, string $candidateSha, string $scope): array
    {
        if (!self::gitSha($candidateSha)) throw new InvalidArgumentException('Expected full candidate SHA.');
        $required = self::requiredScopedChecks($scope);
        $write = $scope === self::PRODUCT_WRITE;
        $problems = [];
        $check = static function (bool $ok, string $reason) use (&$problems): void {
            if (!$ok) $problems[] = $reason;
        };
        $tree = $packet['candidate_tree_sha'] ?? null;
        $check(($packet['schema'] ?? null) === 'cos.cuw.wave2.scoped_operator_evidence.v1'
            && ($packet['scope'] ?? null) === $scope
            && ($packet['candidate_sha'] ?? null) === $candidateSha
            && self::gitSha($tree), 'exact_scope_source_and_tree');

        $pipelines = self::indexRows($packet['pipelines'] ?? null, 'name');
        $check($pipelines !== null && self::sameKeys($pipelines, self::PIPELINES), 'all_five_unique_pipelines');
        foreach (self::PIPELINES as $name) {
            $row = $pipelines[$name] ?? [];
            $check(($row['source_sha'] ?? null) === $candidateSha
                && self::gitSha($row['tested_checkout_sha'] ?? null)
                && ($row['tested_tree_sha'] ?? null) === $tree
                && ($row['conclusion'] ?? null) === 'success'
                && self::timestamp($row['performed_at'] ?? null)
                && self::secureEvidence($row['evidence_url'] ?? null), 'pipeline_'.$name);
        }

        $witness = self::object($packet['operator_witness'] ?? null);
        $tenant = $witness['tenant'] ?? null;
        $operator = $witness['operator'] ?? null;
        $reviewer = $witness['independent_reviewer'] ?? null;
        $check(($witness['source_sha'] ?? null) === $candidateSha
            && ($witness['deployed_sha'] ?? null) === $candidateSha
            && ($witness['deployed_tree_sha'] ?? null) === $tree
            && ($witness['environment'] ?? null) === 'staging'
            && is_string($tenant) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D', $tenant) === 1
            && strtolower($tenant) !== 'default'
            && self::nonBlank($operator) && self::nonBlank($reviewer)
            && strcasecmp(trim($operator), trim($reviewer)) !== 0
            && ($witness['operator_role'] ?? null) === 'manager'
            && ($witness['rollback_exercised'] ?? null) === true
            && ($witness['feature_flag_default_off'] ?? null) === true
            && ($witness['tenant_override_only'] ?? null) === true
            && self::timestamp($witness['performed_at'] ?? null)
            && self::secureEvidence($witness['evidence_url'] ?? null), 'independent_scoped_staging_witness_and_rollback');

        // Explicitly fence this packet from all external/write enablement.
        $boundary = self::object($packet['boundaries'] ?? null);
        $check(in_array($boundary['shopify'] ?? null, ['READ_ONLY', 'BLOCKED'], true)
            && ($boundary['meta'] ?? null) === 'BLOCKED'
            && ($boundary['hermes_live'] ?? null) === 'BLOCKED'
            && ($boundary['external_writes'] ?? null) === false
            && ($boundary['external_worker_admission'] ?? null) === false
            && ($boundary['native_mutations'] ?? null) === $write
            && ($boundary['native_worker'] ?? null) === ($write ? 'OBSERVED_AUTHORIZED' : 'DISABLED')
            && !array_key_exists('commercial_pilot', $packet)
            && self::timestamp($boundary['performed_at'] ?? null)
            && self::secureEvidence($boundary['evidence_url'] ?? null), 'bounded_product_only_no_external_effects');

        // The single Manual QA Matrix is authoritative; this is only a signed
        // summary of its selected scope. It must not promote Page Contracts.
        $qa = self::object($packet['qa_matrix_review'] ?? null);
        $routeCount = $qa['scope_route_count'] ?? null;
        $scores = self::object($qa['minimum_page_scores'] ?? null);
        $dimensions = ['functionality', 'ux', 'visual', 'responsive', 'accessibility', 'content'];
        $check(($qa['source_sha'] ?? null) === $candidateSha && ($qa['scope'] ?? null) === $scope
            && ($qa['tenant'] ?? null) === $tenant && ($qa['independent_reviewer'] ?? null) === $reviewer
            && is_int($routeCount) && $routeCount > 0 && ($qa['reviewed_route_count'] ?? null) === $routeCount
            && ($qa['open_p0_p1_defects'] ?? null) === 0
            && ($qa['tabler_visual_reviewed'] ?? null) === true
            && self::sameKeys($scores, $dimensions)
            && self::timestamp($qa['performed_at'] ?? null)
            && self::secureEvidence($qa['evidence_url'] ?? null), 'single_matrix_complete_scoped_human_review');
        foreach ($dimensions as $dimension) {
            $score = $scores[$dimension] ?? null;
            $check(is_int($score) && $score >= 4 && $score <= 5, 'human_quality_'.$dimension);
        }

        $scenarios = self::indexRows($packet['scenario_evidence'] ?? null, 'id');
        $check($scenarios !== null && self::sameKeys($scenarios, $required), 'all_unique_scope_scenarios');
        foreach ($required as $id) {
            $row = $scenarios[$id] ?? [];
            $check(($row['result'] ?? null) === 'PASS' && ($row['source_sha'] ?? null) === $candidateSha
                && ($row['environment'] ?? null) === 'staging' && ($row['tenant'] ?? null) === $tenant
                && ($row['independent_reviewer'] ?? null) === $reviewer
                && in_array($row['evidence_type'] ?? null, ['NATIVE_READBACK', 'BROWSER_E2E', 'HUMAN_OBSERVATION'], true)
                && self::timestamp($row['performed_at'] ?? null)
                && self::secureEvidence($row['evidence_url'] ?? null), 'scenario_'.$id);
        }
        if ($write) {
            $receipt = self::object($packet['native_readback'] ?? null);
            $check(($receipt['source_sha'] ?? null) === $candidateSha && ($receipt['tenant'] ?? null) === $tenant
                && ($receipt['independent_reviewer'] ?? null) === $reviewer
                && self::nativeProductCommand($receipt['capability_id'] ?? null)
                && self::nonBlank($receipt['authority_receipt_id'] ?? null)
                && self::nonBlank($receipt['native_record_id'] ?? null)
                && ($receipt['replay_no_duplicate'] ?? null) === true
                && self::timestamp($receipt['performed_at'] ?? null)
                && self::secureEvidence($receipt['evidence_url'] ?? null), 'independent_native_command_receipt_and_readback');
        } else {
            $check(!array_key_exists('native_readback', $packet), 'no_write_evidence_in_read_only_scope');
        }

        return [
            'schema' => 'cos.cuw.wave2.scoped_review_result.v1', 'scope' => $scope,
            'candidate_sha' => $candidateSha, 'required_scenarios' => $required,
            'status' => $problems === [] ? 'SCOPED_EVIDENCE_READY_FOR_MANUAL_REVIEW' : 'BLOCKED',
            'reasons' => array_values(array_unique($problems)),
            'release_authorized' => false, 'external_writes_authorized' => false,
            'review_needed' => true, 'full_ux09_acceptance' => 'NOT_ASSESSED',
            'domain_release_readiness' => 'NOT_ASSESSED',
        ];
    }

    private static function object(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function gitSha(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{40}$/D', $value) === 1;
    }

    private static function nonBlank(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && strlen($value) <= 256;
    }

    private static function nativeProductCommand(mixed $id): bool
    {
        if (!self::nonBlank($id) || !str_starts_with($id, 'product_management.')
            || str_starts_with($id, 'product_management.shopify.')) return false;
        // Read the existing owning manifest, not a second capability catalog.
        // A declared command is not proof of execution; the reviewer still
        // verifies the native operation receipt and lack of provider effects.
        $manifest = require dirname(__DIR__, 2).'/app/Domains/ProductManagement/module.php';
        $contributions = $manifest['contributions'] ?? [];
        if (!in_array($id, $contributions['capabilities'] ?? [], true)) return false;
        foreach ($contributions['capability_contracts'] ?? [] as $contract) {
            if (($contract['id'] ?? null) !== $id) continue;
            return ($contract['owner_domain'] ?? null) === 'product_management'
                && ($contract['kind'] ?? null) === 'command'
                && in_array($contract['execution_binding'] ?? null, ['command:'.$id, 'action:'.$id], true);
        }
        return false;
    }

    private static function timestamp(mixed $value): bool
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) return false;
        $parsed = DateTimeImmutable::createFromFormat(DATE_ATOM, $value);
        $errors = DateTimeImmutable::getLastErrors();
        return $parsed !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0));
    }

    private static function indexRows(mixed $rows, string $key): ?array
    {
        if (!is_array($rows) || !array_is_list($rows)) return null;
        $result = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !self::nonBlank($row[$key] ?? null) || isset($result[$row[$key]])) return null;
            $result[$row[$key]] = $row;
        }
        return $result;
    }

    private static function sameKeys(array $rows, array $required): bool
    {
        $keys = array_keys($rows);
        sort($keys);
        sort($required);
        return $keys === $required;
    }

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
        $file = '';
        $scope = null;
        $strict = false;
        foreach (array_slice($argv, 2) as $argument) {
            if ($argument === '--strict' && !$strict) { $strict = true; continue; }
            if (str_starts_with($argument, '--scope=') && $scope === null) {
                $scope = substr($argument, 8);
                continue;
            }
            if ($file !== '' || str_starts_with($argument, '-')) throw new InvalidArgumentException('Unexpected argument.');
            $file = $argument;
        }
        $packet = $file !== '' ? json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) : [];
        if (!is_array($packet)) throw new InvalidArgumentException('Expected evidence packet object.');
        $review = $scope === null ? CuwWave2ReleaseReview::assess($packet, $sha)
            : CuwWave2ReleaseReview::assessScoped($packet, $sha, $scope);
        echo json_encode($review, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        if ($strict && $review['status'] === 'BLOCKED') exit(2);
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage()."\n");
        exit(2);
    }
}
