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
 * Result contract of activity_adapter::restore_state().
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\contract;

/**
 * Binding result contract for restore_state() and its fail-closed normalisation.
 *
 * An adapter returns an array with a 'status' key:
 *
 *   - 'restored' (legacy alias 'ok'): the snapshot values were written; the
 *     array should carry 'cmid' and 'restored' (field => value written).
 *   - 'noop': the instance already holds the snapshot values; nothing written.
 *   - 'failed' (legacy alias 'error'): nothing usable was written; 'code' names
 *     the reason (invalid_snapshot, cmid_unresolved, no_restorable_fields, ...).
 *
 * Anything else - an empty array, a missing or unknown status - is treated as
 * failed. The rollback manager never counts a failed result as restored.
 */
final class restore_result {
    /** @var string Snapshot values were written. */
    public const RESTORED = 'restored';

    /** @var string Nothing to write, the instance already matches the snapshot. */
    public const NOOP = 'noop';

    /** @var string Restore failed; nothing usable was written. */
    public const FAILED = 'failed';

    /** @var array<string, string> Accepted raw status values and their normalised form. */
    private const MAP = [
        'restored' => self::RESTORED,
        'ok'       => self::RESTORED,
        'noop'     => self::NOOP,
        'failed'   => self::FAILED,
        'error'    => self::FAILED,
    ];

    /**
     * Normalise a raw restore_state() result.
     *
     * @param array $raw Raw adapter result.
     * @return array{status: string, code: string, message: string, restored: array}
     */
    public static function normalise(array $raw): array {
        $rawstatus = $raw['status'] ?? null;
        if ($raw === []) {
            return self::failed('restore_not_supported');
        }
        if (!is_string($rawstatus) || !isset(self::MAP[$rawstatus])) {
            return self::failed('unknown_restore_status', is_scalar($rawstatus) ? (string) $rawstatus : '');
        }
        $status = self::MAP[$rawstatus];
        $restored = isset($raw['restored']) && is_array($raw['restored']) ? $raw['restored'] : [];
        $code = isset($raw['code']) && is_string($raw['code']) ? $raw['code'] : '';
        if ($status === self::FAILED && $code === '') {
            $code = 'restore_failed';
        }
        return [
            'status'   => $status,
            'code'     => $code,
            'message'  => isset($raw['message']) && is_scalar($raw['message']) ? (string) $raw['message'] : '',
            'restored' => $restored,
        ];
    }

    /**
     * Build a failed result.
     *
     * @param string $code    Machine-readable reason.
     * @param string $message Optional detail.
     * @return array{status: string, code: string, message: string, restored: array}
     */
    public static function failed(string $code, string $message = ''): array {
        return ['status' => self::FAILED, 'code' => $code, 'message' => $message, 'restored' => []];
    }
}
