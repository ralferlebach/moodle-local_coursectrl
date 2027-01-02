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
 * Simulation form: one client store per page (issues #67, #68).
 *
 * The scenario form holds exactly one named input per activity. Quick-edit controls in
 * the result cards are unnamed proxies. Every change, wherever it happens, goes through
 * the shared state model (local_coursectrl/simulation_state) into the store, and all views
 * are rendered from the store. Follow-up changes made by a rule are announced, never silent.
 * On submit the store is serialised into the "scenario" field.
 *
 * @module     local_coursectrl/simulation
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define(['local_coursectrl/simulation_state'], function(Model) {

    var ROW = '[data-region="local-coursectrl-sim-row"]';
    var PROXYROW = '[data-region="local-coursectrl-sim-proxyrow"]';

    /**
     * Format a grade for an input field.
     *
     * @param {number|null} grade Grade or null.
     * @return {string}
     */
    var formatGrade = function(grade) {
        return grade === null ? '' : String(grade);
    };

    /**
     * Create the store for a root element.
     *
     * @param {HTMLElement} root Simulation root.
     * @return {Object}
     */
    var createStore = function(root) {
        var labels = {};
        try {
            labels = JSON.parse(root.getAttribute('data-rule-labels') || '{}');
        } catch (e) {
            labels = {};
        }
        return {root: root, labels: labels, states: {}, metas: {}, names: {}};
    };

    /**
     * Read the canonical inputs of one row.
     *
     * @param {HTMLElement} row Canonical row.
     * @return {{state: Object, invalid: boolean}}
     */
    var readRow = function(row) {
        var cb = row.querySelector('[data-field="completed"]');
        var pc = row.querySelector('[data-field="passed"]');
        var gi = row.querySelector('[data-field="grade"]');
        var parsed = gi ? Model.parseGrade(gi.value) : {valid: true, value: null};
        return {
            state: {
                completed: !!(cb && cb.checked),
                passed: !!(pc && pc.checked),
                grade: parsed.valid ? parsed.value : null
            },
            invalid: !parsed.valid
        };
    };

    /**
     * Inputs that show the state of one activity (canonical and proxies).
     *
     * @param {Object} store Store.
     * @param {string} cmid Course module id.
     * @return {HTMLElement[]}
     */
    var viewsFor = function(store, cmid) {
        var rows = store.root.querySelectorAll(
            ROW + '[data-cmid="' + cmid + '"], ' + PROXYROW + '[data-cmid="' + cmid + '"]'
        );
        return Array.prototype.slice.call(rows);
    };

    /**
     * Render the stored state of one activity into all its views.
     *
     * @param {Object} store Store.
     * @param {string} cmid Course module id.
     * @param {HTMLElement|null} source Input the user is editing (keeps its own text).
     */
    var render = function(store, cmid, source) {
        var state = store.states[cmid];
        viewsFor(store, cmid).forEach(function(row) {
            ['completed', 'passed', 'grade'].forEach(function(field) {
                var input = row.querySelector('[data-field="' + field + '"], [data-proxy-field="' + field + '"]');
                if (!input) {
                    return;
                }
                if (field === 'grade') {
                    var parsed = Model.parseGrade(input.value);
                    var same = parsed.valid && parsed.value === state.grade;
                    if (input !== source || !same) {
                        input.value = formatGrade(state.grade);
                    }
                    input.removeAttribute('aria-invalid');
                } else {
                    input.checked = state[field];
                }
            });
        });
    };

    /**
     * Announce follow-up changes in the live region.
     *
     * @param {Object} store Store.
     * @param {string} cmid Course module id.
     * @param {Array} changes Changes from the model.
     */
    var announce = function(store, cmid, changes) {
        var region = store.root.querySelector('[data-region="local_coursectrl-simchanges"]');
        if (!region) {
            return;
        }
        if (!changes.length) {
            // Keep the last explanation: an edit without follow-up changes does not invalidate it.
            return;
        }
        var texts = changes.map(function(change) {
            return store.labels[change.rule] || change.rule;
        });
        region.textContent = (store.names[cmid] || cmid) + ': ' + texts.join(' ');
    };

    /**
     * Handle a user change on a canonical input or a proxy.
     *
     * @param {Object} store Store.
     * @param {HTMLElement} input Changed input.
     */
    var onChange = function(store, input) {
        var field = input.getAttribute('data-field') || input.getAttribute('data-proxy-field');
        var row = input.closest(ROW + ', ' + PROXYROW);
        if (!field || !row) {
            return;
        }
        var cmid = row.getAttribute('data-cmid');
        if (!store.states[cmid]) {
            return;
        }
        var value;
        if (field === 'grade') {
            var parsed = Model.parseGrade(input.value);
            if (!parsed.valid) {
                input.setAttribute('aria-invalid', 'true');
                announce(store, cmid, [{rule: 'grade_invalid'}]);
                return;
            }
            value = parsed.value;
        } else {
            value = input.checked;
        }
        var result = Model.applyAction(store.states[cmid], field, value, store.metas[cmid]);
        store.states[cmid] = result.state;
        render(store, cmid, input);
        announce(store, cmid, result.changes);
    };

    /**
     * Before submit: take over programmatic changes of the canonical inputs, validate,
     * and serialise the store.
     *
     * @param {Object} store Store.
     * @param {Event} e Submit event.
     */
    var onSubmit = function(store, e) {
        var form = e.target;
        var invalid = null;
        var cms = {};
        Array.prototype.forEach.call(form.querySelectorAll(ROW), function(row) {
            var cmid = row.getAttribute('data-cmid');
            var read = readRow(row);
            if (read.invalid && !invalid) {
                invalid = row.querySelector('[data-field="grade"]');
            }
            var current = store.states[cmid];
            if (current.completed !== read.state.completed || current.passed !== read.state.passed ||
                    (!read.invalid && current.grade !== read.state.grade)) {
                // The canonical input was changed without an event: it is the source of truth.
                store.states[cmid] = Model.normalise(read.state, store.metas[cmid]).state;
                render(store, cmid, null);
            }
            cms[cmid] = store.states[cmid];
        });
        if (invalid) {
            e.preventDefault();
            invalid.setAttribute('aria-invalid', 'true');
            var details = invalid.closest('details');
            if (details) {
                details.open = true;
            }
            invalid.focus();
            announce(store, invalid.closest(ROW).getAttribute('data-cmid'), [{rule: 'grade_invalid'}]);
            return;
        }
        var json = form.querySelector('[data-region="local_coursectrl-simjson"]');
        if (json) {
            json.value = JSON.stringify({version: 1, cms: cms});
        }
    };

    /**
     * State the server rendered for the scenario in the URL.
     *
     * The browser may restore older field values when the user navigates back or forward; the
     * scenario addressed by the URL is authoritative, so the store starts from the server state.
     *
     * @param {HTMLElement} row Canonical row.
     * @param {Object} meta State meta.
     * @return {Object}
     */
    var initialState = function(row, meta) {
        var state = null;
        try {
            state = JSON.parse(row.getAttribute('data-state') || 'null');
        } catch (e) {
            state = null;
        }
        return Model.normalise(state ? Model.coerce(state) : readRow(row).state, meta).state;
    };

    /**
     * Show the groupings that follow from the selected groups; they cannot be chosen themselves (#63).
     *
     * @param {HTMLElement} root Root element.
     */
    var renderGroupings = function(root) {
        var derived = [];
        Array.prototype.forEach.call(root.querySelectorAll('input[name="groupids[]"]:checked'), function(input) {
            derived = derived.concat((input.getAttribute('data-groupings') || '').split(','));
        });
        var any = false;
        Array.prototype.forEach.call(root.querySelectorAll('[data-groupingid]'), function(badge) {
            badge.hidden = derived.indexOf(badge.getAttribute('data-groupingid')) === -1;
            any = any || !badge.hidden;
        });
        var none = root.querySelector('[data-region="local_coursectrl-simnogrouping"]');
        if (none) {
            none.hidden = any;
        }
    };

    /**
     * Close other open dropdown details when one opens or the user clicks outside.
     *
     * @param {HTMLElement} root Root element.
     */
    var initDetails = function(root) {
        var all = root.querySelectorAll('[data-region="local_coursectrl-simdropdown"]');
        document.addEventListener('click', function(e) {
            Array.prototype.forEach.call(all, function(details) {
                if (details.open && !details.contains(e.target)) {
                    details.open = false;
                }
            });
        });
    };

    /**
     * Initialise the simulation page.
     *
     * @param {HTMLElement} root Root element.
     * @return {Object|null} The store (for tests), or null without a root.
     */
    var init = function(root) {
        if (!root) {
            return null;
        }
        var store = createStore(root);
        Array.prototype.forEach.call(root.querySelectorAll(ROW), function(row) {
            var cmid = row.getAttribute('data-cmid');
            var meta = {};
            try {
                meta = JSON.parse(row.getAttribute('data-meta') || '{}');
            } catch (e) {
                meta = {};
            }
            store.metas[cmid] = Model.meta(meta);
            store.names[cmid] = row.getAttribute('data-name') || cmid;
            store.states[cmid] = initialState(row, store.metas[cmid]);
        });
        // Reveal the quick-edit proxies; without JavaScript the static state stays visible.
        Array.prototype.forEach.call(root.querySelectorAll('[data-proxy-field]'), function(input) {
            input.hidden = false;
        });
        Array.prototype.forEach.call(root.querySelectorAll('[data-region="local_coursectrl-simstatic"]'), function(el) {
            el.hidden = true;
        });
        Object.keys(store.states).forEach(function(cmid) {
            render(store, cmid, null);
        });
        root.addEventListener('change', function(e) {
            if (e.target.matches('[data-field], [data-proxy-field]')) {
                onChange(store, e.target);
            } else if (e.target.name === 'groupids[]') {
                renderGroupings(root);
            }
        });
        var form = root.querySelector('[data-region="local_coursectrl-simform"]');
        if (form) {
            form.addEventListener('submit', function(e) {
                onSubmit(store, e);
            });
        }
        initDetails(root);
        // Back/forward cache: a restored page shows the scenario of its URL again.
        window.addEventListener('pageshow', function(e) {
            if (!e.persisted) {
                return;
            }
            Array.prototype.forEach.call(root.querySelectorAll(ROW), function(row) {
                var cmid = row.getAttribute('data-cmid');
                store.states[cmid] = initialState(row, store.metas[cmid]);
                render(store, cmid, null);
            });
            renderGroupings(root);
        });
        root.setAttribute('data-sim-ready', '1');
        return store;
    };

    return {
        init: init
    };
});
