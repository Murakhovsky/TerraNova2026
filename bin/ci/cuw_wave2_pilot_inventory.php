<?php
declare(strict_types=1);

/**
 * CUW UX-08/09 evidence inventory. Deliberately NOT an approval, live
 * connectivity probe, readiness promotion, tenant mutation or release gate.
 * Reads current Domain manifests and checked-in adapters only.
 */
final class CuwWave2PilotInventory
{
    public const R6 = [
        'shopify_catalog' => [
            'domain' => 'product_management',
            'capability' => null,
            'code' => 'app/Domains/ProductManagement/Infrastructure/Shopify/ShopifyCatalogPullService.php',
            'test' => 'tests/integration/product_management_shopify_mock_mysql.php',
            'boundary' => 'READ_ONLY',
            'gate' => 'Isolated Shopify credentials, tenant ownership, live native product readback',
        ],
        'shopify_orders' => [
            'domain' => 'sales',
            'capability' => 'sales.order.source.page.read',
            'code' => 'app/Domains/ProductManagement/Infrastructure/Shopify/ShopifyCommerceOrderSource.php',
            'test' => 'tests/integration/sales_workspace_summary_mysql.php',
            'boundary' => 'READ_ONLY',
            'gate' => 'Native provider order readback, source freshness and tenant match',
        ],
        'growth_opportunity' => [
            'domain' => 'growth',
            'capability' => 'growth.market.opportunity_detection',
            'code' => 'app/Domains/Growth/module.php',
            'test' => 'tests/architecture/cos_canonical_capability_library_contract.php',
            'boundary' => 'CODE_ONLY',
            'gate' => 'Real evidence linking merchant source to one opportunity',
        ],
        'marketing_campaign' => [
            'domain' => 'marketing',
            'capability' => 'marketing.campaign.search',
            'code' => 'app/Domains/Marketing/module.php',
            'test' => 'tests/integration/marketing_m2_planning_mysql.php',
            'boundary' => 'READ_ONLY',
            'gate' => 'Tenant-owned Marketing campaign, native readback and source freshness',
        ],
        'hermes_proposal' => [
            'domain' => 'marketing',
            'capability' => 'marketing.analyst.proposal.submit',
            'code' => 'symfony/src/Web/Experience/AI/HermesWorkspaceAdapter.php',
            'test' => 'tests/integration/marketing_analyst_approved_goal_e2e_mysql.php',
            'boundary' => 'CODE_ONLY',
            'gate' => 'Scoped live run, separate approval, token budget and independent receipt',
        ],
        'finance_budget' => [
            'domain' => 'finance',
            'capability' => 'finance.budget.reservation.reserve',
            'code' => 'app/Domains/Finance/Application/Service/FinanceBudgetControlService.php',
            'test' => 'tests/integration/finance_budget_f1_mysql.php',
            'boundary' => 'CODE_ONLY',
            'gate' => 'Owner authorization, independent approval, locked budget and exact currency',
        ],
        'meta_execution' => [
            'domain' => 'marketing',
            'capability' => 'marketing.paid.meta.campaign.activate',
            'code' => 'app/Domains/Marketing/Infrastructure/Meta/ApprovedMetaPaidLifecycle.php',
            'test' => 'tests/integration/marketing_paid_approved_goal_e2e_mysql.php',
            'boundary' => 'BLOCKED',
            'gate' => 'Verified Meta test account, authorized sandbox write, receipts and reconciliation',
        ],
        'sales_evidence' => [
            'domain' => 'sales',
            'capability' => 'sales.order.read',
            'code' => 'app/Domains/Sales/module.php',
            'test' => 'tests/integration/sales_workspace_summary_mysql.php',
            'boundary' => 'CODE_ONLY',
            'gate' => 'Native Sales outcome tied to this exact campaign and source order',
        ],
        'finance_evidence' => [
            'domain' => 'finance',
            'capability' => 'finance.ad_spend.reconciliation.status',
            'code' => 'app/Domains/Finance/module.php',
            'test' => 'tests/integration/finance_spend_observations_mysql.php',
            'boundary' => 'CODE_ONLY',
            'gate' => 'Source-spend period, currency, attribution hash and independent readback',
        ],
        'operations_receipts' => [
            'domain' => null,
            'capability' => null,
            'code' => 'symfony/src/Web/Operations/OperationsCenterController.php',
            'test' => 'tests/unit/cuw_ux05_operation_snapshot.php',
            'boundary' => 'CODE_ONLY',
            'gate' => 'Actual tenant Action/Workflow receipts, unknown-outcome and deep link',
        ],
        'verified_goal' => [
            'domain' => null,
            'capability' => null,
            'code' => 'symfony/src/Web/Federation/GoalsWorkspaceController.php',
            'test' => 'tests/unit/cuw_goal_metric_presentation.php',
            'boundary' => 'CODE_ONLY',
            'gate' => 'Independently evaluated business metric; execution completion is not success',
        ],
    ];

