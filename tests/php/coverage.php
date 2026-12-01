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

// Code coverage of a test file: loaded first by bootstrap.php and unit.php. With the directory
// MENUMANAGER_COVERAGE_DIR set (tests/run.sh does it) and PHP started with
// "-d xdebug.mode=coverage", Xdebug records which lines and branches of the plugin run; at the
// end of the test the data is written to <dir>/<test>-<process id>.json.
// tests/php/coverage-report.php merges the files of all tests into the report.

(static function (): void {
    $dir = getenv('MENUMANAGER_COVERAGE_DIR');
    if (!is_string($dir) || $dir === '') {
        return;
    }
    if (!function_exists('xdebug_start_code_coverage') || !in_array('coverage', explode(',', (string) ini_get('xdebug.mode')), true)) {
        fwrite(STDERR, "coverage asked for, but Xdebug is not in mode \"coverage\" (php -d xdebug.mode=coverage)\n");
        exit(1);
    }
    // The coverage data of long runs needs more than the usual 256 MB when it is collected
    ini_set('memory_limit', '1G');
    $plugin = dirname(__DIR__, 2);
    // Only the code of the plugin is recorded (much faster than all of GLPI)
    xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [$plugin . '/src/', $plugin . '/hook.php', $plugin . '/setup.php']);
    $test = basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? 'test'), '.php');
    // UNUSED: also the lines that did not run; DEAD_CODE: lines that can never run are marked
    // (not counted); BRANCH_CHECK: the branches of every function and which of them ran – not for
    // the fuzz tests: with branch checks Xdebug also follows every path through a function, which
    // with thousands of random inputs made each call slower than the one before (a full run of
    // FuzzUnitTest took more than 40 minutes instead of about 20 seconds); their lines are still
    // recorded, the branches come from the other tests
    $flags = XDEBUG_CC_UNUSED | XDEBUG_CC_DEAD_CODE | (str_starts_with($test, 'Fuzz') ? 0 : XDEBUG_CC_BRANCH_CHECK);
    xdebug_start_code_coverage($flags);

    // Written by a shutdown function registered from a shutdown function: it runs after the others,
    // so the cleanup of the test (which also runs plugin code) is part of the data
    register_shutdown_function(static function () use ($dir, $test): void {
        register_shutdown_function(static function () use ($dir, $test): void {
            $data = xdebug_get_code_coverage();
            xdebug_stop_code_coverage();
            foreach ($data as $file => $info) {
                // Without branch checks Xdebug gives the lines only (line => state): in the form of
                // the other tests, which coverage-report.php reads
                if (!isset($info['lines'])) {
                    $data[$file] = $info = ['lines' => $info];
                }
                // The paths through a function are not used and can be huge
                foreach ($info['functions'] ?? [] as $name => $function) {
                    unset($data[$file]['functions'][$name]['paths']);
                }
            }
            @mkdir($dir, 0o775, true);
            file_put_contents("$dir/$test-" . getmypid() . '.json', json_encode($data));
        });
    });
})();
