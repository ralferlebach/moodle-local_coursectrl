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
 * Contract test: the pinned plan and wall-clock helpers of amd/src/shift_workflow.js (#44).
 *
 * The PHP side of the wall-clock arithmetic is text_datetime_parser::shift_iso(), covered in
 * tests/local/shift/shift_mode_test.php with the same dates.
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


const workflow = loadAmd('amd/src/shift_workflow.js');

const iso = (date) => date.toISOString().slice(0, 16);

test('text dates shift as wall-clock time across both 2026 clock changes', () => {
    // Europe/Berlin changes on 29.03.2026 and 25.10.2026; the written time must not move.
    assert.equal(iso(workflow.shiftWallClock('2026-03-28T09:00', 86400)), '2026-03-29T09:00');
    assert.equal(iso(workflow.shiftWallClock('2026-10-24T09:00', 86400)), '2026-10-25T09:00');
    assert.equal(iso(workflow.shiftWallClock('2026-03-28', 7 * 86400)), '2026-04-04T00:00');
    assert.equal(iso(workflow.shiftWallClock('2026-03-29T09:00', -86400)), '2026-03-28T09:00');
    assert.equal(workflow.shiftWallClock('28.03.2026', 86400), null);
});

test('the pinned plan is taken from the preview payload only when complete', () => {
    const plan = workflow.planFromPreview({payloadjson: JSON.stringify({delta: 86400, shiftmode: 'calendar',
        timezone: 'Europe/Berlin', targets: []})});
    assert.deepEqual(plan, {delta: 86400, shiftmode: 'calendar', timezone: 'Europe/Berlin'});
    assert.equal(workflow.planFromPreview({payloadjson: JSON.stringify({delta: 86400})}), null);
    assert.equal(workflow.planFromPreview({payloadjson: '{'}), null);
    assert.equal(workflow.planFromPreview(null), null);
});

test('calendar days survive the round trip from the preview to the form fields', () => {
    const plan = workflow.planFromPreview({payloadjson: JSON.stringify({delta: 82800, shiftmode: 'calendar',
        timezone: 'Europe/Berlin', calendardays: 1})});
    assert.deepEqual(plan, {delta: 82800, shiftmode: 'calendar', timezone: 'Europe/Berlin', calendardays: 1});
    assert.deepEqual(workflow.deltaParts(plan), {days: 1, hours: -1, minutes: 0});
    assert.deepEqual(workflow.deltaParts({delta: 82800, calendardays: 0}), {days: 0, hours: 23, minutes: 0});
    assert.deepEqual(workflow.deltaParts({delta: 82800}), {days: 0, hours: 23, minutes: 0});
    assert.deepEqual(workflow.deltaParts({delta: -90060}), {days: -1, hours: -1, minutes: -1});
    assert.deepEqual(workflow.deltaParts({delta: 194400, calendardays: 1}), {days: 1, hours: 30, minutes: 0});
});
