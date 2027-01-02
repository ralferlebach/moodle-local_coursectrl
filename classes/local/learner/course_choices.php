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
 * What a learner chose for one course: a goal, less time today, activities put aside (Learn Tip #3).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner;

/**
 * Stored as one user preference per course that only the learner can read and change. Choices
 * for "today" end by themselves at the end of the day; nothing is counted or reported.
 */
final class course_choices {
    /** @var string Prefix of the user preference; the course id follows. */
    public const PREFIX = 'local_coursectrl_choices_';

    /** @var int Most activities that can be put aside at a time. */
    private const MAX_ASIDE = 20;

    /** @var int Course. */
    private int $courseid;

    /** @var int Learner. */
    private int $userid;

    /** @var array Values: goal (int), short (Y-m-d), aside (cmid => Y-m-d). */
    private array $data;

    /**
     * Load the choices.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     */
    public function __construct(int $courseid, int $userid) {
        $this->courseid = $courseid;
        $this->userid = $userid;
        $data = json_decode((string) get_user_preferences(self::PREFIX . $courseid, '', $userid), true);
        $this->data = is_array($data) ? $data : [];
    }

    /**
     * Chosen goal (competency id), 0 for none.
     *
     * @return int
     */
    public function get_goal(): int {
        return (int) ($this->data['goal'] ?? 0);
    }

    /**
     * Whether the learner asked for short steps on this day.
     *
     * @param string $today Date (Y-m-d) of the learner.
     * @return bool
     */
    public function wants_short_step(string $today): bool {
        return ($this->data['short'] ?? '') === $today;
    }

    /**
     * Activities put aside for this day.
     *
     * @param string $today Date (Y-m-d) of the learner.
     * @return int[] Course module ids.
     */
    public function get_aside(string $today): array {
        return array_keys(array_filter((array) ($this->data['aside'] ?? []), fn ($date) => $date === $today));
    }

    /**
     * Change choices and store them.
     *
     * @param string $today Date (Y-m-d) of the learner.
     * @param array $changes goal (int), short (bool), aside (int cmid), clear (bool: put nothing aside any more).
     */
    public function change(string $today, array $changes): void {
        if (isset($changes['goal'])) {
            $this->data['goal'] = (int) $changes['goal'];
        }
        if (isset($changes['short'])) {
            $this->data['short'] = $changes['short'] ? $today : '';
        }
        $aside = empty($changes['clear']) ? array_fill_keys($this->get_aside($today), $today) : [];
        if (!empty($changes['aside'])) {
            $aside[(int) $changes['aside']] = $today;
        }
        $this->data['aside'] = array_slice($aside, -self::MAX_ASIDE, null, true);
        $data = array_filter($this->data);
        if ($data) {
            set_user_preference(self::PREFIX . $this->courseid, json_encode($data), $this->userid);
        } else {
            unset_user_preference(self::PREFIX . $this->courseid, $this->userid);
        }
    }
}
