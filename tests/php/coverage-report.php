<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-28
 */

// Report of the code coverage: merges the data of all test files (see coverage.php) in the
// directory argv[1] and prints, per file of the plugin, how many of its lines and branches ran in
// at least one test. The lines that never ran are written to <dir>/uncovered.txt (line ranges per
// file), the place to look for missing tests. Exit code 1 only if there is no data at all.
//
// Usage: php tests/php/coverage-report.php <dir> [--details]  (--details: uncovered lines also here)

$dir = $argv[1] ?? '';
$details = in_array('--details', $argv, true);
$plugin = dirname(__DIR__, 2);
$files = glob(rtrim($dir, '/') . '/*.json') ?: [];
if ($files === []) {
    fwrite(STDERR, "no coverage data in \"$dir\"\n");
    exit(1);
}

// Merged per file of the plugin: line => true (ran) / false (did not run); branches by function
// and branch number => ran. Lines Xdebug marks as dead code (-2) are not counted.
$lines = [];
$branches = [];
foreach ($files as $file) {
    $data = json_decode((string) file_get_contents($file), true);
    foreach (is_array($data) ? $data : [] as $path => $info) {
        $name = substr($path, strlen($plugin) + 1);
        foreach ($info['lines'] ?? [] as $line => $state) {
            if ($state !== -2) {
                $lines[$name][(int) $line] = ($lines[$name][(int) $line] ?? false) || $state === 1;
            }
        }
        foreach ($info['functions'] ?? [] as $function => $function_info) {
            foreach ($function_info['branches'] ?? [] as $number => $branch) {
                $key = $function . '#' . $number;
                $branches[$name][$key] = ($branches[$name][$key] ?? false) || ($branch['hit'] ?? 0) === 1;
            }
        }
    }
}

// Files of the plugin no test loaded at all
$all = array_map(static fn(string $path): string => substr($path, strlen($plugin) + 1), array_merge(
    glob($plugin . '/src/*.php') ?: [],
    glob($plugin . '/src/*/*.php') ?: [],
    [$plugin . '/hook.php', $plugin . '/setup.php'],
));
sort($all);

/**
 * "12–15, 20, 31–33": numbers as ranges of consecutive ones.
 *
 * @param list<int> $numbers sorted
 */
function ranges(array $numbers): string
{
    $parts = [];
    $start = $previous = null;
    foreach ([...$numbers, null] as $number) {
        if ($number !== null && $previous !== null && $number === $previous + 1) {
            $previous = $number;
            continue;
        }
        if ($start !== null) {
            $parts[] = $start === $previous ? (string) $start : "{$start}–{$previous}";
        }
        $start = $previous = $number;
    }

    return implode(', ', $parts);
}

$percent = static fn(int $part, int $whole): string => $whole > 0 ? sprintf('%5.1f %%', 100 * $part / $whole) : '    – ';
$total = ['lines' => 0, 'lines_run' => 0, 'branches' => 0, 'branches_run' => 0];
$uncovered = [];
$rows = [];
foreach ($all as $name) {
    if (!isset($lines[$name])) {
        $rows[] = sprintf('  %-46s  never loaded by a test', $name);
        $uncovered[] = "$name: never loaded by a test";
        continue;
    }
    $run = count(array_filter($lines[$name]));
    $branches_run = count(array_filter($branches[$name] ?? []));
    $branch_count = count($branches[$name] ?? []);
    $total['lines'] += count($lines[$name]);
    $total['lines_run'] += $run;
    $total['branches'] += $branch_count;
    $total['branches_run'] += $branches_run;
    $rows[] = sprintf(
        '  %-46s  lines %s (%4d/%4d)   branches %s (%4d/%4d)',
        $name,
        $percent($run, count($lines[$name])),
        $run,
        count($lines[$name]),
        $percent($branches_run, $branch_count),
        $branches_run,
        $branch_count,
    );
    $not_run = array_keys(array_filter($lines[$name], static fn(bool $ran): bool => !$ran));
    sort($not_run);
    if ($not_run !== []) {
        $uncovered[] = "$name: " . ranges($not_run);
    }
}

echo "== Code coverage (" . count($files) . " test runs)\n" . implode("\n", $rows) . "\n";
printf(
    "  %-46s  lines %s (%4d/%4d)   branches %s (%4d/%4d)\n",
    'TOTAL',
    $percent($total['lines_run'], $total['lines']),
    $total['lines_run'],
    $total['lines'],
    $percent($total['branches_run'], $total['branches']),
    $total['branches_run'],
    $total['branches'],
);
file_put_contents(rtrim($dir, '/') . '/uncovered.txt', "Lines of the plugin no test ran:\n" . implode("\n", $uncovered) . "\n");
echo '  lines no test ran: ' . rtrim($dir, '/') . "/uncovered.txt\n";
if ($details) {
    echo implode("\n", $uncovered) . "\n";
}
