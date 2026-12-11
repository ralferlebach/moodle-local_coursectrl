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
 * Contract test: amd/src/delta_input.js against the shared delta vectors (#43).
 *
 * Run with: node --test tests/js/
 * The PHP side runs the same vectors in tests/local/shift/shift_plan_test.php.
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


const deltaInput = loadAmd('amd/src/delta_input.js');
const vectors = JSON.parse(fs.readFileSync(path.join(root, 'tests/fixtures/delta_input_vectors.json'), 'utf8'));

for (const [index, c] of vectors.cases.entries()) {
    test(`vector ${index}: ${JSON.stringify([c.days, c.hours, c.minutes])}`, () => {
        assert.equal(deltaInput.parse(c.days, c.hours, c.minutes), c.seconds);
    });
}

test('a number input with bad input is invalid, not zero', () => {
    const bad = {value: '', validity: {badInput: true}};
    assert.equal(deltaInput.fromInputs(bad, null, null), null);
    assert.equal(deltaInput.fromInputs({value: '3', validity: {badInput: false}}, null, null), 259200);
});
