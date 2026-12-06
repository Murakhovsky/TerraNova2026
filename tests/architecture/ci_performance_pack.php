<?php
declare(strict_types=1);

/**
 * Static safety checks for the P0 CI Performance Pack.
 * A faster pipeline may not erase a required acceptance or deploy gate.
 */
$root = dirname(__DIR__, 2);
$workflow = (string) file_get_contents($root.'/.github/workflows/runtime.yml');
$timing = (string) file_get_contents($root.'/bin/ci/step_timings.py');

$required = [
    'workflow_dispatch:',
    '  federation-mysql:',
    'name: Federation MySQL',
    'image: mysql:8.4',
    'php symfony/bin/console cos:schema:migrate',
    'php symfony/bin/console doctrine:migrations:migrate',
    'php tests/integration/federation_canonical_goal_e2e_mysql.php',
    'php tests/integration/federation_historical_cutover_mysql.php',
    'php tests/integration/federation_non_action_goal_mysql.php',
    '  capital-markets-unit:',
    'name: Capital Markets Pack',
    'php tests/integration/capital_markets_capital_risk_manager_acceptance.php',
    'php tests/integration/capital_markets_decision_workspace_manager_acceptance.php',
    'name: runtime',
    'docker/setup-buildx-action@v3',
    'docker/build-push-action@v6',
    'cache-from: type=gha,scope=cos-runtime-php-v1',
    'cache-to: type=gha,scope=cos-runtime-php-v1',
    'cache-from: type=gha,scope=cos-runtime-nginx-v1',
    'cache-to: type=gha,scope=cos-runtime-nginx-v1',
    'load: true',
    'tags: cos-symfony-php:local',
    'tags: cos-nginx:latest',
    'needs: [scope, ci, frontend, documentation, federation-mysql, capital-markets-unit, runtime, l2]',
    'needs: [scope, merge-gate]',
    'name: COS merge gate',
    'run: python3 bin/ci/plan.py gate',
    'run: bash bin/ci/runtime_bundle.sh unpack tmp/ci-runtime',
    'run: bash bin/ci/runtime_bundle.sh publish tmp/ci-runtime',
    'ready_for_review',
    'if: needs.scope.outputs.deploy == \'true\' && github.ref == \'refs/heads/main\' && (github.event_name == \'push\' || (github.event_name == \'workflow_dispatch\' && inputs.deploy_dev == true))',
    'CI_TIMING_JOB: Federation MySQL',
    'CI_TIMING_JOB: Capital Markets Pack',
    'CI_TIMING_JOB: runtime',
    'python3 bin/ci/step_timings.py',
    'if: always()',
];

foreach ($required as $needle) {
    if (!str_contains($workflow, $needle)) {
        throw new RuntimeException('CI performance safety contract missing: '.$needle);
    }
}

if (str_contains($workflow, 'docker compose build php nginx')
    || substr_count($workflow,'- name: Capital Markets Capital Risk and Decision Workspace acceptance')!==1
    || substr_count($workflow,'- name: Federation canonical Goal-to-Outcome MySQL E2E acceptance')!==1
    || substr_count($workflow,'php tests/integration/federation_canonical_goal_e2e_mysql.php')!==1
    || !str_contains($timing,'completed_at')
    || !str_contains($timing,'GITHUB_STEP_SUMMARY')
    || !str_contains($timing,'GITHUB_SHA')) {
    throw new RuntimeException('CI performance pack weakened a critical gate or timing evidence.');
}

$deployGate = "if: needs.scope.outputs.deploy == 'true' && github.ref == 'refs/heads/main' && (github.event_name == 'push' || (github.event_name == 'workflow_dispatch' && inputs.deploy_dev == true))";
$docsWorkflow = (string) file_get_contents($root.'/.github/workflows/docs.yml');
$docsGate = "if: github.event_name == 'workflow_dispatch' && github.ref == 'refs/heads/main' && inputs.deploy_docs == true && github.workflow == 'Documentation'";
if (substr_count($workflow, $deployGate) !== 2
    || str_contains($workflow, "if: github.event_name == 'push' && github.ref == 'refs/heads/main'")
    || !str_contains($workflow, 'deploy_dev:')
    || !str_contains($workflow, 'default: false')
    || substr_count($docsWorkflow, $docsGate) !== 1
    || str_contains($docsWorkflow, "if: github.event_name == 'push' && github.ref == 'refs/heads/main'")
    || !str_contains($docsWorkflow, 'deploy_docs:')) {
    throw new RuntimeException('Main-only auto-deployment or explicit manual dev deployment gate missing.');
}

$ci = (string) file_get_contents($root.'/.github/workflows/ci.yml');
$frontend = (string) file_get_contents($root.'/.github/workflows/frontend.yml');
if (substr_count($ci, 'run: bash bin/verify fast') !== 1
    || str_contains($workflow, 'run: bash bin/verify fast')
    || substr_count($frontend, 'npm run build') !== 1
    || str_contains($workflow, 'npm run build')
    || !str_contains($ci, 'workflow_call:')
    || !str_contains($frontend, 'workflow_call:')
    || !str_contains($docsWorkflow, 'workflow_call:')) {
    throw new RuntimeException('Duplicate automatic suite or frontend build has returned.');
}
echo "CI Performance Pack safety contracts passed (canonical gate, scope, full acceptance, measured stages).\n";
