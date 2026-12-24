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
 * Hypothetical learner profile (teacher scenario or deep-analysis profile), issue #70.
 *
 * Contains no personal data. Groupings are derived from the profile's groups through the
 * course structure; a grouping id that is not backed by a group has no effect (issue #66).
 * A simulated student never has moodle/site:accessallgroups.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class hypothetical_profile_context implements learner_context {
    /** @var learner_state Normalised state with derived groupings. */
    private learner_state $state;

    /** @var string Profile label. */
    private string $label;

    /** @var array<int, int> Assumed used attempts per cmid. */
    private array $attempts;

    /**
     * Constructor.
     *
     * @param course_structure $structure Course structure (for grouping derivation).
     * @param learner_state $state Profile state; its groupings are replaced by derived ones.
     * @param string $label Profile label.
     * @param array $attempts Assumed used attempts per cmid (deep analysis "all attempts used").
     */
    public function __construct(course_structure $structure, learner_state $state, string $label = '', array $attempts = []) {
        $groupings = empty($structure->groupinggroups) && empty($state->groupids)
            ? [] : $structure->derive_groupings($state->groupids);
        $this->state = new learner_state(
            $state->timestamp,
            $state->completions,
            $state->groupids,
            $groupings,
            $state->grades,
            false
        );
        $this->label = $label;
        $this->attempts = array_map('intval', $attempts);
    }

    /**
     * Scope.
     *
     * @return string
     */
    public function get_scope(): string {
        return self::SCOPE_HYPOTHETICAL;
    }

    /**
     * State.
     *
     * @return learner_state
     */
    public function get_state(): learner_state {
        return $this->state;
    }

    /**
     * No core decision exists for a hypothetical learner.
     *
     * @param int $cmid Course module id.
     * @return array|null
     */
    public function get_core_access(int $cmid): ?array {
        return null;
    }

    /**
     * Teachers analyse every activity, including hidden ones.
     *
     * @param int $cmid Course module id.
     * @return bool
     */
    public function includes_cm(int $cmid): bool {
        return true;
    }

    /**
     * Hypothetical grades are the teacher's own assumptions.
     *
     * @param int $cmid Course module id.
     * @return bool
     */
    public function is_grade_hidden(int $cmid): bool {
        return false;
    }

    /**
     * A profile assumes a grade, it does not come from the gradebook.
     *
     * @param int $cmid Course module id.
     * @return bool
     */
    public function is_grade_locked(int $cmid): bool {
        return false;
    }

    /**
     * A profile only assumes a percentage.
     *
     * @param int $cmid Course module id.
     * @return bool|null
     */
    public function has_passed_grade(int $cmid): ?bool {
        return null;
    }

    /**
     * Assumed attempts, null when the profile makes no assumption.
     *
     * @param int $cmid Course module id.
     * @return int|null
     */
    public function get_assumed_attempts(int $cmid): ?int {
        return $this->attempts[$cmid] ?? null;
    }

    /**
     * Nobody in particular: providers describe the structural policy only.
     *
     * @return int|null
     */
    public function get_userid(): ?int {
        return null;
    }

    /**
     * Label.
     *
     * @return string
     */
    public function get_label(): string {
        return $this->label;
    }
}
