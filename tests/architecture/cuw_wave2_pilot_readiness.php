<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require $root.'/bin/ci/cuw_wave2_pilot_inventory.php';
$full = str_repeat('a', 40);
$report = CuwWave2PilotInventory::inspect($root, $full);
$check = static function (bool $condition, string $reason): void {
    if (!$condition) throw new RuntimeException('UX-08/09 pilot inventory: '.$reason);
};
$check($report['candidate_sha'] === $full, 'revision not bound');
$check($report['environment'] === 'SOURCE_INSPECTION_ONLY'
    && $report['release_authorized'] === false
    && $report['meta_mutation_authorized'] === false
    && $report['shopify_live_verified'] === false, 'static probe claimed live authority');
$check(count($report['stages']) === 11 && count($report['ac_cases']) === 18, 'incomplete R6 or AC inventory');
$check(array_column($report['stages'], 'step') === array_keys(CuwWave2PilotInventory::R6),
    'manifest require polluted the expected R6 step identifiers');
$projection = $report['native_journey_projection'];
$check($projection['contract_present'] && $projection['runtime_evidence'] === 'NOT_PROVIDED'
    && $projection['expected_runtime_artifact'] === 'ux00-r1-r2-r3-evidence/r6-commercial-journey.json',
    'static projection must never certify browser runtime evidence');
$check(array_column($report['ac_cases'], 'id') === array_map(
    static fn (int $i): string => sprintf('AC-%02d', $i), range(1, 18)
), 'missing acceptance identifiers');
foreach ($report['stages'] as $stage) {
    $check($stage['contract_present'] && $stage['live_evidence'] === 'NOT_PROVIDED',
        'missing source contract or unearned live receipt: '.$stage['step']);
}
$meta = array_values(array_filter($report['stages'],
    static fn (array $step): bool => $step['step'] === 'meta_execution'));
$check(count($meta) === 1 && $meta[0]['integration_boundary'] === 'BLOCKED', 'Meta must fail closed');
try { CuwWave2PilotInventory::inspect($root, 'truncated'); $check(false, 'short SHA accepted'); }
catch (InvalidArgumentException) {}
$check($report['status'] === 'STATIC_CONTRACTS_PRESENT_LIVE_UNVERIFIED',
    'static source consistency is missing');
echo "CUW UX-08/09 exact-SHA capability source inventory and honest blocked release PASS.\n";
