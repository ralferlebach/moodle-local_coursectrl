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
 * Topics of activities, given by tags (Learn Tip #5).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner\signals;

/**
 * The relation "this activity trains that topic" is a decision of the teacher: the activity carries a
 * tag with the name of the topic. Nothing is guessed from names or descriptions.
 */
final class topic_map {
    /**
     * Topics of activities.
     *
     * @param int[] $cmids Activities.
     * @return int[][] Topic (as compared) => cmids.
     */
    public static function activities(array $cmids): array {
        $topics = [];
        if ($cmids) {
            foreach (\core_tag_tag::get_items_tags('core', 'course_modules', $cmids) as $cmid => $tags) {
                foreach ($tags as $tag) {
                    $topics[self::key($tag->rawname)][] = (int) $cmid;
                }
            }
        }
        return $topics;
    }

    /**
     * Topics of questions.
     *
     * @param int[] $questionids Questions.
     * @return string[][] Question id => topic (as compared) => name of the tag.
     */
    public static function questions(array $questionids): array {
        $topics = [];
        if ($questionids) {
            foreach (\core_tag_tag::get_items_tags('core_question', 'question', $questionids) as $id => $tags) {
                foreach ($tags as $tag) {
                    $topics[(int) $id][self::key($tag->rawname)] = (string) $tag->rawname;
                }
            }
        }
        return $topics;
    }

    /**
     * Name in the form in which topics are compared: without regard to case and outer spaces.
     *
     * @param string $name Tag or name of a scale.
     * @return string
     */
    public static function key(string $name): string {
        return \core_text::strtolower(trim($name));
    }
}
