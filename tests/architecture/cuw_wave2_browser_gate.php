<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$runtime = (string) file_get_contents($root.'/.github/workflows/runtime.yml');
$runner = (string) file_get_contents($root.'/tests/browser/run_ux06_ai_workspace_fixture.sh');
$browser = (string) file_get_contents($root.'/tests/browser/ux06_ai_workspace.mjs');
$assert = static function (bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException('CUW Wave 2 AI Browser admission: '.$label);
};
foreach ([
    "UX-06 isolated AI Workspace browser acceptance",
    "UX06_E2E_FIXTURE_SAFE: '1'",
    'run: bash tests/browser/run_ux06_ai_workspace_fixture.sh',
    'name: ux06-ai-workspace-readonly-evidence',
] as $needle) $assert(str_contains($runtime, $needle), 'missing CI fixture gate: '.$needle);
$assert(str_contains($runner, 'GITHUB_ACTIONS') && str_contains($runner, 'UX06_E2E_FIXTURE_SAFE')
    && str_contains($runner, '127.0.0.1:8081') && str_contains($runner, 'ux06-other-')
    && str_contains($runner, 'COS_ORGANIZATION_ID')
    && str_contains($runner, 'org=\"${COS_ORGANIZATION_ID:-}\"')
    && str_contains($runner, "SELECT COUNT(*) FROM cos_organizations WHERE id='$"+"org' AND status='ACTIVE'"), 'unsafe tenant fixture admission');
$assert(str_contains($browser, "['GET', 'HEAD', 'OPTIONS']")
    && str_contains($browser, 'UX06_E2E_FOREIGN_CAMPAIGN_ID')
    && str_contains($browser, "Restricted fixture admitted to AI history"), 'read-only / foreign tenant negatives absent');
$assert(str_contains($runtime, 'if: always()'), 'browser evidence not retained on failure');
echo "CUW Wave 2 UX-06 disposable, read-only, tenant-negative browser gate PASS.\\n";
