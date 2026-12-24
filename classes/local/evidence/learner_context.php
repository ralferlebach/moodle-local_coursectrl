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

namespace local_coursectrl\local\evidence;

use local_coursectrl\local\simulation\learner_state;

/**
 * Source of learner facts for the evidence graph (issue #70).
 *
 * Two strictly separated implementations exist: real_learner_context reads the logged-in
 * learner's own data through Moodle core; hypothetical_profile_context carries a teacher's
 * scenario. The graph treats both through this interface, so the same rules apply, but the
 * scope is recorded in every result and a hypothetical value can never appear as real data.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
interface learner_context {
    /** @var string Real data of one learner. */
    public const SCOPE_REAL = 'real_learner';

    /** @var string A teacher's hypothetical profile or scenario. */
    public const SCOPE_HYPOTHETICAL = 'hypothetical_profile';

    /**
     * Scope of this context.
     *
     * @return string SCOPE_REAL or SCOPE_HYPOTHETICAL.
     */
    public function get_scope(): string;

    /**
     * Learner facts: time base, completion states, grade percentages, groups and derived groupings.
     *
     * @return learner_state
     */
    public function get_state(): learner_state;

    /**
     * Access decided by Moodle core, when available (real context only).
     *
     * @param int $cmid Course module id.
     * @return array|null ['accessible' => bool, 'visible_on_page' => bool] or null when not core-backed.
     */
    public function get_core_access(int $cmid): ?array;

    /**
     * Whether the activity may appear in results for this context (privacy filter).
     *
     * @param int $cmid Course module id.
     * @return bool
     */
    public function includes_cm(int $cmid): bool;

    /**
     * Whether the grade of an activity must not be shown to this learner.
     *
     * @param int $cmid Course module id.
     * @return bool
     */
    public function is_grade_hidden(int $cmid): bool;

    /**
     * Whether the visible grade is locked, so that no new attempt changes it.
     *
     * @param int $cmid Course module id.
     * @return bool
     */
    public function is_grade_locked(int $cmid): bool;

    /**
     * Whether the visible grade reaches the pass grade, when the source decides it itself.
     *
     * @param int $cmid Course module id.
     * @return bool|null Null: not decided by the source; compare the percentages.
     */
    public function has_passed_grade(int $cmid): ?bool;

    /**
     * Attempts a hypothetical profile assumes to be used.
     *
     * @param int $cmid Course module id.
     * @return int|null Null: no assumption; a real learner's attempts come from the provider.
     */
    public function get_assumed_attempts(int $cmid): ?int;

    /**
     * Learner the recovery providers read for; never part of exported evidence.
     *
     * @return int|null Null for a hypothetical profile.
     */
    public function get_userid(): ?int;

    /**
     * Human-readable label of the profile (empty for the real context).
     *
     * @return string
     */
    public function get_label(): string;
}
