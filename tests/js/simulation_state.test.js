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
 * Contract test: amd/src/simulation_state.js against the shared golden vectors.
 *
 * Run with: node --test tests/js/
 * The PHP side runs the same vectors in tests/local/simulation/simulation_state_model_test.php.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');

/**
 * Load an AMD module without RequireJS: the module calls define([], factory).
 *
 * @param {string} file Path relative to the plugin root.
 * @returns {object} Module export.
 */
function loadAmd(file) {
    let exported = null;
    const define = (deps, factory) => {
        exported = factory();
    };
    // Same realm as the assertions, so deepStrictEqual compares plain objects.
    const run = vm.runInThisContext('(function(define) {' + fs.readFileSync(path.join(root, file), 'utf8') + '\n})', {
        filename: file,
    });
    run(define);
    return exported;
}

const model = loadAmd('amd/src/simulation_state.js');
const vectors = JSON.parse(fs.readFileSync(path.join(root, 'tests/fixtures/simulation_state_vectors.json'), 'utf8'));

test('contract version matches the fixture', () => {
    assert.equal(model.VERSION, vectors.version);
});

for (const seq of vectors.sequences) {
    test('sequence: ' + seq.name, () => {
        const meta = vectors.meta[seq.meta];
        let state = seq.initial || model.emptyState();
        seq.steps.forEach((step, i) => {
            const result = model.applyAction(state, step.field, step.value, meta);
            assert.deepEqual(result.state, step.state, 'state after step ' + (i + 1));
            assert.deepEqual(result.changes, step.changes, 'changes after step ' + (i + 1));
            // Every state produced by a user action is already consistent.
            assert.deepEqual(model.normalise(result.state, meta).conflicts, [], 'normalised after step ' + (i + 1));
            state = result.state;
        });
    });
}

for (const vec of vectors.normalise) {
    test('normalise: ' + vec.name, () => {
        const meta = vectors.meta[vec.meta];
        const result = model.normalise(vec.input, meta);
        assert.deepEqual(result.state, vec.state);
        assert.deepEqual(result.conflicts, vec.conflicts);
        // Idempotent.
        assert.deepEqual(model.normalise(result.state, meta), {state: vec.state, conflicts: []});
    });
}

test('completion state mapping', () => {
    for (const vec of vectors.completion_state) {
        assert.equal(model.completionState(vec.state, vectors.meta[vec.meta]), vec.expected, JSON.stringify(vec));
    }
});

test('grade parsing', () => {
    for (const vec of vectors.parse_grade) {
        assert.deepEqual(
            model.parseGrade(vec.raw),
            {valid: vec.valid, value: vec.value, clamped: vec.clamped},
            JSON.stringify(vec.raw)
        );
    }
});
