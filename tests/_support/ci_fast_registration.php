<?php
declare(strict_types=1);

/** Verify source-registration through the actual single fast runner. */
function cosCiFastContains(string $test): bool
{
    static $files = null;
    $root = dirname(__DIR__, 2);
    if ($files === null) {
        $ci = file_get_contents($root.'/.github/workflows/ci.yml');
        $runtime = file_get_contents($root.'/.github/workflows/runtime.yml');
        if (!is_string($ci) || !str_contains($ci, 'run: bash bin/verify fast')
            || !is_string($runtime) || !str_contains($runtime, 'uses: ./.github/workflows/ci.yml')) {
            throw new RuntimeException('Mandatory canonical fast runner is not registered.');
        }
        $output = [];
        $status = 0;
        exec('cd '.escapeshellarg($root).' && bash bin/verify list-fast', $output, $status);
        if ($status !== 0 || count($output) === 0) {
            throw new RuntimeException('Cannot discover mandatory CI tests.');
        }
        $files = array_map('basename', $output);
    }
    return in_array($test, $files, true);
}
