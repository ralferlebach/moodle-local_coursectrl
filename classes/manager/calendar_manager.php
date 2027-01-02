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
 * Calendar manager for the Course Control Hub.
 *
 * Discovers all installed and enabled coursectrlcal_* subplugins, merges
 * their day-info results into one unified holiday map, and provides fast
 * lookup methods for use in calendar_grid_builder, gantt_dataset_builder
 * and the date-shifting preview pipeline.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\manager;

use local_coursectrl\local\error_policy;
use local_coursectrl\local\contract\abstract_calendar_provider;
use local_coursectrl\local\contract\calendar_provider;
use local_coursectrl\local\contract\provider_response_exception;

/**
 * Orchestrates calendar provider discovery and holiday data aggregation.
 */
class calendar_manager {
    /** @var calendar_provider[] Discovered and enabled providers. */
    private array $providers = [];

    /** @var bool Whether provider discovery has been run. */
    private bool $discovered = false;

    /** @var array<string, array[]> Merged holiday map, keyed by Y-m-d. */
    private array $cache = [];

    /** @var array<string, string[]> Components without an answer, per month (Local #59). */
    private array $gaps = [];

    /** @var array<string, string> Providers that failed in this request, with the error (Local #76). */
    private array $failures = [];

    /** @var int Longest range get_holidays_for_range() reads, in months (Local #75). */
    public const MAX_RANGE_MONTHS = 60;

    /**
     * Return all enabled providers.
     *
     * @return calendar_provider[]
     */
    public function get_providers(): array {
        $this->discover();
        return $this->providers;
    }

    /**
     * Return all holiday/free-period events for the given date range.
     *
     * Results are indexed by Y-m-d; each value is a list of event arrays
     * (keys: name, category, source). Days without events are not present.
     *
     * @param int $from Unix timestamp — range start (inclusive).
     * @param int $to   Unix timestamp — range end (inclusive).
     * @return array<string, array[]> Keyed by 'Y-m-d'.
     */
    public function get_holidays_for_range(int $from, int $to): array {
        $this->discover();
        if (empty($this->providers) || $to < $from) {
            return [];
        }
        // Every month queries each provider: never walk an unbounded range (Local #75).
        $limit = strtotime('+' . self::MAX_RANGE_MONTHS . ' months', $from) - 1;
        if ($to > $limit) {
            debugging(
                'local_coursectrl calendar_manager: range cut to ' . self::MAX_RANGE_MONTHS . ' months',
                DEBUG_DEVELOPER
            );
            $to = $limit;
        }

        $result = [];
        $startmonth = mktime(0, 0, 0, (int) date('n', $from), 1, (int) date('Y', $from));
        $endmonth = mktime(0, 0, 0, (int) date('n', $to), 1, (int) date('Y', $to));
        $current = $startmonth;

        while ($current <= $endmonth) {
            $year = (int) date('Y', $current);
            $month = (int) date('n', $current);
            $monthdata = $this->get_month($year, $month);
            foreach ($monthdata as $datekey => $events) {
                $ts = strtotime($datekey);
                if ($ts >= $from && $ts <= $to) {
                    if (!isset($result[$datekey])) {
                        $result[$datekey] = [];
                    }
                    $result[$datekey] = array_merge($result[$datekey], $events);
                }
            }
            $current = strtotime('+1 month', $current);
        }

        // Self-heal after cache-purge: if at least one provider is enabled
        // but the cache returns nothing for a non-trivial range, queue the
        // adhoc warmer so the next cron tick repopulates the cache.
        // Idempotent — reschedule_or_queue dedupes across requests, the
        // static guard dedupes within a request.
        if (empty($result) && $from < $to) {
            $this->maybe_queue_warmer();
        }

        return $result;
    }

    /**
     * Queue a one-shot warmer task at most once per PHP request.
     *
     * @return void
     */
    private function maybe_queue_warmer(): void {
        static $queued = false;
        if ($queued) {
            return;
        }
        $queued = true;
        try {
            \local_coursectrl\task\warm_calendar_cache_adhoc::queue();
        } catch (\Throwable $e) {
            debugging(
                'local_coursectrl maybe_queue_warmer failed: ' . error_policy::describe($e),
                DEBUG_DEVELOPER
            );
        }
    }

    /**
     * Check whether the given unix timestamp falls on a holiday or free period.
     *
     * @param int $timestamp Unix timestamp.
     * @return bool True if any enabled provider marks this day as a special day.
     */
    public function is_holiday(int $timestamp): bool {
        $datekey = date('Y-m-d', $timestamp);
        $year = (int) date('Y', $timestamp);
        $month = (int) date('n', $timestamp);
        $monthdata = $this->get_month($year, $month);
        return !empty($monthdata[$datekey]);
    }

