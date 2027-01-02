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
 * The deep analysis on a realistic course: understandable findings and suggestions that work (#71).
 *
 * @package    local_coursectrl
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\output;

use local_coursectrl\local\analysis\evidence_findings;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\analysis\evidence_findings::class)]
/**
 * One course "Engineering mathematics" with one mistake of every case class among sound activities.
 *
 * Every suggestion of the kind "settings" is followed literally: the test takes the link of the report,
 * opens the settings it points to, makes the change the label names and analyses again. The finding
 * must be gone, and no other activity may become worse.
 *
 * @covers \local_coursectrl\local\analysis\evidence_findings
 * @covers \local_coursectrl\output\checks_page
 */
final class finding_suggestions_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var int Time base. */
    private int $now;

    /** @var int[] Course module ids by name. */
    private array $cm = [];

    /** @var int[] Group ids. */
    private array $groups = [];

    /**
     * The course: weekly material, a diagnostic test, tutorials in two groups, an exam registration.
     */
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        require_once($CFG->dirroot . '/course/modlib.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->now = time();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['fullname' => 'Engineering mathematics', 'enablecompletion' => 1,
            'startdate' => $this->now - 10 * DAYSECS, 'numsections' => 4]);
        foreach (['Tutorial Monday', 'Tutorial Friday'] as $name) {
            $this->groups[$name] = (int) $gen->create_group(['courseid' => $this->course->id, 'name' => $name])->id;
        }

        // Sound part: chain of three weeks, a test with unlimited attempts, one tutorial per group.
        $this->page('Week 1: vectors', 1);
        $this->page('Week 2: matrices', 1, [$this->done('Week 1: vectors')]);
        $this->page('Week 3: eigenvalues', 1, [$this->done('Week 2: matrices')]);
        $this->quiz('Practice test', 2, 0);
        $this->page('Practice solutions', 2, [$this->grade('Practice test')]);
        $this->page('Tutorial sheet Monday', 2, [['type' => 'group', 'id' => $this->groups['Tutorial Monday']]]);
        $this->page('Sheet for learners in both tutorials', 2, [
            ['type' => 'group', 'id' => $this->groups['Tutorial Monday']],
            ['type' => 'group', 'id' => $this->groups['Tutorial Friday']],
        ]);

        // One mistake of every case class.
        $this->page('Lab manual', 3, [$this->date('>=', 10)]);
        $this->page('Lab registration', 3, [$this->done('Lab manual'), $this->date('<', 5)]);
        $this->page('Formula sheet', 3, [], ['completion' => COMPLETION_TRACKING_NONE]);
        $this->page('Formula quiz preparation', 3, [$this->done('Formula sheet')]);
        $teams = (int) $gen->create_grouping(['courseid' => $this->course->id, 'name' => 'Project teams'])->id;
        $this->page('Project task', 3, [['type' => 'grouping', 'id' => $teams]]);
        $this->page('Reading for week 5', 4, [$this->date('>=', 12)], ['completionexpected' => $this->now + 3 * DAYSECS]);
        $this->quiz('Diagnostic test', 4, 1);
        $this->page('Advanced topics', 4, [$this->grade('Diagnostic test')]);
        $this->page('Material for one faculty', 4, [['type' => 'profile', 'sf' => 'department', 'op' => 'isequalto', 'v' => '7']]);
        $this->page('Exam registration', 4, [$this->done('Formula quiz preparation')]);
        $DB->insert_record('course_completion_criteria', (object) ['course' => $this->course->id, 'criteriatype' => 4,
            'module' => 'page', 'moduleinstance' => $this->cm['Exam registration']]);
    }

    /**
     * Page with manual completion.
     *
     * @param string $name Name.
     * @param int $section Section number.
     * @param array $conditions AND conditions.
     * @param array $extra Further fields.
     */
    private function page(string $name, int $section, array $conditions = [], array $extra = []): void {
        $record = $extra + ['course' => $this->course->id, 'name' => $name, 'section' => $section,
            'completion' => COMPLETION_TRACKING_MANUAL];
        if ($conditions) {
            $record['availability'] = $this->all($conditions);
        }
        $this->cm[$name] = (int) $this->getDataGenerator()->create_module('page', $record)->cmid;
    }

    /**
     * Quiz with a pass grade.
     *
     * @param string $name Name.
     * @param int $section Section number.
     * @param int $attempts Allowed attempts, 0 = unlimited.
     */
    private function quiz(string $name, int $section, int $attempts): void {
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $this->course->id, 'name' => $name,
            'section' => $section, 'attempts' => $attempts, 'grade' => 10, 'gradepass' => 5]);
        $this->cm[$name] = (int) $quiz->cmid;
    }

    /**
     * Restriction "all of".
     *
     * @param array $conditions Conditions.
     * @return string JSON
     */
    private function all(array $conditions): string {
        return json_encode(['op' => '&', 'c' => $conditions, 'showc' => array_fill(0, count($conditions), true)]);
    }

    /**
     * Condition: activity completed.
     *
     * @param string $name Name of the activity.
     * @return array
     */
    private function done(string $name): array {
        return ['type' => 'completion', 'cm' => $this->cm[$name], 'e' => COMPLETION_COMPLETE];
    }

    /**
     * Condition: at least half of the points.
     *
     * @param string $name Name of the quiz.
     * @return array
     */
    private function grade(string $name): array {
        global $DB;
        $instance = get_coursemodule_from_id('quiz', $this->cm[$name], 0, false, MUST_EXIST)->instance;
        $id = $DB->get_field('grade_items', 'id', ['itemmodule' => 'quiz', 'iteminstance' => $instance], MUST_EXIST);
        return ['type' => 'grade', 'id' => (int) $id, 'min' => 50];
    }

    /**
     * Date condition.
     *
     * @param string $direction '>=' or '<'.
     * @param int $days Days from now.
     * @return array
     */
    private function date(string $direction, int $days): array {
        return ['type' => 'date', 'd' => $direction, 't' => $this->now + $days * DAYSECS];
    }

    /**
     * Run the deep analysis as the page does and return what the teacher sees.
     *
     * @return array[] Rows by "case class: activity".
     */
    private function report(): array {
        global $PAGE;
        $PAGE->set_url('/local/coursectrl/checks.php', ['courseid' => $this->course->id]);
        rebuild_course_cache((int) $this->course->id, true);
        $page = new checks_page(get_course($this->course->id), 'risks', true);
        $rows = [];
        foreach ($page->export_for_template($PAGE->get_renderer('core'))['risks']['rows'] as $row) {
            if (in_array($row['case_class'], evidence_findings::CASE_CLASSES, true) && $row['has_evidence_actions']) {
                $rows[$row['case_class'] . ': ' . $row['cmname']] = $row;
            }
        }
        ksort($rows);
        return $rows;
    }

    /**
     * Save changed settings through the function behind Moodle's settings form.
     *
     * @param int $cmid Course module id.
     * @param array $changes Form field => value.
     */
    private function save(int $cmid, array $changes): void {
        $course = get_course($this->course->id);
        $cm = get_coursemodule_from_id('', $cmid, 0, false, MUST_EXIST);
        [$cm, , , $data] = get_moduleinfo_data($cm, $course);
        foreach ($changes + ['printintro' => 0, 'printlastmodified' => 0, 'completionunlocked' => 1] as $field => $value) {
            $data->$field = $value;
        }
        $data->page = ['text' => 'Text', 'format' => FORMAT_HTML, 'itemid' => 0];
        $data->introeditor = ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0];
        update_moduleinfo($cm, $data, $course);
    }

    /**
     * What a teacher changes for a suggestion: case class and action => activity whose settings the link
     * must open, and the change.
     *
     * @return array
     */
    public static function suggestion_provider(): array {
        return [
            'move the end of access' => ['timing_deadlock: Lab registration', 'adjust_dates', 'Lab registration',
                fn(self $t) => $t->save($t->cm['Lab registration'], ['availabilityconditionsjson' =>
                    $t->all([$t->done('Lab manual'), $t->date('<', 20)])])],
            'remove the restriction' => ['impossible_prerequisite: Formula quiz preparation', 'edit_restriction',
                'Formula quiz preparation', fn(self $t) => $t->save(
                    $t->cm['Formula quiz preparation'],
                    ['availabilityconditionsjson' => '']
                )],
            'track the prerequisite' => ['impossible_prerequisite: Formula quiz preparation', 'edit_prerequisite',
                'Formula sheet', fn(self $t) => $t->save(
                    $t->cm['Formula sheet'],
                    ['completion' => COMPLETION_TRACKING_MANUAL]
                )],
            'ask for a group that exists' => ['group_conflict: Project task', 'edit_restriction', 'Project task',
                fn(self $t) => $t->save($t->cm['Project task'], ['availabilityconditionsjson' =>
                    $t->all([['type' => 'group', 'id' => $t->groups['Tutorial Monday']]])])],
            'expect the completion later' => ['deadline_too_early: Reading for week 5', 'adjust_dates', 'Reading for week 5',
                fn(self $t) => $t->save($t->cm['Reading for week 5'], ['completionexpected' => $t->now + 20 * DAYSECS])],
            'allow another attempt' => ['retake_exhausted: Advanced topics', 'edit_attempts', 'Diagnostic test',
                function (self $t): void {
                    global $DB;
                    // The quiz form needs its whole review matrix; the attempts field is what it saves.
                    $quiz = get_coursemodule_from_id('quiz', $t->cm['Diagnostic test'], 0, false, MUST_EXIST);
                    $DB->set_field('quiz', 'attempts', 0, ['id' => $quiz->instance]);
                }],
            'do not require the result' => ['retake_exhausted: Advanced topics', 'edit_restriction', 'Advanced topics',
                fn(self $t) => $t->save($t->cm['Advanced topics'], ['availabilityconditionsjson' => ''])],
            'replace the unknown restriction' => ['unknown_behavior: Material for one faculty', 'edit_restriction',
                'Material for one faculty', fn(self $t) => $t->save($t->cm['Material for one faculty'], [
                    'availabilityconditionsjson' => $t->all([$t->date('>=', 1)])])],
            'open the required activity' => ['impossible_completion_criterion: Exam registration', 'edit_restriction',
                'Exam registration', fn(self $t) => $t->save(
                    $t->cm['Exam registration'],
                    ['availabilityconditionsjson' => '']
                )],
            'another completion criterion' => ['impossible_completion_criterion: Exam registration', 'edit_completion', null,
                function (self $t): void {
                    global $DB;
                    $DB->set_field(
                        'course_completion_criteria',
                        'moduleinstance',
                        $t->cm['Week 3: eigenvalues'],
                        ['course' => $t->course->id]
                    );
                }],
        ];
    }

    /**
     * The report names exactly the seven mistakes, each with a cause a teacher can read.
     */
    public function test_report_names_the_mistakes_and_nothing_else(): void {
        $rows = $this->report();
        $expected = [
            'deadline_too_early: Reading for week 5' => [],
            'group_conflict: Project task' => ['Project teams', 'contains no group'],
            'impossible_completion_criterion: Exam registration' => [],
            'impossible_prerequisite: Formula quiz preparation' => ['Formula sheet', 'no completion tracking'],
            'retake_exhausted: Advanced topics' => ['Diagnostic test', 'no attempt left'],
            'timing_deadlock: Lab registration' => ['earliest', 'access ends'],
            'unknown_behavior: Material for one faculty' => ['not known to the analysis'],
        ];
        $this->assertSame(array_keys($expected), array_keys($rows));
        foreach ($expected as $key => $words) {
            $row = $rows[$key];
            $text = implode(' ', array_column($row['blocking'], 'label')) . ' ' . $row['problem'];
            foreach ($words as $word) {
                $this->assertStringContainsString($word, $text, $key);
            }
            // No codes, placeholders or missing strings in front of the teacher.
            $all = $text . ' ' . $row['action'] . ' ' . implode(' ', array_column($row['evidence_actions'], 'label'))
                . ' ' . $row['case_label'] . ' ' . $row['status_label'];
            $this->assertDoesNotMatchRegularExpression('/\[\[|\{\$a|(condition|prerequisite|recovery|access)\.[a-z]/', $all, $key);
            $this->assertNotEmpty(array_filter($row['evidence_actions'], fn($a) => $a['kind'] === 'settings'), $key);
        }
        // What waits behind a mistake is named with it, not as a mistake of its own.
        $this->assertStringContainsString(
            'Exam registration',
            implode(' ', array_column($rows['impossible_prerequisite: Formula quiz preparation']['questions'], 'answer'))
        );
    }

    /**
     * Following a suggestion removes the finding and creates no new one.
     *
     * @dataProvider suggestion_provider
     * @param string $finding Finding.
     * @param string $action Key of the action.
     * @param string|null $target Activity whose settings the link opens, null for the course.
     * @param \Closure $change Change in these settings.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('suggestion_provider')]
    public function test_following_a_suggestion_solves_the_finding(
        string $finding,
        string $action,
        ?string $target,
        \Closure $change
    ): void {
        $before = $this->report();
        $label = get_string('risk_action_' . $action, 'local_coursectrl');
        $links = array_column($before[$finding]['evidence_actions'], 'url', 'label');
        $this->assertArrayHasKey($label, $links);
        if ($target === null) {
            $this->assertStringContainsString('/course/completion.php?id=' . $this->course->id, $links[$label]);
        } else {
            $this->assertMatchesRegularExpression('/modedit\.php\?update=' . $this->cm[$target] . '\b/', $links[$label]);
        }
        $change($this);
        $after = $this->report();
        $this->assertArrayNotHasKey($finding, $after);
        $this->assertSame([], array_diff(array_keys($after), array_keys($before)), 'New findings');
    }

    /**
     * The settings suggestions of every case class are covered above.
     */
    public function test_every_settings_suggestion_is_tried(): void {
        $tried = [];
        foreach (self::suggestion_provider() as [$finding, $action]) {
            $tried[] = strstr($finding, ':', true) . ' ' . $action;
        }
        $offered = [];
        foreach (evidence_findings::CASE_CLASSES as $class) {
            foreach (evidence_findings::actions($class) as $action) {
                if ($action['kind'] === 'settings') {
                    $offered[] = $class . ' ' . $action['key'];
                }
            }
        }
        $this->assertSame([], array_values(array_diff($offered, $tried)));
    }
}
