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
 * Read-only source of one learner's grades.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\provider;

use local_coursectrl\local\simulation\course_meta;

/**
 * Grades of one learner, already reduced to what this learner may know (#47, #51).
 *
 * Facts per grade item id:
 *  - 'status'  one of the constants below,
 *  - 'pct'     percentage as core's grade condition computes it (null unless graded),
 *  - 'passed'  pass grade reached, compared like core (null without pass grade or grade),
 *  - 'locked'  no new result can change the grade until a teacher unlocks it.
 *
 * Locked is not hidden: Moodle shows a learner a locked grade like any other, so its value is
 * reported. The lock itself is used to judge further attempts and is not passed on to learners.
 *
 * A grade that is hidden from the learner is reported as UNDISCLOSED without any value. It must
 * not leave the provider in another form, because access, ranking or counts derived from it would
 * reveal it. Implementations never write (also no missing grade items).
 */
interface grade_provider {
    /** @var string No grade yet. */
    public const NONE = 'none';

    /** @var string Graded and visible to the learner. */
    public const GRADED = 'graded';

    /** @var string A grade exists or contributes, but the learner may not know it. */
    public const UNDISCLOSED = 'undisclosed';

    /**
     * Grade facts of a learner for every grade item of the course.
     *
     * @param course_meta $meta Course metadata with the grade items.
     * @param int $userid Learner.
     * @param int $now Time base for "hidden until".
     * @return array[] Grade item id => facts.
     */
    public function get_facts(course_meta $meta, int $userid, int $now): array;
}
