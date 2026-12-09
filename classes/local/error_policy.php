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

namespace local_coursectrl\local;

/**
 * How optional parts treat errors (Local #73, #76).
 *
 * Optional enrichments (calendar providers, text hits, inventory sections) degrade on their
 * own. Errors that concern login, permissions, the course itself or failed writes are never
 * turned into empty data: they propagate. Diagnostics name the error class and code only,
 * because messages can carry SQL, URLs with keys, paths or personal data.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class error_policy {
    /** @var string[] Error codes of moodle_exception that concern access or the course. */
    private const CRITICAL_CODES = ['accessdenied', 'nopermissions', 'requireloginerror', 'invalidsesskey',
        'invalidcourseid', 'invalidcourse', 'coursehidden'];

    /**
     * Whether an error must propagate instead of degrading an optional part.
     *
     * @param \Throwable $e Error.
     * @return bool
     */
    public static function is_critical(\Throwable $e): bool {
        if (
            $e instanceof \required_capability_exception
            || $e instanceof \require_login_exception
            || $e instanceof \dml_write_exception
            || $e instanceof \dml_transaction_exception
        ) {
            return true;
        }
        return $e instanceof \moodle_exception && in_array($e->errorcode, self::CRITICAL_CODES, true);
    }

    /**
     * Data-minimal description of an error: class and, for Moodle exceptions, the error code.
     *
     * @param \Throwable $e Error.
     * @return string
     */
    public static function describe(\Throwable $e): string {
        return get_class($e) . ($e instanceof \moodle_exception ? ' (' . $e->errorcode . ')' : '');
    }
}
