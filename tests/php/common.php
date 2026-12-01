<?php

/**
 * Menu Manager – rename, hide, move and add entries of the GLPI main menu.
 *
 * @link      https://developer-labs.com/en/glpi-development/
 * @copyright Developer Labs LLC
 * @license   GPL-3.0-or-later – see LICENSE
 * @version   0.9.0
 * @created   2026-10-23
 */

// Helpers shared by all tests: checks are counted, finish() prints the result and sets the
// exit code (0 = all passed).

$GLOBALS['mm_fail']     = 0;
$GLOBALS['mm_finished'] = false;
$GLOBALS['mm_cleanup']  = [];

// Safety net: if a test dies before finish(), the cleanup still runs.
register_shutdown_function(static function (): void {
    if ($GLOBALS['mm_finished']) {
        return;
    }
    echo "  (test ended unexpectedly – cleaning up)\n";
    run_cleanup();
    echo "FAILURES: " . max(1, $GLOBALS['mm_fail']) . "\n";
});

function check(string $label, bool $cond, string $extra = ''): void
{
    echo ($cond ? '  OK   ' : '  FAIL ') . $label . ($extra !== '' ? "  -> $extra" : '') . "\n";
    if (!$cond) {
        $GLOBALS['mm_fail']++;
    }
}

function section(string $title): void
{
    echo "== $title\n";
}

/**
 * Registers a function that undoes a change of the test (run in reverse order by finish()).
 */
function on_cleanup(callable $callback): void
{
    $GLOBALS['mm_cleanup'][] = $callback;
}

function run_cleanup(): void
{
    // Every step runs, also if an earlier one fails: the last ones restore the stored state
    foreach (array_reverse($GLOBALS['mm_cleanup']) as $callback) {
        try {
            $callback();
        } catch (Throwable $error) {
            $GLOBALS['mm_fail']++;
            echo '  CLEANUP ERROR ' . $error->getMessage() . "\n";
        }
    }
    $GLOBALS['mm_cleanup'] = [];
}

function finish(): never
{
    run_cleanup();
    $GLOBALS['mm_finished'] = true;
    echo "FAILURES: {$GLOBALS['mm_fail']}\n";
    exit($GLOBALS['mm_fail'] > 0 ? 1 : 0);
}

/**
 * Keys of an array as a comma separated string, for readable comparisons.
 *
 * @param array<mixed> $array
 */
function keys(array $array): string
{
    return implode(',', array_map('strval', array_keys($array)));
}
