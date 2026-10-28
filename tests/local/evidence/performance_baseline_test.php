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

use local_coursectrl\local\analysis\evidence_findings;
use local_coursectrl\local\simulation\learner_state;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\evidence\activity_evidence_graph_service::class)]
/**
 * Performance baseline of the evidence graph (issue #70 DoD): 20 and 100 activities always,
 * 500 activities when LOCAL_COURSECTRL_PERF=1 is set. Results are printed for docs/evidence-graph.md.
 *
 * @package    local_coursectrl
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_coursectrl\local\evidence\activity_evidence_graph_service
 */
final class performance_baseline_test extends \advanced_testcase {
    /**
     * Sizes to measure.
     *
     * @return array
     */
    public static function sizes_provider(): array {
        $sizes = [[20, 5.0], [100, 20.0]];
        if (getenv('LOCAL_COURSECTRL_PERF')) {
            $sizes[] = [500, 120.0];
        }
        return array_combine(array_map(fn($s) => $s[0] . ' activities', $sizes), $sizes);
    }

    /**
     * Build a course with chains, dates and groups, then time the graph and the deep analysis.
     *
     * @dataProvider sizes_provider
     * @param int $count Number of activities.
     * @param float $limit Upper bound in seconds for graph plus analysis.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sizes_provider')]
    public function test_baseline(int $count, float $limit): void {
        global $DB;
        $this->resetAfterTest();
        $gen = $this->getDataGenerator();
        $course = $gen->create_course(['enablecompletion' => 1, 'numsections' => 10]);
        $groups = [(int) $gen->create_group(['courseid' => $course->id])->id,
            (int) $gen->create_group(['courseid' => $course->id])->id];
        $previous = null;
        $now = time();
        $records = [];
        for ($i = 0; $i < $count; $i++) {
            $cmid = (int) $gen->create_module('page', ['course' => $course->id, 'name' => 'P' . $i,
                'section' => $i % 10, 'completion' => COMPLETION_TRACKING_MANUAL])->cmid;
            $conditions = [];
            if ($previous !== null && $i % 3 !== 0) {
                $conditions[] = ['type' => 'completion', 'cm' => $previous, 'e' => 1];
            }
            if ($i % 7 === 0) {
                $conditions[] = ['type' => 'date', 'd' => '>=', 't' => $now + $i * HOURSECS];
            }
            if ($i % 11 === 0) {
                $conditions[] = ['type' => 'group', 'id' => $groups[$i % 2]];
            }
            if ($conditions) {
                $records[$cmid] = json_encode(['op' => '&', 'c' => $conditions,
                    'showc' => array_fill(0, count($conditions), true)]);
            }
            $previous = $cmid;
        }
        foreach ($records as $cmid => $json) {
            $DB->set_field('course_modules', 'availability', $json, ['id' => $cmid]);
        }
        rebuild_course_cache((int) $course->id, true);

        $start = microtime(true);
        $structure = course_structure::load((int) $course->id);
        $loaded = microtime(true);
        $graph = (new activity_evidence_graph_service($structure))->build(
            new hypothetical_profile_context($structure, new learner_state($now, [], [$groups[0]]))
        );
        $built = microtime(true);
        $analysis = (new evidence_findings($structure))->analyse([
            ['groupids' => [], 'label' => 'none'],
            ['groupids' => [$groups[0]], 'label' => 'g1'],
            ['groupids' => [$groups[1]], 'label' => 'g2'],
        ], false, $now);
        $analysed = microtime(true);

        $this->assertCount($count, $graph->nodes());
        $this->assertSame(3, $analysis['coverage']['profiles']);
        $this->assertLessThan($limit, $analysed - $start);
        fwrite(STDERR, sprintf(
            "\n[baseline] %d activities: structure %.3fs, graph %.3fs, deep analysis (3 profiles) %.3fs\n",
            $count,
            $loaded - $start,
            $built - $loaded,
            $analysed - $built
        ));
    }
}
