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

namespace local_coursectrl\output;

use local_coursectrl\local\inventory\inventory_service;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\output\consistency_text::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\output\dashboard_page::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\output\checks_page::class)]
/**
 * Dashboard and consistency check name the same problems (#80).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \local_coursectrl\output\consistency_text
 * @covers \local_coursectrl\output\dashboard_page
 * @covers \local_coursectrl\output\checks_page
 */
final class findings_parity_test extends \advanced_testcase {
    /**
     * Numbers and lines of both pages.
     *
     * @param \stdClass $course Course.
     * @return array[] dashboard and checks, each with numbers by severity and sorted lines.
     */
    private function pages(\stdClass $course): array {
        global $PAGE;
        $output = $PAGE->get_renderer('core');
        $course = get_course($course->id);
        $snapshot = (new inventory_service())->build_for_course((int) $course->id);
        $dashboard = (new dashboard_page($snapshot))->export_for_template($output);
        $checks = (new checks_page($course))->export_for_template($output)['consistency'];
        $lines = [];
        foreach (['errorrows', 'warningrows', 'noticerows'] as $key) {
            foreach ($dashboard[$key] as $row) {
                $lines[] = $row['cmname'] . ' | ' . $row['message'];
            }
        }
        $expected = array_map(
            fn ($item) => $item['cmname'] . ' | ' . $item['headline'] . ($item['hasdetail'] ? ': ' . $item['detail'] : ''),
            $checks['items']
        );
        sort($lines);
        sort($expected);
        return [
            'dashboard' => [$dashboard['errorcount'], $dashboard['warningcount'], $dashboard['noticecount'], $lines],
            'checks' => [$checks['errorcount'], $checks['warningcount'], $checks['noticecount'], $expected],
        ];
    }

    /**
     * Courses with one kind of problem each.
     *
     * @return array[] name of the setup, headline that must appear
     */
    public static function problem_provider(): array {
        return [
            'deadline after the end of the course' => ['afterend', 'consistency_headline_r0_after_end'],
            'date before the start of the course' => ['beforestart', 'consistency_headline_r0_before_start'],
            'deadline has passed' => ['past', 'consistency_headline_r0_deadline_past'],
            'hidden activity' => ['hidden', 'consistency_headline_r1_hidden'],
            'deleted group' => ['group', 'consistency_headline_dangling_group'],
            'deleted prerequisite' => ['dangling', 'consistency_headline_dangling_dep'],
            'prerequisite without completion' => ['impossible', 'consistency_headline_impossible_dep'],
            'circular prerequisites' => ['circular', 'consistency_headline_circular_dep'],
            'start after end' => ['order', 'consistency_headline_temporal_conflict'],
            'check of the activity type' => ['adapter', 'check_assign_cutoff_before_due'],
        ];
    }

    /**
     * Every kind of problem appears on both pages with the same words, number and severity.
     *
     * @dataProvider problem_provider
     * @param string $kind Setup.
     * @param string $headline Language string that must appear.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('problem_provider')]
    public function test_both_pages_name_the_same_problems(string $kind, string $headline): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablecompletion', 1);
        set_config('dashboard_warning_cap', 50, 'local_coursectrl');
        $now = time();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['enablecompletion' => 1, 'startdate' => $now - 30 * DAYSECS,
            'enddate' => $now + 30 * DAYSECS]);
        $make = fn (string $name, array $extra = []) => $generator->create_module(
            'assign',
            $extra + ['course' => $course->id, 'name' => $name, 'duedate' => $now + DAYSECS]
        );
        $requires = fn (int $cmid) => json_encode(['op' => '&', 'c' => [['type' => 'completion', 'cm' => $cmid, 'e' => 1]],
            'showc' => [true]]);
        $one = $make('One', match ($kind) {
            'afterend' => ['duedate' => $now + 60 * DAYSECS],
            'beforestart' => ['allowsubmissionsfromdate' => $now - 60 * DAYSECS],
            'past' => ['duedate' => $now - DAYSECS, 'completion' => COMPLETION_TRACKING_MANUAL],
            'hidden' => ['visible' => 0],
            'group' => ['availability' => '{"op":"&","c":[{"type":"group","id":999999}],"showc":[true]}'],
            'dangling' => ['availability' => $requires(999999)],
            'order' => ['allowsubmissionsfromdate' => $now + 5 * DAYSECS],
            'adapter' => ['cutoffdate' => $now + HOURSECS],
            'circular' => ['completion' => COMPLETION_TRACKING_MANUAL],
            default => [],
        });
        if ($kind === 'impossible' || $kind === 'circular') {
            $two = $make('Two', ['availability' => $requires((int) $one->cmid), 'completion' => $kind === 'circular' ? 1 : 0]);
            if ($kind === 'circular') {
                $DB->set_field('course_modules', 'availability', $requires((int) $two->cmid), ['id' => $one->cmid]);
                rebuild_course_cache($course->id, true);
            }
        }
        if ($kind === 'hidden') {
            set_config('r1_mode', 'all', 'local_coursectrl');
        }
        $pages = $this->pages($course);
        $this->assertSame($pages['checks'], $pages['dashboard']);
        $this->assertStringContainsString(get_string($headline, 'local_coursectrl'), implode("\n", $pages['dashboard'][3]));
    }

    /**
     * A finding nobody wrote words for is shown with its type, never dropped.
     */
    public function test_unknown_finding_is_not_swallowed(): void {
        $this->assertSame('something_new', consistency_text::summary(['type' => 'something_new'], (object) ['id' => 1], null));
    }

    /**
     * The number of queries of the dashboard does not grow with the activities.
     */
    public function test_number_of_queries_does_not_depend_on_the_activities(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $output = $PAGE->get_renderer('core');
        $add = function (int $number) use ($course): void {
            for ($i = 0; $i < $number; $i++) {
                $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'duedate' => time() + DAYSECS]);
            }
        };
        $count = function () use ($course, $output): int {
            global $DB;
            $snapshot = (new inventory_service())->build_for_course((int) $course->id);
            (new dashboard_page($snapshot))->export_for_template($output);
            $before = $DB->perf_get_reads();
            (new dashboard_page($snapshot))->export_for_template($output);
            return $DB->perf_get_reads() - $before;
        };
        $add(3);
        $few = $count();
        $add(20);
        $this->assertLessThanOrEqual($few + 2, $count());
    }
}
