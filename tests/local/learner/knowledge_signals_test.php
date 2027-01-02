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
 * Tests: learning needs from own answers and adaptive tests (Learn Tip #5).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner;

use local_coursectrl\local\learner\signals\catquiz_signals;
use local_coursectrl\local\learner\signals\question_signals;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\signals\question_signals::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\signals\catquiz_signals::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\signals\topic_map::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\learner\signal_collector::class)]
/**
 * Tests: what may be concluded from results, and what must not be.
 *
 * @covers \local_coursectrl\local\learner\signals\question_signals
 * @covers \local_coursectrl\local\learner\signals\catquiz_signals
 * @covers \local_coursectrl\local\learner\signals\topic_map
 * @covers \local_coursectrl\local\learner\signal_collector
 */
final class knowledge_signals_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    private \stdClass $course;

    /** @var \stdClass Learner. */
    private \stdClass $student;

    /** @var int[] Activities by name. */
    private array $cmids = [];

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $this->course = $gen->create_course(['enablecompletion' => 1]);
        $this->student = $gen->create_and_enrol($this->course, 'student');
        foreach (['forces' => 'Forces', 'energy' => 'energy', 'plain' => null] as $name => $tag) {
            $page = $gen->create_module('page', ['course' => $this->course->id, 'name' => $name,
                'completion' => COMPLETION_TRACKING_AUTOMATIC, 'completionview' => 1]);
            $this->cmids[$name] = (int) $page->cmid;
            if ($tag !== null) {
                \core_tag_tag::set_item_tags('core', 'course_modules', $page->cmid, \context_module::instance($page->cmid), [$tag]);
            }
        }
        $this->setUser($this->student);
    }

    /**
     * Quiz with short answer questions on one topic.
     *
     * @param string $tag Tag of the questions.
     * @param int $count Number of questions.
     * @return \stdClass Quiz with cmid.
     */
    private function quiz(string $tag, int $count): \stdClass {
        $this->setAdminUser();
        $gen = $this->getDataGenerator();
        $quiz = $gen->create_module('quiz', ['course' => $this->course->id, 'sumgrades' => $count, 'grade' => 100]);
        /** @var \core_question_generator $questions */
        $questions = $gen->get_plugin_generator('core_question');
        $context = \context_module::instance($quiz->cmid);
        $category = $questions->create_question_category(['contextid' => $context->id]);
        for ($i = 0; $i < $count; $i++) {
            $question = $questions->create_question('shortanswer', null, ['category' => $category->id]);
            \core_tag_tag::set_item_tags('core_question', 'question', $question->id, $context, [$tag]);
            quiz_add_quiz_question($question->id, $quiz);
        }
        $this->setUser($this->student);
        return $quiz;
    }

    /**
     * One finished attempt.
     *
     * @param \stdClass $quiz Quiz.
     * @param int $right Number of right answers, the others are wrong.
     * @param int $count Number of questions.
     */
    private function attempt(\stdClass $quiz, int $right, int $count): void {
        /** @var \mod_quiz_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $attempt = $generator->create_attempt($quiz->id, $this->student->id);
        $answers = [];
        for ($slot = 1; $slot <= $count; $slot++) {
            $answers[$slot] = $slot <= $right ? 'frog' : 'stone';
        }
        $generator->submit_responses($attempt->id, $answers, false, true);
    }

    /**
     * Signals of one source for the learner: name of the activity => [label, rounded value, confidence].
     *
     * @param string $class Source.
     * @return array[]
     */
    private function needs(string $class = question_signals::class): array {
        $cmids = array_map(
            fn ($cm) => (int) $cm->id,
            array_values(array_filter(
                get_fast_modinfo($this->course->id, $this->student->id)->get_cms(),
                fn ($cm) => $cm->uservisible
            ))
        );
        $collected = (new signal_collector([$class]))->collect((int) $this->course->id, (int) $this->student->id, $cmids, time());
        $result = [];
        foreach ($collected as $cmid => $signals) {
            foreach ($signals as $signal) {
                $this->assertSame('learning_need', $signal['type']);
                $result[array_search($cmid, $this->cmids, true)] = [$signal['label'], round($signal['value'], 2),
                    $signal['confidence']];
            }
        }
        return $result;
    }

    /**
     * Few wrong answers suggest a need with low confidence, many with high confidence.
     */
    public function test_answers_with_the_tag_of_an_activity(): void {
        $quiz = $this->quiz('forces', 3);
        $this->assertSame([], $this->needs(), 'No attempt, no statement');
        $this->attempt($quiz, 0, 3);
        $this->assertSame(['forces' => ['Forces', 1.0, 'low']], $this->needs());
        // Another quiz on the same topic: more answers, better known.
        $this->attempt($this->quiz('Forces', 5), 1, 5);
        $this->assertSame(['forces' => ['Forces', 0.88, 'high']], $this->needs());
        // The last attempt of a quiz counts, not the worst one.
        $this->attempt($quiz, 3, 3);
        $this->assertSame([], $this->needs());
    }

    /**
     * Too few answers, or a share that may be just as well sufficient, is no evidence.
     */
    public function test_uncertain_results_are_no_need(): void {
        $this->attempt($this->quiz('forces', 2), 0, 2);
        $this->attempt($this->quiz('energy', 3), 1, 3);
        $this->assertSame([], $this->needs());
        $this->assertEqualsWithDelta(0.474, question_signals::upper(0.0, 3), 0.001);
        $this->assertEqualsWithDelta(0.746, question_signals::upper(1 / 3, 3), 0.001);
        $this->assertGreaterThan(question_signals::upper(0.4, 40), question_signals::upper(0.4, 10));
    }

    /**
     * What the learner cannot see is not hinted at.
     */
    public function test_hidden_results_stay_hidden(): void {
        global $DB;
        // The review never shows whether answers are right.
        $quiz = $this->quiz('forces', 4);
        $this->attempt($quiz, 0, 4);
        $this->assertArrayHasKey('forces', $this->needs());
        $DB->set_field('quiz', 'reviewcorrectness', 0, ['id' => $quiz->id]);
        $this->assertSame([], $this->needs());
        // The grade is hidden.
        $quiz = $this->quiz('energy', 4);
        $this->attempt($quiz, 0, 4);
        $this->assertArrayHasKey('energy', $this->needs());
        $item = \grade_item::fetch(['itemmodule' => 'quiz', 'iteminstance' => $quiz->id, 'courseid' => $this->course->id]);
        $item->set_hidden(1);
        $this->assertSame([], $this->needs());
        $item->set_hidden(0);
        $this->assertArrayHasKey('energy', $this->needs());
        // The quiz itself is hidden.
        set_coursemodule_visible($quiz->cmid, 0);
        $this->assertSame([], $this->needs());
    }

    /**
     * Results of others, unfinished attempts and previews play no part; the quiz itself is not "practice".
     */
    public function test_only_own_finished_attempts(): void {
        global $DB;
        $quiz = $this->quiz('forces', 4);
        \core_tag_tag::set_item_tags('core', 'course_modules', $quiz->cmid, \context_module::instance($quiz->cmid), ['forces']);
        $this->cmids['quiz'] = (int) $quiz->cmid;
        $me = $this->student;
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($this->student);
        $this->attempt($quiz, 0, 4);
        $this->assertSame(['forces'], array_keys($this->needs()));
        $this->student = $me;
        $this->setUser($me);
        $this->assertSame([], $this->needs());
        /** @var \mod_quiz_generator $generator */
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $generator->create_attempt($quiz->id, $me->id);
        $this->assertSame([], $this->needs());
        $DB->delete_records('quiz_attempts', ['userid' => $me->id]);
        $this->attempt($quiz, 0, 4);
        $this->assertSame(['forces'], array_keys($this->needs()));
        $DB->set_field('quiz_attempts', 'preview', 1, ['userid' => $me->id]);
        $this->assertSame([], $this->needs());
    }

    /**
     * Whether the answers may be used follows the closing time that applies to this learner, exactly as in the quiz.
     */
    public function test_closing_time_of_the_learner(): void {
        global $DB;
        $quiz = $this->quiz('forces', 4);
        $this->attempt($quiz, 0, 4);
        // The review shows what was right only after the quiz is closed.
        $DB->set_field('quiz', 'reviewcorrectness', \mod_quiz\question\display_options::AFTER_CLOSE, ['id' => $quiz->id]);
        $gen = $this->getDataGenerator();
        $me = (int) $this->student->id;
        $groups = [];
        for ($i = 0; $i < 3; $i++) {
            $groups[] = (int) $gen->create_group(['courseid' => $this->course->id])->id;
        }
        groups_add_member($groups[0], $me);
        groups_add_member($groups[1], $me);
        $other = (int) $gen->create_and_enrol($this->course, 'student')->id;
        [$past, $future] = [time() - HOURSECS, time() + HOURSECS];
        // Closing time of the quiz, overrides as [who, closing time], shown or not.
        $cases = [
            'open without end' => [0, [], false],
            'closed' => [$past, [], true],
            'longer for me' => [$past, [['userid', $me, $future]], false],
            'shorter for me' => [$future, [['userid', $me, $past]], true],
            'longer for somebody else' => [$past, [['userid', $other, $future], ['groupid', $groups[2], $future]], true],
            'latest of my groups' => [$future, [['groupid', $groups[0], $past], ['groupid', $groups[1], $future]], false],
            'all my groups closed' => [$future, [['groupid', $groups[0], $past], ['groupid', $groups[1], $past]], true],
            'a group without end' => [$past, [['groupid', $groups[0], $past], ['groupid', $groups[1], 0]], false],
            'mine before that of the group' => [$future, [['groupid', $groups[0], $future], ['userid', $me, $past]], true],
            'override of something else' => [$past, [['userid', $me, null]], true],
        ];
        foreach ($cases as $name => [$close, $overrides, $shown]) {
            $DB->set_field('quiz', 'timeclose', $close, ['id' => $quiz->id]);
            $DB->delete_records('quiz_overrides', ['quiz' => $quiz->id]);
            foreach ($overrides as [$field, $id, $time]) {
                $DB->insert_record('quiz_overrides', (object) ['quiz' => $quiz->id, $field => $id, 'timeclose' => $time]);
            }
            $core = quiz_update_effective_access($DB->get_record('quiz', ['id' => $quiz->id]), $me);
            $this->assertSame($shown, $core->timeclose && $core->timeclose <= time(), "Core: $name");
            $this->assertSame($shown ? ['forces'] : [], array_keys($this->needs()), $name);
        }
    }

    /**
     * A grade hidden for one learner says nothing to this learner; others are not affected.
     */
    public function test_grade_hidden_for_one_learner(): void {
        $quiz = $this->quiz('forces', 4);
        $this->attempt($quiz, 0, 4);
        $item = \grade_item::fetch(['itemmodule' => 'quiz', 'iteminstance' => $quiz->id, 'courseid' => $this->course->id]);
        $me = $this->student;
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($this->student);
        $this->attempt($quiz, 0, 4);
        $grade = \grade_grade::fetch(['itemid' => $item->id, 'userid' => $me->id]);
        foreach ([1 => [], time() + HOURSECS => [], time() - HOURSECS => ['forces'], 0 => ['forces']] as $hidden => $expected) {
            $grade->set_hidden($hidden);
            $this->assertSame(['forces'], array_keys($this->needs()));
            [$other, $this->student] = [$this->student, $me];
            $this->assertSame($expected, array_keys($this->needs()), "Hidden: $hidden");
            $this->student = $other;
        }
    }

    /**
     * Reads of a source, and of the whole overview with this source, once caches are warm.
     *
     * @param string $source Setting value of the source.
     * @return int[] Reads of the source, reads of the overview.
     */
    private function reads(string $source): array {
        global $DB;
        set_config('learnersignals', $source, 'local_coursectrl');
        $class = signal_collector::OWN[$source];
        [$course, $user] = [(int) $this->course->id, (int) $this->student->id];
        $cmids = array_map('intval', array_keys(get_fast_modinfo($course, $user)->get_cms()));
        $runs = [
            fn () => (new $class())->get_signals($course, $user, $cmids, time()),
            fn () => (new learner_service())->get_overview($course, $user),
        ];
        $reads = [];
        foreach ($runs as $run) {
            $run();
            $before = $DB->perf_get_reads();
            $this->assertNotEmpty($run());
            $reads[] = $DB->perf_get_reads() - $before;
        }
        return $reads;
    }

    /**
     * More quizzes, each with an attempt, overrides and a grade, cost no further queries (Learn Tip #5, B1.6).
     */
    public function test_queries_do_not_grow_with_the_quizzes(): void {
        global $DB;
        $group = (int) $this->getDataGenerator()->create_group(['courseid' => $this->course->id])->id;
        groups_add_member($group, $this->student->id);
        $reads = [];
        $made = 0;
        foreach ([1, 10, 30] as $number) {
            for (; $made < $number; $made++) {
                $quiz = $this->quiz('forces', 3);
                $this->attempt($quiz, 0, 3);
                $DB->insert_record('quiz_overrides', (object) ['quiz' => $quiz->id, 'groupid' => $group, 'timeclose' => 0]);
            }
            $reads[$number] = $this->reads('questions');
            $this->assertSame(['forces' => ['Forces', 1.0, $number === 1 ? 'low' : 'high']], $this->needs());
        }
        $this->assertSame($reads[1], $reads[10]);
        $this->assertSame($reads[1], $reads[30]);
        $this->assertLessThanOrEqual(10, $reads[30][0]);
    }

    /**
     * The same for main scales of CATQuiz, when it is installed.
     */
    public function test_queries_do_not_grow_with_the_main_scales(): void {
        global $DB;
        if (!catquiz_signals::is_available()) {
            $this->assertSame([], $this->needs(catquiz_signals::class));
            return;
        }
        $this->setAdminUser();
        $scale = fn (string $name, int $parent): int => (int) $DB->insert_record('local_catquiz_catscales', (object) [
            'name' => $name, 'parentid' => $parent, 'timecreated' => time(), 'timemodified' => time()]);
        [$reads, $made] = [[], 0];
        foreach ([1, 10, 30] as $number) {
            $this->setAdminUser();
            for (; $made < $number; $made++) {
                $root = $scale("Main $made", 0);
                $test = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $this->course->id,
                    'highestlevel' => 5, 'lowestlevel' => 1, 'startinglevel' => 2, 'minimumquestions' => 1,
                    'maximumquestions' => 2, 'standarderror' => 5]);
                $id = $DB->insert_record('local_catquiz_attempts', (object) ['userid' => $this->student->id,
                    'courseid' => $this->course->id, 'scaleid' => $root, 'attemptid' => $made + 1,
                    'component' => 'mod_adaptivequiz', 'instanceid' => $test->id, 'status' => 0, 'endtime' => time() - 100,
                    'timecreated' => time(), 'timemodified' => time()]);
                $DB->insert_record('local_catquiz_attemptscale', (object) ['catattemptid' => $id,
                    'userid' => $this->student->id, 'catscaleid' => $scale('Forces', $root), 'score' => -1.5,
                    'standarderror' => 0.4, 'n' => 10, 'fraction' => 0.4, 'isprimary' => 1, 'isvalid' => 1,
                    'resultsource' => 'current', 'validationstatus' => '', 'timecreated' => time()]);
            }
            $this->setUser($this->student);
            $reads[$number] = $this->reads('catquiz');
            $this->assertSame(['forces' => ['Forces', 0.82, 'high']], $this->needs(catquiz_signals::class));
        }
        $this->assertSame($reads[1], $reads[10]);
        $this->assertSame($reads[1], $reads[30]);
        $this->assertLessThanOrEqual(6, $reads[30][0]);
    }

    /**
     * Both sources stay off until the site switches them on; a certain need is named as such in the tip.
     */
    public function test_opt_in_and_reason(): void {
        $quiz = $this->quiz('forces', 8);
        $this->cmids['quiz'] = (int) $quiz->cmid;
        $this->attempt($quiz, 0, 8);
        $collect = fn () => (new signal_collector())->collect(
            (int) $this->course->id,
            (int) $this->student->id,
            array_values($this->cmids),
            time()
        );
        unset_config('learnersignals', 'local_coursectrl');
        $this->assertSame([], $collect());
        set_config('learnersignals', 'competency,badge,plugins', 'local_coursectrl');
        $this->assertSame([], $collect());
        set_config('learnersignals', 'questions', 'local_coursectrl');
        $this->assertSame([$this->cmids['forces']], array_keys($collect()));
        $overview = (new learner_service())->get_overview((int) $this->course->id, (int) $this->student->id);
        $this->assertSame('forces', $overview['tip']['name']);
        $this->assertSame([['code' => 'learning_need', 'value' => 1, 'label' => 'Forces']], $overview['tip']['reasons']);
        // Tags switched off on the site.
        set_config('usetags', 0);
        $this->assertSame([], $collect());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('catquiz_results')]
    /**
     * Rules for one result of CATQuiz.
     *
     * @dataProvider catquiz_results
     * @param float|null $score Ability.
     * @param float|null $error Standard error.
     * @param string $status Remarks of CATQuiz.
     * @param array|null $expected Rounded value and confidence.
     */
    public function test_need_of_a_scale(?float $score, ?float $error, string $status, ?array $expected): void {
        $need = catquiz_signals::need((object) ['score' => $score, 'standarderror' => $error, 'validationstatus' => $status], 0.0);
        $this->assertSame($expected, $need ? [round($need['value'], 2), $need['confidence']] : null);
    }

    /**
     * Data for test_need_of_a_scale().
     *
     * @return array[]
     */
    public static function catquiz_results(): array {
        return [
            'clearly below' => [-1.5, 0.4, '', [0.82, 'high']],
            'below, imprecise' => [-0.6, 0.5, 'not_primary', [0.65, 'low']],
            'within the error' => [-0.4, 0.5, '', null],
            'above' => [0.7, 0.2, '', null],
            'no standard error' => [-2.0, null, '', null],
            'no result' => [null, 0.3, '', null],
            'too imprecise for CATQuiz' => [-2.0, 0.9, 'se_max', null],
            'not to be shown' => [-2.0, 0.3, 'not_primary,reporting_disabled', null],
            'hidden' => [-2.0, 0.3, 'hidden', null],
        ];
    }

    /**
     * With CATQuiz installed: results it stored itself. Without it the source says nothing and breaks nothing.
     */
    public function test_catquiz_results_of_the_course(): void {
        global $DB;
        if (!catquiz_signals::is_available()) {
            $this->assertSame([], $this->needs(catquiz_signals::class));
            return;
        }
        $this->setAdminUser();
        $scale = fn (string $name, int $parent = 0): int => (int) $DB->insert_record('local_catquiz_catscales', (object) [
            'name' => $name, 'parentid' => $parent, 'timecreated' => time(), 'timemodified' => time()]);
        $root = $scale('Physics');
        $scales = ['forces' => $scale('FORCES', $root), 'energy' => $scale('Energy', $root)];
        $test = $this->getDataGenerator()->create_module('adaptivequiz', ['course' => $this->course->id,
            'highestlevel' => 5, 'lowestlevel' => 1, 'startinglevel' => 2, 'minimumquestions' => 1, 'maximumquestions' => 2,
            'standarderror' => 5]);
        // Classes of the optional plugin.
        $result = new \ReflectionClass('\\local_catquiz\\local\\result\\scale_result');
        $attempt = new \ReflectionClass('\\local_catquiz\\local\\result\\attempt_result');
        $repository = '\\local_catquiz\\local\\result\\attemptscale_repository';
        $store = function (
            int $userid,
            int $courseid,
            int $attemptid,
            int $endtime,
            array $results
        ) use (
            $root,
            $scales,
            $test,
            $result,
            $attempt,
            $repository
        ): void {
            global $DB;
            $id = (int) $DB->insert_record('local_catquiz_attempts', (object) ['userid' => $userid, 'courseid' => $courseid,
                'scaleid' => $root, 'attemptid' => $attemptid, 'component' => 'mod_adaptivequiz', 'instanceid' => $test->id,
                'status' => 0, 'endtime' => $endtime, 'timecreated' => $endtime, 'timemodified' => $endtime]);
            // Scale, score, error, number, fraction, measured now, valid, reportable, primary, valid result, reasons.
            $list = [];
            foreach ($results as $name => [$score, $error, $reasons]) {
                $list[$scales[$name]] = $result->newInstance(
                    $scales[$name],
                    $score,
                    $error,
                    10,
                    0.4,
                    true,
                    !$reasons,
                    true,
                    !$reasons,
                    !$reasons,
                    $reasons
                );
            }
            $repository::save_attempt_result($id, $userid, null, $attempt->newInstance($list));
        };
        $me = (int) $this->student->id;
        $here = (int) $this->course->id;
        $elsewhere = (int) $this->getDataGenerator()->create_course()->id;
        $other = (int) $this->getDataGenerator()->create_and_enrol($this->course, 'student')->id;
        $this->setUser($this->student);
        $store($other, $here, 1, time() - 500, ['forces' => [-2.0, 0.3, []]]);
        $store($me, $elsewhere, 2, time() - 400, ['forces' => [-2.0, 0.3, []]]);
        $store($me, $here, 3, 0, ['forces' => [-2.0, 0.3, []]]);
        $this->assertSame([], $this->needs(catquiz_signals::class), 'Not of others, other courses or running tests');
        $store($me, $here, 4, time() - 300, ['forces' => [-1.5, 0.4, []], 'energy' => [-2.0, 0.3, ['hidden']]]);
        $this->assertSame(['forces' => ['FORCES', 0.82, 'high']], $this->needs(catquiz_signals::class));
        // The threshold is a decision of the site.
        set_config('catquizthreshold', '-1.4', 'local_coursectrl');
        $this->assertSame([], $this->needs(catquiz_signals::class));
        set_config('catquizthreshold', '0', 'local_coursectrl');
        // A later test replaces the earlier result.
        $store($me, $here, 5, time() - 200, ['forces' => [0.5, 0.3, []], 'energy' => [-0.6, 0.5, ['not_primary']]]);
        $this->assertSame(['energy' => ['Energy', 0.65, 'low']], $this->needs(catquiz_signals::class));
        set_coursemodule_visible($test->cmid, 0);
        $this->assertSame([], $this->needs(catquiz_signals::class), 'The test is hidden from the learner');
    }
}
