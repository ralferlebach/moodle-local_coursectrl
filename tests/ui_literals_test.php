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

namespace local_coursectrl;

/**
 * Regression scan: no hard-coded UI text in templates or AMD sources (Local #39).
 *
 * Every visible text must come from a language string. The scan strips Mustache comments
 * (including the example context), {{#js}}, {{#str}}, {{#cleanstr}} and {{#pix}} blocks, all
 * other Mustache tags, HTML tags and entities; any word left over is visible literal text.
 * In AMD sources, literals written into textContent/innerHTML/innerText or into the title,
 * aria-label, placeholder or alt attribute are reported.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class ui_literals_test extends \basic_testcase {
    /**
     * Plugin and subplugin directories to scan.
     *
     * @return string[]
     */
    private static function roots(): array {
        $base = dirname(__DIR__);
        return array_merge([$base], glob($base . '/mod/*', GLOB_ONLYDIR), glob($base . '/cal/*', GLOB_ONLYDIR));
    }

    /**
     * Templates contain no visible text outside string helpers.
     */
    public function test_templates_have_no_literal_text(): void {
        $found = [];
        foreach (self::roots() as $root) {
            foreach (glob($root . '/templates/*.mustache') as $file) {
                $text = file_get_contents($file);
                $text = preg_replace('/\{\{!.*?\}\}/s', ' ', $text);
                foreach (['js', 'str', 'cleanstr', 'pix'] as $helper) {
                    $text = preg_replace('/\{\{#' . $helper . '\}\}.*?\{\{\/' . $helper . '\}\}/s', ' ', $text);
                }
                $text = preg_replace('/\{\{\{?.*?\}?\}\}/s', ' ', $text);
                $text = preg_replace('/<[^>]*>/s', ' ', $text);
                $text = preg_replace('/&[#a-z0-9]+;/i', ' ', $text);
                if (preg_match_all('/\p{L}{2,}/u', $text, $m)) {
                    $found[] = basename($file) . ': ' . implode(' ', array_unique($m[0]));
                }
            }
        }
        $this->assertSame([], $found, 'Visible literal text in templates');
    }

    /**
     * AMD sources write no literal UI text into the DOM.
     */
    public function test_amd_sources_have_no_literal_ui_text(): void {
        $patterns = [
            '/\.(textContent|innerHTML|innerText)\s*=\s*([\'"\x60])[^\'"\x60]*\p{L}{2,}[^\'"\x60]*\2/u',
            '/setAttribute\(\s*[\'"](title|aria-label|placeholder|alt)[\'"]\s*,\s*([\'"\x60])[^\'"\x60]*\p{L}{2,}[^\'"\x60]*\2/u',
        ];
        $found = [];
        foreach (self::roots() as $root) {
            foreach (glob($root . '/amd/src/*.js') as $file) {
                foreach (file($file) as $no => $line) {
                    foreach ($patterns as $pattern) {
                        if (preg_match($pattern, $line)) {
                            $found[] = basename($file) . ':' . ($no + 1) . ': ' . trim($line);
                        }
                    }
                }
            }
        }
        $this->assertSame([], $found, 'Literal UI text in AMD sources');
    }
}
