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
 * Collects the signals of all providers (Learn Tip #5).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\learner;

use local_coursectrl\local\contract\learner_signal_provider;
use local_coursectrl\local\error_policy;
use local_coursectrl\local\learner\signals\badge_signals;
use local_coursectrl\local\learner\signals\catquiz_signals;
use local_coursectrl\local\learner\signals\competency_signals;
use local_coursectrl\local\learner\signals\question_signals;

/**
 * One faulty or missing provider never costs the learner the tip.
 */
final class signal_collector {
    /** @var string[] Providers of this plugin: setting value => class. */
    public const OWN = ['competency' => competency_signals::class, 'badge' => badge_signals::class,
        'questions' => question_signals::class, 'catquiz' => catquiz_signals::class];

    /** @var string[] Sources that draw on results of single learners: only after the site has switched them on. */
    public const OPT_IN = ['questions', 'catquiz'];

    /** @var string[]|null Provider classes, null = as configured. */
    private ?array $classes;

    /**
     * Constructor.
     *
     * @param string[]|null $classes Provider classes (tests).
     */
    public function __construct(?array $classes = null) {
        $this->classes = $classes;
    }

    /**
     * Providers switched on for this site.
     *
     * @return string[] Class names.
     */
    private function get_classes(): array {
        if ($this->classes !== null) {
            return $this->classes;
        }
        $setting = get_config('local_coursectrl', 'learnersignals');
        $enabled = $setting === false
            ? array_merge(array_diff(array_keys(self::OWN), self::OPT_IN), ['plugins'])
            : explode(',', (string) $setting);
        $classes = array_values(array_intersect_key(self::OWN, array_flip($enabled)));
        if (in_array('plugins', $enabled, true)) {
            foreach (get_plugins_with_function('coursectrl_learner_signals') as $plugins) {
                foreach ($plugins as $function) {
                    try {
                        $classes = array_merge($classes, array_map('strval', (array) $function()));
                    } catch (\Throwable $e) {
                        self::report($function, $e);
                    }
                }
            }
        }
        return $classes;
    }

    /**
     * Checked signals by activity.
     *
     * @param int $courseid Course.
     * @param int $userid Learner.
     * @param int[] $cmids Activities the learner can see.
     * @param int $now Time base.
     * @return array[] cmid => list of signals (type, label, value, confidence, goalid, requires).
     */
    public function collect(int $courseid, int $userid, array $cmids, int $now): array {
        $result = [];
        $allowed = array_flip($cmids);
        foreach ($this->get_classes() as $class) {
            try {
                if (!is_subclass_of($class, learner_signal_provider::class)) {
                    throw new \coding_exception('Not a learner signal provider');
                }
                if (!$class::is_available()) {
                    continue;
                }
                foreach ((new $class())->get_signals($courseid, $userid, $cmids, $now) as $signal) {
                    $signal = self::check($signal);
                    if ($signal !== null && isset($allowed[$signal['cmid']])) {
                        $result[$signal['cmid']][] = $signal;
                    }
                }
            } catch (\Throwable $e) {
                if (error_policy::is_critical($e)) {
                    throw $e;
                }
                self::report($class, $e);
            }
        }
        return $result;
    }

    /**
     * One signal in its defined form, null when it does not fulfil the contract.
     *
     * @param mixed $signal Signal of a provider.
     * @return array|null
     */
    private static function check($signal): ?array {
        $types = [learner_signal_provider::TYPE_GOAL, learner_signal_provider::TYPE_NEED,
            learner_signal_provider::TYPE_MILESTONE];
        if (!is_array($signal) || !is_int($signal['cmid'] ?? null) || !in_array($signal['type'] ?? '', $types, true)) {
            return null;
        }
        $value = $signal['value'] ?? 1.0;
        return [
            'cmid' => $signal['cmid'],
            'type' => $signal['type'],
            'label' => clean_param((string) ($signal['label'] ?? ''), PARAM_TEXT),
            'value' => is_numeric($value) ? max(0.0, min(1.0, (float) $value)) : 0.0,
            'confidence' => ($signal['confidence'] ?? '') === 'high' ? 'high' : 'low',
            'goalid' => (int) ($signal['goalid'] ?? 0),
            'requires' => array_values(array_filter((array) ($signal['requires'] ?? []), 'is_int')),
        ];
    }

    /**
     * Report a faulty provider without personal data.
     *
     * @param string $source Class or function.
     * @param \Throwable $e Error.
     */
    private static function report(string $source, \Throwable $e): void {
        debugging('local_coursectrl learner signals of ' . $source . ' left out: ' . error_policy::describe($e), DEBUG_DEVELOPER);
    }
}