    public static function inspect(string $root, string $candidateSha): array
    {
        if (preg_match('/^[0-9a-f]{40}$/D', $candidateSha) !== 1) {
            throw new InvalidArgumentException('Candidate revision must be a full Git SHA.');
        }
        $manifests = [];
        $stages = [];
        $missing = [];
        foreach (self::R6 as $id => $config) {
            $domain = $config['domain'];
            $capability = $config['capability'];
            $path = $config['code'];
            $test = $config['test'];
            $declared = true;
            if ($domain !== null && $capability !== null) {
                if (!isset($manifests[$domain])) {
                    $manifestPath = $root.'/app/Domains/'.[
                        'product_management' => 'ProductManagement',
                        'marketing' => 'Marketing',
                        'growth' => 'Growth',
                        'sales' => 'Sales',
                        'finance' => 'Finance',
                    ][$domain].'/module.php';
                    // A manifest is executable PHP and may declare its own $id,
                    // $domain or $capability. Keep its variables out of this
                    // iteration; otherwise the evidence identity can be corrupt.
                    $manifest = (static function (string $file): array {
                        return require $file;
                    })($manifestPath);
                    $manifests[$domain] = $manifest['contributions']['capabilities'] ?? [];
                }
                $declared = in_array($capability, $manifests[$domain], true);
            }
            $present = is_file($root.'/'.$path) && is_file($root.'/'.$test) && $declared;
            if (!$present) $missing[] = $id;
            $stages[] = [
                'step' => $id,
                'domain' => $domain,
                'capability' => $capability,
                'contract_present' => $present,
                'source_path' => $path,
                'test_path' => $test,
                'integration_boundary' => $config['boundary'],
                'live_evidence' => 'NOT_PROVIDED',
                'operator_gate' => $config['gate'],
            ];
        }
        if (array_column($stages, 'step') !== array_keys(self::R6)) {
            throw new LogicException('R6 inventory step identities differ from source.');
        }
        $projectionPaths = [
            'symfony/src/Web/Marketing/MarketingPageController.php',
            'symfony/templates/experience/marketing/commercial_journey.html.twig',
            'tests/browser/ux00_r1_r2_r3.mjs',
        ];
        $projectionPresent = count(array_filter($projectionPaths,
            static fn (string $file): bool => is_file($root.'/'.$file))) === count($projectionPaths);
        if (!$projectionPresent) $missing[] = 'native_journey_projection';
        return [
            'schema' => 'cos.cuw.r6_static_inventory.v1',
            'candidate_sha' => $candidateSha,
            'environment' => 'SOURCE_INSPECTION_ONLY',
            'status' => $missing === [] ? 'STATIC_CONTRACTS_PRESENT_LIVE_UNVERIFIED' : 'MISSING_CODE_CONTRACTS',
            'missing_code_contracts' => $missing,
            'stages' => $stages,
            'native_journey_projection' => [
                'contract_present' => $projectionPresent,
                'source_paths' => $projectionPaths,
                'expected_runtime_artifact' => 'ux00-r1-r2-r3-evidence/r6-commercial-journey.json',
                'runtime_evidence' => 'NOT_PROVIDED',
            ],
            'ac_cases' => array_map(
                static fn (int $n): array => [
                    'id' => sprintf('AC-%02d', $n),
                    'status' => 'INDEPENDENT_ACCEPTANCE_PENDING',
                    'evidence' => null,
                ],
                range(1, 18),
            ),
            'shopify_live_verified' => false,
            'meta_mutation_authorized' => false,
            'operator_staging_witness_verified' => false,
            'rollback_verified' => false,
            'release_authorized' => false,
            'next_gate' => 'UX-08 live test-account witness; UX-09 staging #431 and independent AC-01..18',
        ];
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $revision = $argv[1] ?? '';
    try {
        $report = CuwWave2PilotInventory::inspect(dirname(__DIR__, 2), $revision);
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        if ($report['missing_code_contracts'] !== []) exit(2);
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage()."\n");
        exit(2);
    }
}
