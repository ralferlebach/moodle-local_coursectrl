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
 * Difference between two states of a course and what it means (issue #57).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\impact;

/**
 * Pure comparison; the same states always give the same report.
 *
 * Effect of an item:
 *  - improved / worsened: an activity becomes reachable or unreachable, a finding disappears or appears,
 *    a deadline lies ahead again or is over;
 *  - changed: a value is different, without a judgement (a moved date is neither good nor bad);
 *  - unclear: one of the values is unknown.
 *
 * Cause of an item:
 *  - direct: a setting this action wrote;
 *  - derived: a consequence, stated only when nothing else in the course changed at the same time;
 *  - foreign: a setting this action did not write;
 *  - open: a consequence that cannot be assigned, because something else changed as well.
 */
final class impact_report {
    /** @var int Version of the format, for exports. */
    public const VERSION = 1;

    /** @var string[] Effects. */
    public const EFFECTS = ['worsened', 'unclear', 'improved', 'changed'];

    /** @var int Most items that are kept. */
    private const MAX_ITEMS = 500;

    /** @var int[] Rank of reachability. */
    private const REACH = ['never' => 0, 'later' => 1, 'pass' => 1];

    /** @var int[] Rank of findings. */
    private const SEVERITY = ['error' => 0, 'warning' => 1, 'notice' => 2, 'info' => 3];

    /**
     * Compare two states.
     *
     * @param course_state $before State before.
     * @param course_state $after State after, with the same time base and profiles.
     * @param array[] $written Written settings: cmid => list of fields; null as list = every field.
     * @return array version, now, profiles, truncated, before, after (hashes), items, counts, unchanged, cut
     */
    public static function compare(course_state $before, course_state $after, array $written): array {
        $items = [];
        $unchanged = [];
        $foreign = false;
        foreach ($before->facets as $facet => $values) {
            $new = $after->facets[$facet];
            $unchanged[$facet] = count(array_intersect_assoc(
                array_map('json_encode', $values),
                array_map('json_encode', $new)
            ));
            foreach (array_keys($values + $new) as $key) {
                $old = $values[$key] ?? null;
                $current = $new[$key] ?? null;
                if ($old === $current) {
                    continue;
                }
                [$cmid, $field] = explode('/', (string) $key, 2);
                $cause = 'derived';
                if ($facet === 'config') {
                    $fields = $written[(int) $cmid] ?? [];
                    $cause = $fields === null || in_array($field, $fields, true) ? 'direct' : 'foreign';
                    $foreign = $foreign || $cause === 'foreign';
                }
                $items[] = ['facet' => $facet, 'cmid' => (int) $cmid, 'field' => $field, 'before' => $old, 'after' => $current,
                    'effect' => self::effect($facet, $old, $current), 'cause' => $cause];
            }
        }
        if ($foreign) {
            foreach ($items as $i => $item) {
                if ($item['cause'] === 'derived') {
                    $items[$i]['cause'] = 'open';
                }
            }
        }
        $facets = array_flip(['criterion', 'reach', 'finding', 'deadline', 'config', 'event']);
        $effects = array_flip(self::EFFECTS);
        usort($items, fn ($a, $b) => $effects[$a['effect']] <=> $effects[$b['effect']]
            ?: $facets[$a['facet']] <=> $facets[$b['facet']] ?: $a['cmid'] <=> $b['cmid'] ?: strcmp($a['field'], $b['field']));
        $counts = array_fill_keys(self::EFFECTS, 0);
        foreach ($items as $item) {
            $counts[$item['effect']]++;
        }
        return [
            'version' => self::VERSION,
            'now' => $before->now,
            'profiles' => count($before->profiles),
            'truncated' => $before->truncated,
            'before' => $before->hash(),
            'after' => $after->hash(),
            'items' => array_slice($items, 0, self::MAX_ITEMS),
            'cut' => max(0, count($items) - self::MAX_ITEMS),
            'counts' => $counts,
            'unchanged' => $unchanged,
        ];
    }

    /**
     * Effect of a changed value.
     *
     * @param string $facet Facet.
     * @param mixed $old Value before, null when missing.
     * @param mixed $new Value after, null when missing.
     * @return string
     */
    private static function effect(string $facet, $old, $new): string {
        switch ($facet) {
            case 'reach':
            case 'criterion':
                if (!isset(self::REACH[$old], self::REACH[$new])) {
                    return 'unclear';
                }
                return ['worsened', 'changed', 'improved'][(self::REACH[$new] <=> self::REACH[$old]) + 1];
            case 'finding':
                // No finding ranks above every severity.
                $rank = fn ($value) => $value === null ? 9 : (self::SEVERITY[$value] ?? 1);
                return ['worsened', 'changed', 'improved'][($rank($new) <=> $rank($old)) + 1];
            case 'deadline':
                if ($old === null || $new === null) {
                    return 'changed';
                }
                return $new === 'past' ? 'worsened' : 'improved';
            default:
                return 'changed';
        }
    }
}
