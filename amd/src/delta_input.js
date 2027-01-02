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
 * Strict parser for the day/hour/minute fields of the shift forms (Local #43).
 *
 * Mirror of \local_coursectrl\local\shift\shift_plan::parse_delta_parts(): the raw string of
 * every field is checked against the integer grammar before any numeric conversion, so
 * "1.5", "1e2", "+1", " 1" or "1\n" never become another number. Both sides are verified
 * against tests/fixtures/delta_input_vectors.json. No DOM access except reading values.
 *
 * @module     local_coursectrl/delta_input
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define([], function() {

    /** Whole string: optional minus, 0 or digits without leading zero (at most 7). No m flag. */
    var GRAMMAR = /^-?(?:0|[1-9][0-9]{0,6})$/;
    var MAX_DELTA = 3650 * 86400;

    /**
     * Seconds of one raw part, or null when the raw text is not a whole number.
     *
     * @param {string} raw Raw field text.
     * @param {number} unit Seconds per unit.
     * @returns {number|null}
     */
    var part = function(raw, unit) {
        if (raw === '' || raw === undefined || raw === null) {
            return 0;
        }
        if (typeof raw !== 'string' || raw.indexOf('\n') !== -1 || !GRAMMAR.test(raw)) {
            return null;
        }
        return Number(raw) * unit;
    };

    /**
     * Parse raw days, hours and minutes into seconds.
     *
     * @param {string} days Raw days.
     * @param {string} hours Raw hours.
     * @param {string} minutes Raw minutes.
     * @returns {number|null} Seconds, or null when a part is invalid or the sum is out of range.
     */
    var parse = function(days, hours, minutes) {
        var total = 0;
        var parts = [[days, 86400], [hours, 3600], [minutes, 60]];
        for (var i = 0; i < parts.length; i++) {
            var seconds = part(parts[i][0], parts[i][1]);
            if (seconds === null) {
                return null;
            }
            total += seconds;
        }
        if (total > MAX_DELTA || total < -MAX_DELTA) {
            return null;
        }
        return total === 0 ? 0 : total;
    };

    /**
     * Raw text of one input; a number input with unparseable text is reported as invalid.
     *
     * @param {HTMLInputElement|null} el Input element.
     * @returns {string|null} Raw value, '' when absent, null when the browser flags bad input.
     */
    var raw = function(el) {
        if (!el) {
            return '';
        }
        if (el.validity && el.validity.badInput) {
            return null;
        }
        return el.value;
    };

    /**
     * Parse three input elements.
     *
     * @param {HTMLInputElement|null} daysEl Days input.
     * @param {HTMLInputElement|null} hoursEl Hours input.
     * @param {HTMLInputElement|null} minutesEl Minutes input.
     * @returns {number|null}
     */
    var fromInputs = function(daysEl, hoursEl, minutesEl) {
        var values = [raw(daysEl), raw(hoursEl), raw(minutesEl)];
        if (values.indexOf(null) !== -1) {
            return null;
        }
        return parse(values[0], values[1], values[2]);
    };

    /**
     * Whole days of a days input: calendar-day shifts apply them before hours and minutes (#44).
     *
     * @param {HTMLInputElement|null} daysEl Days input.
     * @returns {number|null}
     */
    var daysFromInput = function(daysEl) {
        var value = raw(daysEl);
        var days = value === null ? null : part(value, 1);
        return days === 0 ? 0 : days;
    };

    return {parse: parse, fromInputs: fromInputs, daysFromInput: daysFromInput};
});