    /**
     * Return holiday events for a specific day, or empty array.
     *
     * @param int $timestamp Unix timestamp of the day.
     * @return array[] List of event arrays, empty if not a special day.
     */
    public function get_events_for_day(int $timestamp): array {
        $datekey = date('Y-m-d', $timestamp);
        $year = (int) date('Y', $timestamp);
        $month = (int) date('n', $timestamp);
        $monthdata = $this->get_month($year, $month);
        return $monthdata[$datekey] ?? [];
    }

    /**
     * Events of one day and the providers that could not answer for its month (Local #59).
     *
     * @param string $date Date (Y-m-d).
     * @return array{events: array[], unanswered: string[], sources: string[]}
     */
    public function get_day(string $date): array {
        $this->discover();
        [$year, $month] = array_map('intval', explode('-', $date));
        $data = $this->get_month($year, $month);
        return [
            'events' => $data[$date] ?? [],
            'unanswered' => array_values(array_unique($this->gaps["{$year}_{$month}"] ?? [])),
            'sources' => array_map(fn ($provider) => self::component_of(get_class($provider)), $this->providers),
        ];
    }

    /**
     * Get merged data for a full month from all providers.
     *
     * Uses an in-request cache to avoid duplicate provider calls.
     *
     * @param int $year  Year.
     * @param int $month Month (1-12).
     * @return array<string, array[]>
     */
    private function get_month(int $year, int $month): array {
        $cachekey = "{$year}_{$month}";
        if (isset($this->cache[$cachekey])) {
            return $this->cache[$cachekey];
        }
        $merged = [];
        foreach ($this->providers as $provider) {
            try {
                $data = $provider->get_day_info($year, $month);
                // An unusable HTTP answer is not thrown; the provider keeps it as a typed failure.
                $failure = $provider instanceof abstract_calendar_provider ? $provider->take_failure() : null;
                if ($failure !== null) {
                    $this->record_failure(get_class($provider), $failure, sprintf('%04d-%02d', $year, $month));
                }
                if ($provider instanceof abstract_calendar_provider && $provider->take_unanswered()) {
                    $this->gaps[$cachekey][] = self::component_of(get_class($provider));
                }
                foreach ($data as $datekey => $events) {
                    if (!isset($merged[$datekey])) {
                        $merged[$datekey] = [];
                    }
                    $merged[$datekey] = array_merge($merged[$datekey], $events);
                }
            } catch (\Throwable $e) {
                // Login, permission and course errors are never hidden behind a calendar gap (#76, AK5).
                if (error_policy::is_critical($e)) {
                    throw $e;
                }
                // Keep the other providers' data, but report the gap instead of hiding it.
                $this->record_failure(get_class($provider), $e, sprintf('%04d-%02d', $year, $month));
                $this->gaps[$cachekey][] = self::component_of(get_class($provider));
                continue;
            }
        }
        $this->cache[$cachekey] = $merged;
        return $merged;
    }

    /**
     * Discover all installed coursectrlcal_* subplugins and instantiate enabled ones.
     */
    private function discover(): void {
        if ($this->discovered) {
            return;
        }
        $this->discovered = true;
        $pluginlist = \core_component::get_plugin_list('coursectrlcal');
        if (!is_array($pluginlist)) {
            return;
        }
        foreach ($pluginlist as $name => $path) {
            $classname = "coursectrlcal_{$name}\\provider";
            if (!class_exists($classname)) {
                continue;
            }
            try {
                $provider = new $classname();
                if (
                    $provider instanceof calendar_provider
                    && $provider->is_enabled()
                    && $provider->is_available()
                ) {
                    $this->providers[] = $provider;
                }
            } catch (\Throwable $e) {
                if (error_policy::is_critical($e)) {
                    throw $e;
                }
                $this->record_failure($classname, $e, 'discovery');
                continue;
            }
        }
    }

    /**
     * Providers that failed in this request.
     *
     * @return array<string, string> Error class (and code) keyed by provider class.
     */
    public function get_failures(): array {
        return $this->failures;
    }

    /**
     * Component of a provider class (its first namespace level).
     *
     * @param string $class Class name.
     * @return string
     */
    private static function component_of(string $class): string {
        return explode('\\', ltrim($class, '\\'))[0];
    }

    /**
     * Remember and report a failing provider (Local #76, AK1).
     *
     * The diagnosis names the provider component, the error class/code and the period. The
     * error message is left out: it can contain URLs with keys, paths or personal data.
     *
     * @param string $class Provider class.
     * @param \Throwable $e Error.
     * @param string $period Month (YYYY-MM) or "discovery".
     */
    private function record_failure(string $class, \Throwable $e, string $period): void {
        $component = self::component_of($class);
        if (!isset($this->failures[$class])) {
            debugging(
                'local_coursectrl calendar provider ' . $component . ' failed for ' . $period . ': '
                    . error_policy::describe($e) . ($e instanceof provider_response_exception ? ' ' . $e->detail : ''),
                DEBUG_DEVELOPER
            );
        }
        $this->failures[$class] = error_policy::describe($e);
        if ($e instanceof provider_response_exception) {
            $this->failures[$class] .= ' ' . $e->detail;
        }
    }
}
