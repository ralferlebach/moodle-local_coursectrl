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
 * Order of the activities a learner can work on now (issue #58).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner;

/**
 * Rule-based and deterministic. The points express an order of reasons, not a learning gain, and no
 * claim about effects is made from them. Eligibility is decided before, by the evidence graph;
 * nothing here can make a locked, finished or finally failed activity a tip.
 *
 * | Signal | Points |
 * |---|---|
 * | urgency: last suitable day before the deadline | 4000 |
 * | recovery_possible: not passed yet, another attempt is possible | 2000 |
 * | completion_required: counts for course completion | 1000 |
 * | urgency: at most 3 suitable days left / at most 7 | 600 / 400 |
 * | goal_relevance: belongs to the goal the learner chose | 300 |
 * | learning_need: a provider reports a need, weighted by its value | up to 150 |
 * | unlock_impact: opens further activities | 100 + number (at most 99) |
 * | short_step: fits into the time the learner has | 90 |
 * | milestone: leads to a badge that can still be reached | 50 |
 *
 * Activities whose state is not known come after all others, activities the learner put aside after
 * those. Equal points: earlier deadline, then course order.
 */
final class ranker {
    /** @var string[] Signals in the order in which they become reasons when points are equal. */
    public const SIGNALS = ['recovery_possible', 'urgency', 'completion_required', 'goal_relevance', 'learning_need',
        'unlock_impact', 'short_step', 'milestone'];

    /** @var int[] Fixed points. */
    private const POINTS = ['recovery_possible' => 2000, 'completion_required' => 1000, 'goal_relevance' => 300,
        'short_step' => 90, 'milestone' => 50];

    /**
     * Rank candidates.
     *
     * @param array[] $candidates cmid => facts: known (bool), aside (bool), order (int), deadline (int|null),
     *        days (int|null: suitable days left), recovery_possible, completion_required, goal_relevance,
     *        short_step, milestone (bool), learning_need (float 0..1), unlock_impact (int).
     * @return array[] cmid => signals (name => points), points; best first.
     */
    public static function rank(array $candidates): array {
        $ranked = [];
        foreach ($candidates as $cmid => $facts) {
            $signals = [];
            foreach (self::POINTS as $name => $points) {
                if (!empty($facts[$name])) {
                    $signals[$name] = $points;
                }
            }
            $days = $facts['days'] ?? null;
            if ($days !== null && $days <= 7) {
                $signals['urgency'] = $days <= 1 ? 4000 : ($days <= 3 ? 600 : 400);
            }
            if ((float) ($facts['learning_need'] ?? 0) > 0) {
                $signals['learning_need'] = (int) round(150 * min(1.0, (float) $facts['learning_need']));
            }
            if ((int) ($facts['unlock_impact'] ?? 0) > 0) {
                $signals['unlock_impact'] = 100 + min(99, (int) $facts['unlock_impact']);
            }
            uksort($signals, fn ($a, $b) => $signals[$b] <=> $signals[$a]
                ?: array_search($a, self::SIGNALS, true) <=> array_search($b, self::SIGNALS, true));
            $ranked[$cmid] = ['signals' => $signals, 'points' => array_sum($signals)];
        }
        uksort($ranked, function ($a, $b) use ($ranked, $candidates) {
            return !empty($candidates[$a]['aside']) <=> !empty($candidates[$b]['aside'])
                ?: empty($candidates[$a]['known']) <=> empty($candidates[$b]['known'])
                ?: $ranked[$b]['points'] <=> $ranked[$a]['points']
                ?: ($candidates[$a]['deadline'] ?? PHP_INT_MAX) <=> ($candidates[$b]['deadline'] ?? PHP_INT_MAX)
                ?: $candidates[$a]['order'] <=> $candidates[$b]['order'];
        });
        return $ranked;
    }
}
