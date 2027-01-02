<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Core libraries are loaded by the code that needs them.
 *
 * @package    local_coursectrl
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl;

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * Moodle loads lib/filelib.php (class curl) on many pages, but not for a scheduled task that runs on its
 * own. PHPUnit always has it, so a missing require_once shows only on a site (Dates #9).
 *
 * @coversNothing
 */
final class library_loading_test extends \basic_testcase {
    /**
     * Classes and functions of core that are not autoloaded => the file to load.
     */
    private const LIBRARIES = [
        '/new \\\\?curl\s*\(/' => '/filelib.php',
        '/\bdownload_file_content\s*\(/' => '/filelib.php',
        '/\bupdate_moduleinfo\s*\(|\bget_moduleinfo_data\s*\(/' => '/course/modlib.php',
        '/\bgrade_get_grades\s*\(|\bgrade_update\s*\(|\bgrade_regrade_final_grades\s*\(/' => '/gradelib.php',
    ];

    /**
     * Every file that uses such a class or function loads its library.
     */
    public function test_libraries_are_loaded_where_they_are_used(): void {
        $root = dirname(__DIR__);
        $missing = [];
        $used = 0;
        foreach (['classes', 'cal', 'mod'] as $dir) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir));
            foreach ($files as $file) {
                if ($file->getExtension() !== 'php' || str_contains(substr($file->getPathname(), strlen($root)), '/tests/')) {
                    continue;
                }
                $code = preg_replace('~^\s*(\*|//|/\*).*$~m', '', file_get_contents($file->getPathname()));
                foreach (self::LIBRARIES as $pattern => $library) {
                    if (preg_match($pattern, $code)) {
                        $used++;
                        if (!preg_match('~require_once\([^;]*' . preg_quote($library, '~') . '~', $code)) {
                            $missing[] = substr($file->getPathname(), strlen($root) + 1) . ': ' . $library;
                        }
                    }
                }
            }
        }
        $this->assertGreaterThan(0, $used, 'The test finds the uses');
        $this->assertSame([], $missing);
    }
}
