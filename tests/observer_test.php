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

namespace local_coursectrl;

use local_coursectrl\local\learner\course_choices;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\observer::class)]
/**
 * Nothing about people stays behind when a course or an enrolment ends.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_coursectrl\observer
 */
final class observer_test extends \advanced_testcase {
    /** @var string[] Tables with a course id. */
    private const TABLES = ['batch', 'text_hit', 'risk', 'reminder', 'feed', 'feeditem'];

    /**
     * Fill every table for a course and a learner.
     *
     * @param \stdClass $course Course.
     * @param int $userid Learner.
     */
    private function fill(\stdClass $course, int $userid): void {
        global $DB;
        $cmid = (int) $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'duedate' => time() + WEEKSECS,
            'name' => 'Task'])->cmid;
        $this->setAdminUser();
        (new manager\batch_manager())->execute((int) $course->id, 'shift_dates', ['delta' => DAYSECS], [$cmid], 2);
        $common = ['courseid' => $course->id, 'userid' => $userid, 'cmid' => $cmid, 'timecreated' => 1, 'timemodified' => 1];
        $DB->insert_record('local_coursectrl_text_hit', (object) ($common + ['entitytype' => 'cm', 'entityid' => $cmid,
            'fieldname' => 'intro', 'matchedtext' => '1.1.2027', 'normalizedvalue' => '2027-01-01', 'confidence' => 'safe']));
        $DB->insert_record('local_coursectrl_risk', (object) ($common + ['entitytype' => 'cm', 'entityid' => $cmid,
            'risktype' => 'dead_end', 'severity' => 'error', 'detailsjson' => '{}']));
        $DB->insert_record('local_coursectrl_reminder', (object) ($common + ['leadtime' => 3600, 'deadline' => time() + 9,
            'timeplanned' => 1, 'status' => 'active', 'attempts' => 0, 'timesent' => 0, 'timechecked' => 0]));
        $DB->insert_record('local_coursectrl_feed', (object) ($common + ['selection' => 'all', 'timeused' => 0,
            'tokenhash' => hash('sha256', $course->id . '-' . $userid), 'timeexpires' => time() + 9]));
        $DB->insert_record('local_coursectrl_feeditem', (object) ($common + ['deadline' => 1, 'sequence' => 0, 'cancelled' => 0]));
        set_user_preference(course_choices::PREFIX . $course->id, '{}', $userid);
    }

    /**
     * Records of a course by table.
     *
     * @param int $courseid Course.
     * @return int[]
     */
    private function left(int $courseid): array {
        global $DB;
        $result = [];
        foreach (self::TABLES as $table) {
            $result[$table] = $DB->count_records('local_coursectrl_' . $table, ['courseid' => $courseid]);
        }
        $result['preference'] = $DB->count_records('user_preferences', ['name' => course_choices::PREFIX . $courseid]);
        return $result;
    }

    /**
     * A deleted course takes history, findings and texts along, another course keeps its own.
     */
    public function test_deleted_course_leaves_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        [$course, $other] = [$generator->create_course(), $generator->create_course()];
        $userid = (int) $generator->create_and_enrol($course, 'student')->id;
        $this->fill($course, $userid);
        $this->fill($other, $userid);
        $this->assertSame(array_fill_keys([...self::TABLES, 'preference'], 1), $this->left((int) $course->id));
        $items = $DB->count_records('local_coursectrl_batch_item');
        $snapshots = $DB->count_records('local_coursectrl_snapshot');
        $this->assertGreaterThan(0, $snapshots);

        delete_course($course, false);

        $this->assertSame(array_fill_keys([...self::TABLES, 'preference'], 0), $this->left((int) $course->id));
        $this->assertSame(array_fill_keys([...self::TABLES, 'preference'], 1), $this->left((int) $other->id));
        $this->assertSame(intdiv($items, 2), $DB->count_records('local_coursectrl_batch_item'));
        $this->assertSame(intdiv($snapshots, 2), $DB->count_records('local_coursectrl_snapshot'));
    }

    /**
     * The end of the last enrolment removes what the learner set, not the history of the course.
     */
    public function test_last_enrolment_takes_the_settings_of_the_learner(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $userid = (int) $this->getDataGenerator()->create_and_enrol($course, 'student')->id;
        $this->fill($course, $userid);
        $instance = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        enrol_get_plugin('manual')->unenrol_user($instance, $userid);
        $this->assertSame(
            ['batch' => 1, 'text_hit' => 1, 'risk' => 1, 'reminder' => 0, 'feed' => 0, 'feeditem' => 0, 'preference' => 0],
            $this->left((int) $course->id)
        );
        $this->assertNull(get_user_preferences(course_choices::PREFIX . $course->id, null, $userid));
    }
}
