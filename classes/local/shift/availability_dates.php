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
 * Date conditions of a course module's availability tree (#42).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\shift;

/**
 * Lists the date conditions of an availability tree under the field keys that the preview shows
 * (availability_from_N, availability_until_N, numbered in walk order). Preview, execution and the
 * stale check derive their keys from here, so a key always names the same condition.
 */
final class availability_dates {
    /**
     * Date conditions keyed like the preview fields.
     *
     * @param string|null $json Raw course_modules.availability.
     * @return array<string, int> Field key => timestamp.
     */
    public static function list(?string $json): array {
        $tree = $json !== null && $json !== '' ? json_decode($json, true) : null;
        $dates = [];
        if (is_array($tree)) {
            $idx = 0;
            self::walk($tree, $dates, $idx);
        }
        return $dates;
    }

    /**
     * Collect date nodes depth-first.
     *
     * @param array $node Availability node.
     * @param array $dates Accumulator.
     * @param int $idx Running index.
     * @return void
     */
    private static function walk(array $node, array &$dates, int &$idx): void {
        if (($node['type'] ?? '') === 'date' && isset($node['t']) && (int) $node['t'] > 0) {
            $dir = ($node['d'] ?? '>=') === '>=' ? 'from' : 'until';
            $dates['availability_' . $dir . '_' . $idx] = (int) $node['t'];
            $idx++;
            return;
        }
        foreach ((array) ($node['c'] ?? []) as $child) {
            if (is_array($child)) {
                self::walk($child, $dates, $idx);
            }
        }
    }
}
