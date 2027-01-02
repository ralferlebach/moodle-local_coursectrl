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
 * Contract for additional signals of a learner's activities (Learn Tip #5).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\contract;

/**
 * A provider adds soft reasons to activities the learner can already work on. It cannot open an
 * activity, hide it or change a deadline.
 *
 * Other plugins offer providers through a callback in their lib.php:
 *
 *     function pluginname_coursectrl_learner_signals(): array {
 *         return [\pluginname\my_signals::class];
 *     }
 *
 * Rules: answer only about the given learner and activities; check the plugin's own capabilities;
 * read all activities with one set of queries; report only what is backed by evidence (not clicks)
 * and state its uncertainty; never pass on a grade the learner cannot see. A provider that
 * throws is left out of the answer, the rest stays complete.
 */
interface learner_signal_provider {
    /** @var string The activity belongs to a goal; needs label and goalid. */
    public const TYPE_GOAL = 'goal_relevance';

    /** @var string Evidence for a need to learn here; needs value (0..1) and confidence. */
    public const TYPE_NEED = 'learning_need';

    /** @var string The activity leads to a badge or certificate; needs label and requires. */
    public const TYPE_MILESTONE = 'milestone';

    /**
     * Whether the provider can work on this site (its plugin or subsystem is there and enabled).
     *
     * @return bool
     */
    public static function is_available(): bool;

    /**
     * Signals of the activities.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param int[] $cmids Activities the learner can see.
     * @param int $now Time base.
     * @return array[] List of signals: cmid, type (TYPE_*), label (plain text), value (0..1),
     *                 confidence (high | low), goalid (int), requires (int[]: further activities needed).
     */
    public function get_signals(int $courseid, int $userid, array $cmids, int $now): array;
}
