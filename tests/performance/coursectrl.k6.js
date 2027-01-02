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
/**
 * k6 baseline for CourseCtrl reads, preview and isolated writes (Local #52).
 *
 * Reads: dashboard, timeline, checks with a fresh deep analysis, the inventory and preview web
 * services as a teacher, and the learner service as a student, per course size. Every answer must
 * carry the content of its course (page marker, number of activities); status 200 alone is a
 * failure. Writes: shift and undo on the disposable course only, plus a
 * contention phase in which several users shift that course at once (course lock).
 * Server-side DB reads/writes and peak RAM come from Moodle's performance footer
 * ($CFG->perfdebug = 15, set by run.sh on the disposable site); web services have no footer, their
 * DB and RAM numbers are measured by probe.php. No thresholds: the numbers are a
 * reference measurement, not an SLA.
 *
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import http from 'k6/http';
import {check} from 'k6';
import {Trend, Rate, Counter} from 'k6/metrics';

const BASE = __ENV.COURSECTRL_BASE_URL;
const COURSES = JSON.parse(__ENV.COURSECTRL_PERF_COURSES || '{}');
const WRITECOURSE = __ENV.COURSECTRL_PERF_WRITECOURSE;
const WRITECMIDS = (__ENV.COURSECTRL_PERF_WRITECMIDS || '').split(',').filter((x) => x);
const VUS = parseInt(__ENV.COURSECTRL_PERF_VUS || '4', 10);
const ITERATIONS = parseInt(__ENV.COURSECTRL_PERF_ITERATIONS || '3', 10);

const dbReads = new Trend('coursectrl_db_reads');
const dbWrites = new Trend('coursectrl_db_writes');
const ramPeak = new Trend('coursectrl_ram_peak_mb');
const failures = new Rate('coursectrl_failed');
const lockRefusals = new Counter('coursectrl_lock_refusals');

const PHASE = __ENV.COURSECTRL_PERF_PHASE || 'reads';
const SCENARIOS = {
    reads: {executor: 'per-vu-iterations', vus: VUS, iterations: ITERATIONS, exec: 'reads', maxDuration: '20m'},
    writes: {executor: 'per-vu-iterations', vus: 1, iterations: ITERATIONS, exec: 'writes', maxDuration: '20m'},
    contention: {executor: 'per-vu-iterations', vus: VUS, iterations: 1, exec: 'contention', maxDuration: '10m'},
};

// One phase per run (run.sh runs reads, writes, contention one after another), so writes never
// overlap and every shift is followed by its own undo.
// k6 exports a tagged sub-metric only when it carries a threshold. These thresholds can never
// fail ("max>=0"): they only make p50/p95/p99 per request and size appear in the summary. They
// are no limits (README: no SLA before a reference measurement).
const NAMES = {
    reads: ['dashboard', 'timeline', 'checks', 'inventory', 'preview', 'recommendations', 'denied'],
    writes: ['shift', 'rollback'],
    contention: ['contention'],
};
const SIZES = PHASE === 'reads' ? Object.keys(COURSES) : ['write'];
const thresholds = {};
for (const name of NAMES[PHASE]) {
    for (const size of SIZES) {
        thresholds[`http_req_duration{name:${name},size:${size}}`] = ['max>=0'];
        thresholds[`coursectrl_failed{name:${name},size:${size}}`] = ['rate>=0'];
        if (!['inventory', 'preview', 'recommendations', 'denied', 'contention'].includes(name)) {
            thresholds[`coursectrl_db_reads{name:${name},size:${size}}`] = ['max>=0'];
            thresholds[`coursectrl_ram_peak_mb{name:${name},size:${size}}`] = ['max>=0'];
        }
    }
}

export const options = {
    summaryTrendStats: ['avg', 'p(50)', 'p(95)', 'p(99)', 'max', 'count'],
    scenarios: {[PHASE]: SCENARIOS[PHASE]},
    thresholds: thresholds,
    // One Moodle session per VU for all its iterations (k6 empties the cookie jar per iteration
    // by default, which logged the VU out after its first iteration).
    noCookiesReset: true,
};

/**
 * Log in once per VU; returns the session key.
 *
 * @param {string} username User name.
 * @param {object} jar Cookie jar of the session.
 * @returns {string}
 */
