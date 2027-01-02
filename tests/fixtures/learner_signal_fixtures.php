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
 * Signal providers for the contract tests (Learn Tip #5).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses

namespace local_coursectrl\local\learner;

defined('MOODLE_INTERNAL') || die();

use local_coursectrl\local\contract\learner_signal_provider;

/**
 * Provider that reports an uncertain learning need, an unknown activity and a malformed signal.
 */
final class learner_need_signals implements learner_signal_provider {
    /** @var int Activity. */
    public static int $cmid = 0;

    /**
     * Available.
     *
     * @return bool
     */
    public static function is_available(): bool {
        return true;
    }

    /**
     * Signals.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param int[] $cmids Activities.
     * @param int $now Time base.
     * @return array[]
     */
    public function get_signals(int $courseid, int $userid, array $cmids, int $now): array {
        return [
            ['cmid' => self::$cmid, 'type' => self::TYPE_NEED, 'value' => 7, 'label' => '<b>CAT</b> level',
                'confidence' => 'maybe'],
            ['cmid' => 987654, 'type' => self::TYPE_NEED, 'value' => 1],
            ['cmid' => (string) self::$cmid, 'type' => self::TYPE_NEED],
            ['cmid' => self::$cmid, 'type' => 'open_the_activity'],
        ];
    }
}

/**
 * Provider that fails.
 */
final class learner_faulty_signals implements learner_signal_provider {
    /**
     * Available.
     *
     * @return bool
     */
    public static function is_available(): bool {
        return true;
    }

    /**
     * Fails.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param int[] $cmids Activities.
     * @param int $now Time base.
     * @return array[]
     */
    public function get_signals(int $courseid, int $userid, array $cmids, int $now): array {
        throw new \RuntimeException('Service not reachable');
    }
}

/**
 * Provider whose plugin is not there.
 */
final class learner_absent_signals implements learner_signal_provider {
    /**
     * Not available.
     *
     * @return bool
     */
    public static function is_available(): bool {
        return false;
    }

    /**
     * Must not be called.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param int[] $cmids Activities.
     * @param int $now Time base.
     * @return array[]
     */
    public function get_signals(int $courseid, int $userid, array $cmids, int $now): array {
        throw new \coding_exception('Not available');
    }
}
