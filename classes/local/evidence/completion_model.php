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
 * Course completion criteria and their aggregation, read through Moodle's completion API (#46).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\evidence;

/**
 * What a course requires for completion, and whether a learner profile can meet it.
 *
 * Criteria and aggregation come from core (completion_info::get_criteria() and
 * get_aggregation_method()), and the aggregation mirrors core's aggregate_completions():
 * activity, prerequisite-course and role criteria are combined per type with that type's
 * method, every other criterion stands alone, and the overall method combines the results.
 *
 * Each criterion is judged with three values: yes, no or unknown. Only activity criteria and
 * the course grade are examined; date, duration, self completion, unenrolment, role and other
 * courses stay unknown, so they never count as reachable. Whether a learner actually completed
 * the course is always core's record (course_completions); this model is hypothetical.
 */
final class completion_model {
    /** @var string Criterion or course can be met. */
    public const YES = 'yes';
    /** @var string Criterion or course cannot be met. */
    public const NO = 'no';
    /** @var string Not examined or not decidable. */
    public const UNKNOWN = 'unknown';

    /** @var int Core COMPLETION_CRITERIA_TYPE_ACTIVITY. */
    public const TYPE_ACTIVITY = 4;
    /** @var int Core COMPLETION_CRITERIA_TYPE_GRADE (course grade). */
    public const TYPE_GRADE = 6;
    /** @var int Core COMPLETION_CRITERIA_TYPE_ROLE. */
    public const TYPE_ROLE = 7;
    /** @var int Core COMPLETION_CRITERIA_TYPE_COURSE (prerequisite course). */
    public const TYPE_COURSE = 8;

    /** @var int Core COMPLETION_AGGREGATION_ALL. */
    public const ALL = 1;
    /** @var int Core COMPLETION_AGGREGATION_ANY. */
    public const ANY = 2;

    /**
     * Constructor.
     *
     * @param bool $enabled Completion tracking enabled for the course.
     * @param array $criteria List of ['id' => int, 'type' => int, 'cmid' => int, 'gradepass' => ?float].
     * @param int $overall Overall aggregation method.
     * @param array $typemethods Aggregation method by type (activity, course, role).
     * @param array|null $coursegrade Course grade item: itemid, gradepass, grademin, grademax, aggregation.
     */
    public function __construct(
        /** @var bool Completion tracking enabled. */
        public readonly bool $enabled,
        /** @var array Criteria. */
        public readonly array $criteria,
        /** @var int Overall method. */
        public readonly int $overall,
        /** @var array Methods by type. */
        public readonly array $typemethods,
        /** @var array|null Course grade item. */
        public readonly ?array $coursegrade
    ) {
    }

    /**
     * Load from core.
     *
     * @param int $courseid Course id.
     * @return self
     */
    public static function load(int $courseid): self {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');
        $course = $DB->get_record('course', ['id' => $courseid], 'id, enablecompletion', MUST_EXIST);
        $info = new \completion_info($course);
        $criteria = [];
        foreach ($info->get_criteria() as $crit) {
            $criteria[] = [
                'id' => (int) $crit->id,
                'type' => (int) $crit->criteriatype,
                'cmid' => (int) ($crit->moduleinstance ?? 0),
                'gradepass' => isset($crit->gradepass) && $crit->gradepass !== null ? (float) $crit->gradepass : null,
            ];
        }
        $methods = [];
        foreach ([self::TYPE_ACTIVITY, self::TYPE_COURSE, self::TYPE_ROLE] as $type) {
            $methods[$type] = (int) $info->get_aggregation_method($type);
        }
        // Not grade_item::fetch_course_item(): it creates a missing item, and reading must not write
        // (#51). Without an item the course grade is unknown.
        require_once($CFG->libdir . '/gradelib.php');
        $item = \grade_item::fetch(['courseid' => $courseid, 'itemtype' => 'course']);
        $coursegrade = null;
        if ($item) {
            $category = $item->get_item_category();
            $coursegrade = [
                'itemid' => (int) $item->id,
                'gradepass' => (float) $item->gradepass,
                'grademin' => (float) $item->grademin,
                'grademax' => (float) $item->grademax,
                'aggregation' => $category ? (int) $category->aggregation : 0,
            ];
        }
        return new self(
            (bool) $info->is_enabled(),
            $criteria,
            (int) $info->get_aggregation_method(),
            $methods,
            $coursegrade
        );
    }

    /**
     * Activity criteria as cmids.
     *
     * @return int[]
     */
    public function activity_cmids(): array {
        return array_values(array_unique(array_map(
            fn (array $c) => $c['cmid'],
            array_filter($this->criteria, fn (array $c) => $c['type'] === self::TYPE_ACTIVITY && $c['cmid'] > 0)
        )));
    }

    /**
     * Judge one criterion.
     *
     * @param array $criterion Criterion.
     * @param callable $activity function(int $cmid): string yes|no|unknown for an activity criterion.
     * @return string yes|no|unknown
     */
    public function judge(array $criterion, callable $activity): string {
        if ($criterion['type'] === self::TYPE_ACTIVITY) {
            return $criterion['cmid'] > 0 ? $activity($criterion['cmid']) : self::NO;
        }
        if ($criterion['type'] === self::TYPE_GRADE) {
            if ($this->coursegrade === null || $criterion['gradepass'] === null) {
                return self::UNKNOWN;
            }
            // Above the course maximum: impossible. Otherwise reaching it depends on grades: unknown.
            return $criterion['gradepass'] > $this->coursegrade['grademax'] ? self::NO : self::UNKNOWN;
        }
        return self::UNKNOWN;
    }

    /**
     * Whether a profile can complete the course, aggregated like core.
     *
     * @param callable $activity See judge().
     * @return array{value: string, criteria: array<int, string>}
     */
    public function evaluate(callable $activity): array {
        $judged = [];
        $pertype = [];
        $overall = [];
        foreach ($this->criteria as $criterion) {
            $value = $this->judge($criterion, $activity);
            $judged[$criterion['id']] = $value;
            if (isset($this->typemethods[$criterion['type']])) {
                $pertype[$criterion['type']][] = $value;
            } else {
                $overall[] = $value;
            }
        }
        foreach ($pertype as $type => $values) {
            $overall[] = self::aggregate($this->typemethods[$type], $values);
        }
        return ['value' => empty($overall) ? self::YES : self::aggregate($this->overall, $overall), 'criteria' => $judged];
    }

    /**
     * Three-valued ALL/ANY.
     *
     * @param int $method ALL or ANY.
     * @param string[] $values Values.
     * @return string
     */
    public static function aggregate(int $method, array $values): string {
        if ($method === self::ANY) {
            if (in_array(self::YES, $values, true)) {
                return self::YES;
            }
            return in_array(self::UNKNOWN, $values, true) ? self::UNKNOWN : self::NO;
        }
        if (in_array(self::NO, $values, true)) {
            return self::NO;
        }
        return in_array(self::UNKNOWN, $values, true) ? self::UNKNOWN : self::YES;
    }

    /**
     * Criterion types that were not examined (for the explanation of an unknown result).
     *
     * @return int[]
     */
    public function unexamined_types(): array {
        $types = [];
        foreach ($this->criteria as $criterion) {
            if (!in_array($criterion['type'], [self::TYPE_ACTIVITY, self::TYPE_GRADE], true)) {
                $types[$criterion['type']] = $criterion['type'];
            }
        }
        return array_values($types);
    }
}