function login(username, jar) {
    const form = http.get(`${BASE}/login/index.php`, {jar: jar});
    const token = (form.body.match(/name="logintoken" value="([^"]+)"/) || [])[1] || '';
    const res = http.post(`${BASE}/login/index.php`, {username: username,
        password: __ENV.COURSECTRL_PERF_PASSWORD, logintoken: token}, {jar: jar});
    // The first landing page after a cache purge can come without the page configuration (Moodle
    // builds the dashboard of the user then); any later page carries the session key.
    const key = /"sesskey":"([^"]+)"/;
    const sesskey = (res.body.match(key) || http.get(`${BASE}/user/profile.php`, {jar: jar}).body.match(key) || [])[1] || '';
    check(sesskey, {'logged in': (s) => s.length > 0});
    return sesskey;
}

let sesskey = '';
let studentkey = '';
let studentjar = null;

// What only a complete page of the right kind contains, and what it must not contain.
const MARKERS = {
    dashboard: ['data-region="local_coursectrl-dashboard"', 'data-region="local_coursectrl-dashboard-sectionerrors"'],
    timeline: ['data-region="local_coursectrl-timeline"', null],
    checks: ['data-region="panel-risks"', null],
};

/**
 * Record a page request and its server-side numbers.
 *
 * @param {object} res Response.
 * @param {object} tags Tags.
 */
function record(res, tags) {
    const body = res.body || '';
    const marker = MARKERS[tags.name];
    const ok = res.status === 200 && !/class="[^"]*errorbox/.test(body)
        && (!marker || (body.includes(marker[0]) && !(marker[1] && body.includes(marker[1]))));
    failures.add(!ok, tags);
    const db = (res.body || '').match(/DB reads\/writes: (\d+)\/(\d+)/);
    if (db) {
        dbReads.add(parseInt(db[1], 10), tags);
        dbWrites.add(parseInt(db[2], 10), tags);
    }
    const ram = (res.body || '').match(/RAM peak: ([\d.]+)\s*(KB|MB|GB)/);
    if (ram) {
        ramPeak.add(parseFloat(ram[1]) * ({KB: 1 / 1024, MB: 1, GB: 1024}[ram[2]]), tags);
    }
}

/**
 * Call one web service through the AJAX endpoint.
 *
 * @param {string} method Method name.
 * @param {object} args Arguments.
 * @param {object} tags Tags.
 * @param {Function} valid Receives the data; true when it is the expected content.
 * @param {boolean} student Call as the student instead of the teacher.
 * @param {string} refused Expected error code when the call must be refused.
 */
function service(method, args, tags, valid, student = false, refused = '') {
    const res = http.post(`${BASE}/lib/ajax/service.php?sesskey=${student ? studentkey : sesskey}&info=${method}`,
        JSON.stringify([{index: 0, methodname: method, args: args}]),
        {headers: {'Content-Type': 'application/json'}, tags: tags, jar: student ? studentjar : http.cookieJar()});
    let ok = res.status === 200;
    try {
        const answer = JSON.parse(res.body)[0];
        ok = ok && (refused ? answer.error === true && answer.exception.errorcode === refused
            : answer.error === false && valid(answer.data) === true);
        if (!ok && __ENV.COURSECTRL_PERF_DEBUG) {
            console.log(`${method}: ${JSON.stringify(answer.exception || answer).slice(0, 300)}`);
        }
    } catch (e) {
        ok = false;
    }
    failures.add(!ok, tags);
}

