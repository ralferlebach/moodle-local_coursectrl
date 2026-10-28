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
 * Pure state model for one simulated activity (completion, pass, grade).
 *
 * Mirror of \local_coursectrl\local\simulation\simulation_state_model (contract version 2).
 * Both implementations are verified against tests/fixtures/simulation_state_vectors.json.
 * The module has no DOM access, so it can be tested with plain Node.
 *
 * @module     local_coursectrl/simulation_state
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define([], function() {

    var VERSION = 2;

    /**
     * Round to one decimal place like PHP round($x, 1).
     *
     * @param {number} value Value.
     * @return {number} Rounded value.
     */
    var round1 = function(value) {
        return Math.round(value * 10) / 10;
    };

    /**
     * Clamp a grade to 0..100 and round it.
     *
     * @param {number} value Value.
     * @return {number} Clamped value.
     */
    var clampGrade = function(value) {
        return round1(Math.max(0, Math.min(100, value)));
    };

    /**
     * Fill missing meta keys with safe defaults.
     *
     * @param {object} meta Raw meta.
     * @return {object} Complete meta.
     */
    var normaliseMeta = function(meta) {
        meta = meta || {};
        var gradepass = parseFloat(meta.gradepass_pct || 0);
        var haspass = !!meta.has_pass_grade && gradepass > 0;
        // Keys follow the server-side meta contract (course_meta::meta_for()).
        return {
            'completion_enabled': !!meta.completion_enabled,
            'grade_enabled': !!meta.grade_enabled,
            'has_pass_grade': haspass,
            'gradepass_pct': haspass ? round1(gradepass) : 0,
            'requires_pass': haspass && !!meta.completion_enabled && !!meta.requires_pass,
        };
    };

    /**
     * Bring a state into canonical types.
     *
     * @param {object} state Raw state.
     * @return {{completed: boolean, passed: boolean, grade: (number|null)}} Canonical state.
     */
    var coerce = function(state) {
        state = state || {};
        var grade = state.grade === undefined || state.grade === null ? null : clampGrade(Number(state.grade));
        return {completed: !!state.completed, passed: !!state.passed, grade: grade};
    };

    /**
     * Parse a raw grade input. Empty means no grade (null), never 0.
     *
     * @param {*} raw Raw input.
     * @return {{valid: boolean, value: (number|null), clamped: boolean}} Parse result.
     */
    var parseGrade = function(raw) {
        if (raw === null || raw === undefined) {
            return {valid: true, value: null, clamped: false};
        }
        var str;
        if (typeof raw === 'number') {
            if (!isFinite(raw)) {
                return {valid: false, value: null, clamped: false};
            }
            str = String(raw);
        } else if (typeof raw === 'string') {
            str = raw.trim().replace(',', '.');
        } else {
            return {valid: false, value: null, clamped: false};
        }
        if (str === '') {
            return {valid: true, value: null, clamped: false};
        }
        if (!/^[+-]?(\d+(\.\d*)?|\.\d+)$/.test(str)) {
            return {valid: false, value: null, clamped: false};
        }
        var value = parseFloat(str);
        var clamped = Math.max(0, Math.min(100, value));
        return {valid: true, value: round1(clamped), clamped: clamped !== value};
    };

    /**
     * Set a field and record the change when the value actually differs.
     *
     * @param {object} state State, modified in place.
     * @param {Array} log Change list, modified in place.
     * @param {string} field Field name.
     * @param {*} value New value.
     * @param {string} rule Rule or conflict code.
     */
    var set = function(state, log, field, value, rule) {
        if (state[field] === value) {
            return;
        }
        log.push({field: field, from: state[field], to: value, rule: rule});
        state[field] = value;
    };

    /**
     * Let completion and grade follow a changed pass status.
     *
     * @param {object} state State, modified in place.
     * @param {Array} changes Change list, modified in place.
     * @param {object} meta Normalised meta.
     * @param {boolean} completion Whether completion follows as well.
     */
    var followPass = function(state, changes, meta, completion) {
        var pass = meta.gradepass_pct;
        if (state.passed) {
            if (meta.grade_enabled && (state.grade === null || state.grade < pass)) {
                set(state, changes, 'grade', pass, 'pass_sets_grade');
            }
        } else {
            if (state.grade !== null && state.grade >= pass) {
                set(state, changes, 'grade', null, 'unpass_clears_grade');
            }
            if (completion && meta.requires_pass && state.completed) {
                set(state, changes, 'completed', false, 'completion_follows_pass');
            }
        }
    };

    /**
     * Apply one deliberate user action and derive the linked fields.
     *
     * @param {object} state Current state.
     * @param {string} field 'completed', 'passed' or 'grade'.
     * @param {*} value New value.
     * @param {object} meta Activity meta.
     * @return {{state: object, changes: Array}} New state and follow-up changes.
     */
    var applyAction = function(state, field, value, meta) {
        meta = normaliseMeta(meta);
        state = coerce(state);
        var changes = [];
        var pass = meta.gradepass_pct;

        if (field === 'grade') {
            if (!meta.grade_enabled) {
                return {state: state, changes: []};
            }
            state.grade = value === null || value === undefined ? null : clampGrade(Number(value));
            if (meta.has_pass_grade) {
                var newPassed = state.grade !== null && state.grade >= pass;
                set(state, changes, 'passed', newPassed, 'grade_sets_pass');
                if (meta.requires_pass && !newPassed) {
                    set(state, changes, 'completed', false, 'completion_follows_pass');
                }
            }
        } else if (field === 'passed') {
            if (!meta.has_pass_grade) {
                return {state: state, changes: []};
            }
            state.passed = !!value;
            followPass(state, changes, meta, true);
        } else if (field === 'completed') {
            if (!meta.completion_enabled) {
                return {state: state, changes: []};
            }
            state.completed = !!value;
            if (meta.requires_pass && state.completed && !state.passed) {
                set(state, changes, 'passed', true, 'completion_implies_pass');
                followPass(state, changes, meta, false);
            }
        }
        return {state: state, changes: changes};
    };

    /**
     * Normalise a final state (same result as the server, idempotent).
     *
     * @param {object} state Submitted state.
     * @param {object} meta Activity meta.
     * @return {{state: object, conflicts: Array}} Consistent state and resolved conflicts.
     */
    var normalise = function(state, meta) {
        meta = normaliseMeta(meta);
        state = coerce(state);
        var conflicts = [];
        var pass = meta.gradepass_pct;
        if (!meta.completion_enabled && state.completed) {
            set(state, conflicts, 'completed', false, 'field_not_configured');
        }
        if (!meta.has_pass_grade && state.passed) {
            set(state, conflicts, 'passed', false, 'field_not_configured');
        }
        if (!meta.grade_enabled && state.grade !== null) {
            set(state, conflicts, 'grade', null, 'field_not_configured');
        }
        if (meta.requires_pass && state.completed && !state.passed) {
            set(state, conflicts, 'completed', false, 'completion_requires_pass');
        }
        if (meta.has_pass_grade && meta.grade_enabled) {
            if (state.passed && state.grade === null) {
                set(state, conflicts, 'grade', pass, 'passed_without_grade');
            } else if (state.passed && state.grade < pass) {
                set(state, conflicts, 'grade', pass, 'passed_grade_below_threshold');
            } else if (!state.passed && state.grade !== null && state.grade >= pass) {
                set(state, conflicts, 'grade', null, 'unpassed_grade_above_threshold');
            }
        }
        return {state: state, conflicts: conflicts};
    };

    /**
     * Map a normalised state to a Moodle completion state.
     *
     * @param {object} state Normalised state.
     * @param {object} meta Activity meta.
     * @return {(number|null)} 0..3, or null when completion is not tracked.
     */
    var completionState = function(state, meta) {
        meta = normaliseMeta(meta);
        state = coerce(state);
        if (!meta.completion_enabled) {
            return null;
        }
        if (!state.completed) {
            return 0;
        }
        if (!meta.has_pass_grade) {
            return 1;
        }
        if (state.passed) {
            return 2;
        }
        return state.grade !== null ? 3 : 1;
    };

    return {
        VERSION: VERSION,
        emptyState: function() {
            return {completed: false, passed: false, grade: null};
        },
        meta: normaliseMeta,
        coerce: coerce,
        parseGrade: parseGrade,
        applyAction: applyAction,
        normalise: normalise,
        completionState: completionState,
    };
});
