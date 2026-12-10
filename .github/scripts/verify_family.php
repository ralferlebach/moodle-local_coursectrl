<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * CI setup check: the pinned CourseCtrl siblings are really installed and compatible.
 *
 * Usage: php verify_family.php <moodle-config.php> <family.json> [<matrix.json> <moodle-branch>]
 *
 * Runs right after "moodle-plugin-ci install", before any test. The check reads the Moodle code
 * tree (no site database is needed; PHPUnit and Behat jobs never install the main site): every
 * sibling from coursectrl-family.json must sit in its plugin directory with at least the required
 * version, its required classes must load through Moodle's autoloader and its required
 * capabilities must be declared in db/access.php; every third-party module pinned for the
 * branch must be present. Exit 0 when all holds, exit 2 otherwise: a missing dependency is a
 * setup error reported before any test runs, so it can never surface later as failing or
 * skipped tests. CI tooling only; not part of the release.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.RequireLogin.Missing
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
define('CLI_SCRIPT', true);
define('ABORT_AFTER_CONFIG', true);

[$script, $config, $familyfile] = array_slice($argv, 0, 3) + [null, null, null];
$matrixfile = $argv[3] ?? null;
$branch = $argv[4] ?? null;
if (!$config || !$familyfile) {
    fwrite(STDERR, "Usage: php verify_family.php <config.php> <family.json> [<matrix.json> <branch>]\n");
    exit(64);
}
// Moodle's setup changes the working directory, so resolve every argument first.
[$config, $familyfile] = [realpath($config), realpath($familyfile)];
$matrixfile = $matrixfile ? realpath($matrixfile) : null;
if (!$config || !$familyfile || ($argv[3] ?? null) && !$matrixfile) {
    fwrite(STDERR, "SETUP ERROR: config, family or matrix file not found\n");
    exit(2);
}
$family = json_decode(file_get_contents($familyfile), true, 512, JSON_THROW_ON_ERROR);
$matrix = $matrixfile ? json_decode(file_get_contents($matrixfile), true, 512, JSON_THROW_ON_ERROR) : [];
require($config);
// Moodle hides fatal errors on the CLI before the full setup; a crash must still say why.
register_shutdown_function(function () {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        fwrite(STDERR, "SETUP ERROR (dependency check crashed): {$error['message']}\n");
    }
});
// CONTEXT_* and CAP_* constants used by db/access.php.
require_once($CFG->libdir . '/accesslib.php');

$problems = [];
$report = [];

$check = function (string $component, int $minversion) use (&$problems, &$report): ?string {
    $dir = \core_component::get_component_directory($component);
    if (!$dir || !is_file($dir . '/version.php')) {
        $problems[] = "$component is not installed in this Moodle code tree";
        return null;
    }
    $plugin = new \stdClass();
    include($dir . '/version.php');
    $version = (int) ($plugin->version ?? 0);
    if ($version < $minversion) {
        $problems[] = "$component $version is older than the required $minversion";
        return null;
    }
    $report[] = "$component $version at $dir";
    return $dir;
};

// The plugin under test itself must be installed, too.
$check($family['component'], 0);

foreach ($family['siblings'] as $component => $pin) {
    $dir = $check($component, (int) $pin['requires']['version']);
    if ($dir === null) {
        continue;
    }
    foreach ($pin['requires']['classes'] ?? [] as $class) {
        if (!class_exists($class) && !interface_exists($class)) {
            $problems[] = "$component: class $class does not load";
        }
    }
    $capabilities = [];
    if (is_file($dir . '/db/access.php')) {
        include($dir . '/db/access.php');
    }
    foreach ($pin['requires']['capabilities'] ?? [] as $capability) {
        if (!isset($capabilities[$capability])) {
            $problems[] = "$component: capability $capability is not declared";
        }
    }
}

if ($branch) {
    foreach ($matrix['thirdparty'] ?? [] as $component => $spec) {
        if (!empty($spec['sha'][$branch])) {
            $check($component, 0);
        }
    }
}

echo implode("\n", $report) . "\n";
if ($problems) {
    fwrite(STDERR, "SETUP ERROR (dependencies):\n  " . implode("\n  ", $problems) . "\n");
    exit(2);
}
echo "Dependencies verified.\n";
exit(0);