/** Reads per course size. */
export function reads() {
    if (!sesskey) {
        sesskey = login(__ENV.COURSECTRL_PERF_TEACHER, http.cookieJar());
        studentjar = new http.CookieJar();
        studentkey = login(__ENV.COURSECTRL_PERF_STUDENT, studentjar);
    }
    for (const [size, courseid] of Object.entries(COURSES)) {
        const pages = {
            dashboard: `/local/coursectrl/index.php?courseid=${courseid}`,
            timeline: `/local/coursectrl/timeline.php?courseid=${courseid}&showpast=1`,
            checks: `/local/coursectrl/checks.php?courseid=${courseid}&tab=risks&run=1&sesskey=${sesskey}`,
        };
        for (const [name, url] of Object.entries(pages)) {
            const tags = {name: name, size: size};
            record(http.get(BASE + url, {tags: tags}), tags);
        }
        service('local_coursectrl_get_inventory', {courseid: courseid}, {name: 'inventory', size: size},
            (data) => data.cms.length === parseInt(size, 10));
        service('local_coursectrl_preview_bulk_action', {courseid: courseid, action: 'shift_dates',
            payloadjson: JSON.stringify({delta: 86400}), cmids: []}, {name: 'preview', size: size},
            (data) => data.summary.changes > 0 && data.errors.length === 0);
        service('local_coursectrl_get_my_recommendations', {courseid: courseid}, {name: 'recommendations', size: size},
            (data) => data.counts.total === parseInt(size, 10) && data.tip.cmid > 0, true);
        // The teacher's inventory stays closed for a student under load, too.
        service('local_coursectrl_get_inventory', {courseid: courseid}, {name: 'denied', size: size}, null, true,
            'nopermissions');
    }
}

/**
 * Shift the disposable course by one day.
 *
 * @param {object} tags Tags.
 * @returns {object} Response.
 */
function shift(tags) {
    return http.post(`${BASE}/local/coursectrl/shift.php`, {sesskey: sesskey, courseid: WRITECOURSE,
        action_type: 'shift_dates', cmids: WRITECMIDS.join(','), delta_days: '1', delta_hours: '0',
        delta_minutes: '0', format: 'json'}, {tags: tags});
}

/** Shift and undo on the disposable course: the undo is the controlled reset. */
export function writes() {
    if (!sesskey) {
        sesskey = login(__ENV.COURSECTRL_PERF_TEACHER, http.cookieJar());
    }
    const res = shift({name: 'shift', size: 'write'});
    let batchid = 0;
    try {
        batchid = JSON.parse(res.body).batchid || 0;
    } catch (e) {
        batchid = 0;
    }
    if ((res.body || '').includes('Another date change or undo is running')) {
        lockRefusals.add(1, {name: 'shift'});
        return;
    }
    if (!batchid && __ENV.COURSECTRL_PERF_DEBUG) {
        console.log(`shift: ${res.status} ${(res.body || '').slice(0, 300)}`);
    }
    failures.add(!batchid, {name: 'shift', size: 'write'});
    if (batchid) {
        const undo = http.post(`${BASE}/local/coursectrl/rollback.php`, {sesskey: sesskey, courseid: WRITECOURSE,
            batchid: batchid}, {tags: {name: 'rollback', size: 'write'}});
        record(undo, {name: 'rollback', size: 'write'});
        if (__ENV.COURSECTRL_PERF_DEBUG) {
            const notice = (undo.body || '').match(/alert-(success|danger|warning)[^>]*>([\s\S]{0,200})/);
            console.log(`rollback: ${undo.status} ${notice ? notice[1] + " " + notice[2].replace(/\s+/g, " ") : (undo.body || "").replace(/\s+/g, " ").slice(0, 600)}`);
        }
    }
}

/** Several users shift the disposable course at once: the course lock refuses, nothing interleaves. */
export function contention() {
    if (!sesskey) {
        sesskey = login(__ENV.COURSECTRL_PERF_TEACHER, http.cookieJar());
    }
    const res = shift({name: 'contention', size: 'write'});
    if ((res.body || '').includes('Another date change or undo is running')) {
        lockRefusals.add(1, {name: 'contention'});
    } else {
        let batchid = 0;
        try {
            batchid = JSON.parse(res.body).batchid || 0;
        } catch (e) {
            batchid = 0;
        }
        failures.add(!batchid, {name: 'contention', size: 'write'});
        if (batchid) {
            http.post(`${BASE}/local/coursectrl/rollback.php`, {sesskey: sesskey, courseid: WRITECOURSE, batchid: batchid},
                {tags: {name: 'contention_rollback', size: 'write'}});
        }
    }
}
