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
 * PHPStan bootstrap: Moodle configuration plus the class autoloaders, without a database.
 *
 * Moodle's autoloader resolves plugin classes and the renamed legacy classes (context_course
 * and friends); Composer's autoloader provides PHPUnit and Behat for the test classes. CI
 * tooling only; not part of the release.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Files.RequireLogin.Missing
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
define('CLI_SCRIPT', true);
define('ABORT_AFTER_CONFIG', true);
$dirroot = getenv('MOODLE_DIRROOT');
$config = is_file($dirroot . '/../config.php') && !is_file($dirroot . '/config.php')
    ? $dirroot . '/../config.php' : $dirroot . '/config.php';
require($config);
global $CFG;
require_once($CFG->libdir . '/classes/component.php');
spl_autoload_register([\core_component::class, 'classloader']);
$root = $CFG->root ?? $CFG->dirroot;
$composer = $root . '/vendor/autoload.php';
if (is_file($composer)) {
    require_once($composer);
}
// Legacy context class names (context_course, ...) are class_alias() calls in accesslib.php.
require_once($CFG->libdir . '/accesslib.php');
// Moodle's autoloader may load core test helpers (privacy provider_testcase and others) that extend
// the non-autoloadable PHPUnit base classes, so these come first. Everything else that is not
// autoloadable (lib/behat, blocks/moodleblock.class.php, ...) is found via scanDirectories.
foreach (['base_testcase.php', 'advanced_testcase.php', 'basic_testcase.php', 'database_driver_testcase.php'] as $file) {
    if (class_exists(\PHPUnit\Framework\TestCase::class) && is_file($CFG->libdir . '/phpunit/classes/' . $file)) {
        require_once($CFG->libdir . '/phpunit/classes/' . $file);
    }
}
