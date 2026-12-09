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
 * Centralised shift workflow for the Course Control Hub.
 *
 * Provides a three-step AJAX-driven workflow shared by the timeline
 * and manage pages:
 *
 *   Step 1 – Shift configuration (delta, options) — provided by caller.
 *   Step 2 – Preview: which fields will change (via preview_bulk_action).
 *   Step 3 – Execute shift (via shift.php) and optional text review.
 *
 * Callers attach a modal container element and call runWorkflow().
 *
 * @module     local_coursectrl/shift_workflow
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define(['core/templates'], function(Templates) {

    /**
     * Escape a string for safe HTML insertion.
     *
     * @param {string} str Raw string.
     * @return {string} HTML-escaped string.
     */
    var escHtml = function(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    };

    /**
     * Remove all child nodes from an element safely (avoids innerHTML).
     *
     * @param {HTMLElement} el Element to clear.
     */
    var clearElement = function(el) {
        while (el.firstChild) {
            el.removeChild(el.firstChild);
        }
    };

    /**
     * Collapse all expanded context snippets except the given button.
     *
     * @param {Element|null} except Button to leave expanded, or null for all.
     * @param {Element}      panel  Container element to scope the query.
     */
    var collapseCtx = function(except, panel) {
        panel.querySelectorAll('.ccwf-ctx-btn').forEach(function(btn) {
            if (btn === except) {
                return;
            }
            var lng = btn.nextElementSibling;
            var srt = btn.previousElementSibling;
            if (lng) {
                lng.classList.add('d-none');
            }
            if (srt) {
                srt.classList.remove('d-none');
            }
            var ic = btn.querySelector('i');
            if (ic) {
                ic.className = 'fa fa-info-circle';
            }
        });
    };

    /**
     * Call the preview_bulk_action external function.
     *
     * @param {number}   courseid   Course id.
     * @param {string}   action     Action identifier (e.g. shift_dates).
     * @param {object}   payload    Payload object (e.g. {delta: 86400}).
     * @param {number[]} cmids      Selected CM ids.
     * @return {Promise<object>} Preview result.
     */
    var fetchPreview = function(courseid, action, payload, cmids) {
        return new Promise(function(resolve, reject) {
            require(['core/ajax'], function(Ajax) {
                Ajax.call([{
                    methodname: 'local_coursectrl_preview_bulk_action',
                    args: {
                        courseid: courseid,
                        action: action,
                        payloadjson: JSON.stringify(payload),
                        cmids: cmids,
                    },
                    done: resolve,
                    fail: reject,
                }]);
            });
        });
    };

    /**
     * Fetch fresh text hits via the get_text_hits external function.
     *
     * @param {number} courseid Course id.
     * @return {Promise<object>} Resolves {hits, summary}.
     */
    var fetchTextHits = function(courseid) {
        return new Promise(function(resolve, reject) {
            require(['core/ajax'], function(Ajax) {
                Ajax.call([{
                    methodname: 'local_coursectrl_get_text_hits',
                    args: {courseid: courseid, rescan: true},
                    done: resolve,
                    fail: reject,
                }]);
            });
        });
    };

    /**
     * Apply selected text hit ids via the apply_text_changes external function.
     *
     * @param {number}   courseid Course id.
     * @param {number[]} hitids   Selected hit ids.
     * @param {number}   delta    Shift delta in seconds.
     * @return {Promise<object>} Apply result.
     */
    var applyTextChanges = function(courseid, hitids, delta) {
        return new Promise(function(resolve, reject) {
            require(['core/ajax'], function(Ajax) {
                Ajax.call([{
                    methodname: 'local_coursectrl_apply_text_changes',
                    args: {courseid: courseid, hitids: hitids, delta: delta},
                    done: resolve,
                    fail: reject,
                }]);
            });
        });
    };

    /**
     * Apply text changes and call onComplete when done.
     *
     * Defined outside any promise callback to avoid promise/no-nesting ESLint rule.
     *
     * @param {HTMLElement}  btn        Button to disable during request.
     * @param {number}       cid        Course id.
     * @param {number[]}     ids        Selected text-hit ids.
     * @param {number}       delta      Shift delta in seconds.
     * @param {object|null}  sresult    Shift result for onComplete callback.
     * @param {Function}     oncomplete Callback invoked on success.
     * @return {void}
     */
    var executeApplyText = function(btn, cid, ids, delta, sresult, oncomplete) {
        btn.disabled = true;
        applyTextChanges(cid, ids, delta)
            .then(function() {
                if (oncomplete) {
                    oncomplete(sresult);
                }
                return null;
            })
            .catch(function() {
                btn.disabled = false;
                return null;
            });
    };

    /**
     * Collect the current values the preview showed, by cmid and field.
     *
     * @param {object} preview Result from fetchPreview.
     * @return {object} Map cmid -> field -> old timestamp.
     */
    var expectedFromPreview = function(preview) {
        var expected = {};
        (preview.changes || []).forEach(function(change) {
            var fields = {};
            try {
                fields = JSON.parse(change.fieldsjson || '{}');
            } catch (e) {
                fields = {};
            }
            Object.keys(fields).forEach(function(name) {
                var fd = fields[name];
                if (fd && fd.shifted && typeof fd.old === 'number') {
                    expected[change.cmid] = expected[change.cmid] || {};
                    expected[change.cmid][name] = fd.old;
                }
            });
        });
        return expected;
    };

    /**
     * POST the shift form to shift.php with format=json.
     *
     * @param {HTMLFormElement} form Shift form element.
     * @param {number}          scantext 1 if text scan is requested.
     * @param {object|null}     expected Values shown in the preview, by cmid and field.
     * @return {Promise<object>} Resolves with the shift result JSON.
     */
    var doShift = function(form, scantext, expected) {
        var data = new FormData(form);
        data.set('format', 'json');
        data.set('scan_text', String(scantext));
        if (expected) {
            data.set('expected', JSON.stringify(expected));
        }
        return fetch(form.action, {method: 'POST', body: data})
            .then(function(r) {
                if (!r.ok) {
                    throw new Error('HTTP ' + r.status);
                }
                return r.json();
            });
    };

    /**
     * Render the preview table HTML for the given preview result.
     *
     * Shows one row per activity with icon + name, change count, and an
     * expandable (i) button that reveals per-field old → new values.
     *
     * @param {object} preview Result from fetchPreview.
     * @return {string} HTML string.
     */
    /**
     * Format a Unix timestamp in the browser-locale date/time format.
     *
     * @param {number} ts Unix timestamp.
     * @return {string} Formatted string, or '–' for zero/null.
     */
    var fmtDate = function(ts) {
        if (!ts || ts <= 0) {
            return '–';
        }
        return new Date(ts * 1000).toLocaleDateString(
            navigator.language || 'de-DE',
            {day: '2-digit', month: '2-digit', year: 'numeric'}
        );
    };

    /**
     * Read all UI label strings from the data-attributes of an element.
     *
     * The strings are rendered server-side via get_string() into the modal
     * markup, so the JS source contains no hard-coded language strings.
     *
     * @param {HTMLElement|null} el Element carrying the data-lbl-* attributes.
     * @return {object} Map of label identifiers to localised strings.
     */
    var readLabels = function(el) {
        var attr = function(name) {
            return (el && el.getAttribute(name)) || '';
        };
        return {
            confSafe: attr('data-lbl-conf-safe'),
            confAmbiguous: attr('data-lbl-conf-ambiguous'),
            confInfo: attr('data-lbl-conf-info'),
            btnPreview: attr('data-label-preview'),
            btnClose: attr('data-lbl-close'),
            errNoselect: attr('data-err-noselect'),
            errNodelta: attr('data-err-nodelta'),
            errGeneric: attr('data-err-generic'),
            msgNohits: attr('data-msg-nohits'),
            msgNochanges: attr('data-msg-nochanges'),
            msgLoading: attr('data-msg-loading'),
            msgShifted: attr('data-msg-shifted'),
            msgErrors: attr('data-msg-errors'),
            lblMark: attr('data-lbl-mark'),
            lblDeselect: attr('data-lbl-deselect'),
            lblYearAssumed: attr('data-lbl-yearassumed'),
            lblYearLabel: attr('data-lbl-yearlabel'),
            lblAmbiguousNotice: attr('data-lbl-ambiguous-notice'),
            lblErrTitle: attr('data-lbl-errtitle'),
            lblErrApply: attr('data-lbl-err-apply'),
            lblAvailShift: attr('data-lbl-avail-shift'),
            lblFieldsChanged: attr('data-lbl-fields-changed'),
            lblActivities: attr('data-lbl-activities'),
            lblNodates: attr('data-lbl-nodates'),
            lblShowFields: attr('data-lbl-show-fields'),
            lblFullContext: attr('data-lbl-full-context'),
            lblHitsFound: attr('data-lbl-hits-found'),
            lblScanning: attr('data-lbl-scanning'),
            lblScanFailed: attr('data-lbl-scan-failed'),
            lblScanText: attr('data-label-scantext'),
            colLocation: attr('data-lbl-col-location'),
            colMatch: attr('data-lbl-col-match'),
            colNormalized: attr('data-lbl-col-normalized'),
            colRewrite: attr('data-lbl-col-rewrite'),
        };
    };

    /**
     * Render the preview activity list for the given preview result.
     *
     * Uses a flex-container layout: each activity gets one row (icon + name +
     * change count + expand button). Clicking the button reveals per-field
     * details (field badge, old value → new value) inline below.
     *
     * @param {object} preview       Result from fetchPreview.
     * @param {object} [labels=null] UI label strings from modal data-attributes.
     * @return {string} HTML string.
     */
    var renderPreviewHtml = function(preview, labels) {
        var lbl = labels || {};
        var s = preview.summary;
        if (s.changes === 0 && (s.skipped || 0) === 0) {
            return '<div class="alert alert-warning py-2 small mb-0">' +
                escHtml(lbl.msgNochanges || '') +
                '</div>';
        }
        if (s.changes === 0 && (s.skipped || 0) > 0) {
            var availMsg = s.skipped + ' ' + escHtml(lbl.lblAvailShift || '');
            return '<div class="alert alert-info py-2 small mb-0">' + availMsg + '</div>';
        }
        var fieldcount = s.fieldcount || s.changes;
        var changedLbl = escHtml((lbl.lblFieldsChanged || '').replace('{$a}', s.changes));
        var summaryHtml =
            '<p class="small mb-2">' +
            '<strong>' + fieldcount + '</strong> ' + changedLbl +
            (s.skipped > 0 ? ', <span class="text-muted">' + s.skipped + ' ' +
                escHtml(lbl.lblNodates || '') + '</span>' : '') +
            (s.errors > 0 ? ', <span class="text-danger">' + s.errors + ' ' +
                escHtml(lbl.msgErrors || '') + '</span>' : '') +
            '.</p>';

        var changes = (preview.changes || []).filter(function(c) {
            return c.haschanges;
        }).slice().sort(function(a, b) {
            return (a.name || '').localeCompare(b.name || '');
        });

        var rows = changes.map(function(change, idx) {
            var fields = {};
            try {
                fields = JSON.parse(change.fieldsjson || '{}');
            } catch (e) {
                fields = {};
            }
            var fieldNames = Object.keys(fields);
            var detailId = 'ccwf-prev-det-' + idx;

            var iconHtml = change.iconurl
                ? '<img src="' + escHtml(change.iconurl) + '" width="16" height="16"' +
                  ' class="align-middle flex-shrink-0 me-2" alt="">'
                : '';

            // Per-field detail badges.
            var fieldBadges = fieldNames.map(function(fname) {
                var fd = fields[fname];
                var oldVal = fd.oldformatted || fmtDate(fd.old);
                var newVal = fd.newformatted || fmtDate(fd.new);
                return '<div class="d-flex align-items-center flex-wrap gap-2 py-1 border-top">' +
                    '<span class="badge bg-light text-dark border" style="font-size:.8rem">' +
                    escHtml(fd.label || fname) + '</span>' +
                    '<span class="small text-muted">' + escHtml(oldVal) + '</span>' +
                    '<span class="text-muted">→</span>' +
                    '<span class="small text-success fw-semibold">' + escHtml(newVal) + '</span>' +
                    '</div>';
            }).join('');

            return '<div class="border rounded mb-2 px-2 py-1 ccwf-activity-row">' +
                '<div class="d-flex align-items-center gap-2">' +
                iconHtml +
                '<span class="fw-semibold small flex-fill">' + escHtml(change.name) + '</span>' +
                '<span class="badge bg-light text-dark border small">' + fieldNames.length + '</span>' +
                '<button type="button" class="btn btn-link btn-sm p-0 ms-1 ccwf-preview-toggle"' +
                ' data-target="' + detailId + '" title="' + escHtml(lbl.lblShowFields || '') + '">' +
                '<i class="fa fa-info-circle"></i></button>' +
                '</div>' +
                '<div id="' + detailId + '" class="ccwf-preview-detail d-none mt-1">' +
                fieldBadges +
                '</div>' +
                '</div>';
        }).join('');

        return summaryHtml +
            '<div style="max-height:40vh;overflow-y:auto">' + rows + '</div>';
    };

    /**
     * Render the text hits review panel HTML.
     *
     * @param {object[]} hits           Hits from fetchTextHits.
     * @param {number}   delta          Shift delta in seconds (to compute new date).
     * @param {boolean}  readOnly       When true: no checkboxes, confirmation-only view.
     * @param {object}   [labels=null]  UI label strings from modal data-attributes.
     * @return {string} HTML string.
     */
    var renderHitsHtml = function(hits, delta, readOnly, labels) {
        var lbl = labels || {};
        if (!hits || hits.length === 0) {
            return '<p class="text-muted small mb-0">' + escHtml(lbl.msgNohits || '') + '</p>';
        }

        var sorted = hits.slice().sort(function(a, b) {
            // No-year (ambiguous without year) sort to top for easy review.
            if (a.noyear !== b.noyear) {
                return a.noyear ? -1 : 1;
            }
            return (a.normalizedts || 0) - (b.normalizedts || 0);
        });
        var selectable = sorted.filter(function(h) {
            return h.confidence !== 'informational';
        });

        // eslint-disable-next-line complexity
        var rows = sorted.map(function(hit) {
            var ctx = {};
            try {
                ctx = hit.contextjson ? JSON.parse(hit.contextjson) : {};
            } catch (e) {
                ctx = {};
            }
            var beforeFull = escHtml(ctx.before || '');
            var afterFull = escHtml(ctx.after || '');
            var beforeShort = escHtml((ctx.before || '').slice(-30));
            var afterShort = escHtml((ctx.after || '').slice(0, 30));
            var matched = escHtml(hit.matchedtext || '');
            var isSel = hit.confidence !== 'informational';
            var checked = hit.confidence === 'safe' ? ' checked' : '';
            var bc;
            if (hit.confidence === 'safe') {
                bc = 'cc-badge-success';
            } else if (hit.confidence === 'ambiguous') {
                bc = 'cc-badge-warning';
            } else {
                bc = 'cc-badge-secondary';
            }
            var bl;
            if (hit.confidence === 'safe') {
                bl = lbl.confSafe;
            } else if (hit.confidence === 'ambiguous') {
                bl = lbl.confAmbiguous;
            } else {
                bl = lbl.confInfo;
            }
            var rc = hit.confidence === 'informational' ? ' table-light text-muted' : '';

            var locHtml;
            if (hit.cmname && hit.cmurl) {
                var iconHtml = hit.iconurl
                    ? '<img src="' + escHtml(hit.iconurl) + '" width="16" height="16" class="mr-1" alt=""> '
                    : '';
                locHtml = iconHtml +
                    '<a href="' + escHtml(hit.cmurl) + '" target="_blank" rel="noopener noreferrer">' +
                    escHtml(hit.cmname) + '</a>';
            } else {
                locHtml = '<code>' + escHtml(hit.entitytype) + ':' + hit.entityid + '</code>';
            }
            locHtml += ' <span class="badge bg-light text-dark border ms-1 small">' +
                escHtml(hit.fieldlabel || hit.fieldname) + '</span>';

            // Format normalizedvalue (ISO string) as localized date for display.
            // Use date-only format when the matched text contained no time component.
            var hasTime = hit.normalizedvalue && hit.normalizedvalue.indexOf('T') !== -1
                && !/T00:00:00/.test(hit.normalizedvalue);
            var dateOpts = hasTime
                ? {day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit'}
                : {day: '2-digit', month: '2-digit', year: 'numeric'};

            /**
             * Parse an ISO date/datetime string as LOCAL midnight for date-only strings.
             * JS parses 'YYYY-MM-DD' as UTC midnight (ISO 8601), but PHP strtotime
             * uses local timezone. Appending T00:00:00 forces local timezone in JS.
             *
             * @param {string} iso ISO 8601 string from server.
             * @return {Date} Date object.
             */
            var parseLocal = function(iso) {
                if (!iso) {
                    return new Date(NaN);
                }
                // Date-only: append local-midnight marker so JS uses local TZ, not UTC.
                if (/^\d{4}-\d{2}-\d{2}$/.test(iso)) {
                    return new Date(iso + 'T00:00:00');
                }
                return new Date(iso);
            };

            var normDisplay = '';
            if (hit.normalizedvalue) {
                var ndt = parseLocal(hit.normalizedvalue);
                if (!isNaN(ndt.getTime())) {
                    normDisplay = ndt.toLocaleString(navigator.language || 'de-DE', dateOpts);
                } else {
                    normDisplay = hit.normalizedvalue;
                }
            }
            // Compute replacement date: normalizedts (PHP local midnight) + delta seconds.
            // Re-parse normalizedvalue as local to avoid UTC-offset double-counting.
            var replacementDisplay = '';
            if (hit.normalizedts && hit.normalizedts > 0 && delta) {
                // Build shifted date from local-parsed normalizedvalue + delta.
                var baseDate = parseLocal(hit.normalizedvalue);
                if (!isNaN(baseDate.getTime())) {
                    var shiftedDate = new Date(baseDate.getTime() + delta * 1000);
                    replacementDisplay = shiftedDate.toLocaleString(
                        navigator.language || 'de-DE', dateOpts
                    );
                }
            }
            if (!replacementDisplay) {
                replacementDisplay = normDisplay;
            }
            // For no-year patterns: strip year from replacement to match original format.
            if (hit.noyear && replacementDisplay) {
                // Remove ", YYYY" or ".YYYY" or " YYYY" at end of date string.
                replacementDisplay = replacementDisplay
                    .replace(/[.,]\s*\d{4}$/, '')
                    .replace(/\s+\d{4}$/, '')
                    .replace(/\d{4}$/, '')
                    .trim()
                    .replace(/[,.]$/, '');
            }
            var yearNote = '';
            if (hit.noyear && hit.assumedyear) {
                var yearTitle = lbl.lblYearAssumed.replace('{$a}', hit.assumedyear);
                var yearText = lbl.lblYearLabel.replace('{$a}', hit.assumedyear);
                yearNote = ' <span class="badge cc-badge-warning ms-1" title="' +
                    escHtml(yearTitle) + '">' + escHtml(yearText) + '</span>';
            }
            var normHtml = normDisplay
                ? normDisplay + ' <span class="badge ' + bc + ' ms-1">' + bl + '</span>' + yearNote
                : '<span class="text-muted">\u2013</span>';

            var ctxHtml =
                '<span class="ccwf-ctx-short text-muted">' +
                '\u2026' + beforeShort +
                (replacementDisplay
                    ? '<span class="text-success fw-semibold">' + escHtml(replacementDisplay) + '</span>'
                    : '<strong>' + matched + '</strong>') +
                afterShort + '\u2026' +
                '</span>' +
                '<button type="button" class="btn btn-link btn-sm p-0 ms-1 ccwf-ctx-btn"' +
                ' data-before="' + beforeFull + '" data-match="' + matched + '" data-after="' + afterFull + '"' +
                ' title="' + escHtml(lbl.lblFullContext || '') + '">' +
                '<i class="fa fa-info-circle"></i></button>' +
                '<span class="ccwf-ctx-long text-muted d-none">' +
                '\u2026' + beforeFull +
                (replacementDisplay
                    ? '<span class="text-success fw-semibold">' + escHtml(replacementDisplay) + '</span>'
                    : '<strong>' + matched + '</strong>') +
                afterFull + '\u2026' +
                '</span>';

            // "Gefunden" column: if match is a raw ISO datetime, show localized form.
            var matchedDisplay = (/^\d{4}-\d{2}-\d{2}T/.test(hit.matchedtext || ''))
                ? normDisplay
                : matched;
            return '<tr class="' + rc + '">' +
                (readOnly ? '' :
                    '<td style="width:34px;vertical-align:middle;text-align:center">' +
                    (isSel
                        ? '<input type="checkbox" class="ccwf-hit-cb"' +
                          ' data-hitid="' + hit.id + '" data-confidence="' + hit.confidence + '"' + checked + '>'
                        : '') +
                    '</td>') +
                '<td class="small">' + locHtml + '</td>' +
                '<td><code>' + matchedDisplay + '</code></td>' +
                '<td class="small">' + normHtml + '</td>' +
                '<td class="small">' + ctxHtml + '</td>' +
                '</tr>';
        }).join('');

        var btnAffected =
            '<button type="button" class="btn btn-sm btn-outline-primary py-0 mr-1" id="ccwf-sel-affected">' +
            escHtml(lbl.lblMark) + '</button>';
        var btnDesel =
            '<button type="button" class="btn btn-sm btn-outline-secondary py-0" id="ccwf-desel-all">' +
            escHtml(lbl.lblDeselect) + '</button>';
        var selHtml = (!readOnly && selectable.length > 0) ? btnAffected + btnDesel : '';

        return '<div class="d-flex justify-content-between align-items-center mb-2">' +
            '<div>' +
            '<strong class="small">' + escHtml((lbl.lblHitsFound || '').replace('{$a}', hits.length)) + '</strong>' +
            '<span class="text-muted small ms-2" title="' +
            escHtml(lbl.lblAmbiguousNotice) + '">' +
            '\u24d8 ' + escHtml(lbl.lblAmbiguousNotice) + '</span>' +
            '</div>' +
            '<span>' + selHtml + '</span></div>' +
            '<div class="table-responsive" style="max-height:35vh;overflow-y:auto">' +
            '<table class="table table-sm table-striped mb-0 ccwf-hit-table" style="font-size:.85em">' +
            '<thead><tr>' +
            (readOnly ? '' : '<th style="width:34px"></th>') +
            '<th>' + escHtml(lbl.colLocation || '') + '</th>' +
            '<th>' + escHtml(lbl.colMatch || '') + '</th>' +
            '<th>' + escHtml(lbl.colNormalized || '') + '</th>' +
            '<th>' + escHtml(lbl.colRewrite || '') + '</th>' +
            '</tr></thead>' +
            '<tbody>' + rows + '</tbody></table></div>';
    };

    /**
     * Wire preview activity-detail toggle buttons inside a preview panel.
     *
     * @param {Element} panel Container element with .ccwf-preview-toggle buttons.
     */
    var wirePreviewToggles = function(panel) {
        panel.querySelectorAll('.ccwf-preview-toggle').forEach(function(btn) {
            btn.addEventListener('click', function() {
                var targetId = btn.getAttribute('data-target');
                var target = document.getElementById(targetId);
                if (!target) {
                    return;
                }
                var isOpen = !target.classList.contains('d-none');
                // Close all.
                panel.querySelectorAll('.ccwf-preview-detail').forEach(function(r) {
                    r.classList.add('d-none');
                });
                panel.querySelectorAll('.ccwf-preview-toggle i').forEach(function(i) {
                    i.className = 'fa fa-info-circle';
                });
                if (!isOpen) {
                    target.classList.remove('d-none');
                    btn.querySelector('i').className = 'fa fa-times-circle text-primary';
                }
            });
        });
    };

    /**
     * Wire up context-expand toggle buttons inside a panel.
     *
     * @param {Element} panel Container element.
     */
    var wireCtxToggles = function(panel) {
        document.addEventListener('click', function(e) {
            if (!e.target.closest('.ccwf-ctx-btn')) {
                collapseCtx(null, panel);
            }
        });
        panel.querySelectorAll('.ccwf-ctx-btn').forEach(function(btn) {
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                var lng = btn.nextElementSibling;
                var srt = btn.previousElementSibling;
                var expanded = lng && !lng.classList.contains('d-none');
                collapseCtx(btn, panel);
                if (expanded) {
                    if (lng) {
                        lng.classList.add('d-none');
                    }
                    if (srt) {
                        srt.classList.remove('d-none');
                    }
                    btn.querySelector('i').className = 'fa fa-info-circle';
                } else {
                    if (lng) {
                        lng.classList.remove('d-none');
                    }
                    if (srt) {
                        srt.classList.add('d-none');
                    }
                    btn.querySelector('i').className = 'fa fa-times-circle text-primary';
                }
            });
        });
        var selAff = panel.querySelector('#ccwf-sel-affected');
        if (selAff) {
            selAff.addEventListener('click', function() {
                panel.querySelectorAll('.ccwf-hit-cb').forEach(function(cb) {
                    cb.checked = cb.getAttribute('data-confidence') === 'safe';
                });
            });
        }
        var desel = panel.querySelector('#ccwf-desel-all');
        if (desel) {
            desel.addEventListener('click', function() {
                panel.querySelectorAll('.ccwf-hit-cb').forEach(function(cb) {
                    cb.checked = false;
                });
            });
        }
    };

    /**
     * Run the full shift workflow inside a modal container.
     *
     * The modal is expected to have a specific structure with named sub-panels.
     * Steps:
     *   1. show step1 (config) — already visible
     *   2. fetch preview and show step2 (preview + confirm)
     *   3. execute shift
     *   4. (if scantext) show step3 (text review)
     *
     * @param {object} opts Options object.
     * @param {Element} opts.modal       The modal root element.
     * @param {HTMLFormElement} opts.form The shift config form.
     * @param {number}  opts.courseid    Course id.
     * @param {Array}    opts.getTargets Function returning the shift target array.
     * @param {number}  opts.getDelta    Function returning delta in seconds.
     * @param {boolean} opts.getScanText Function returning whether text scan is wanted.
     * @param {Function} opts.onComplete Optional callback when workflow is done.
     */
    var runWorkflow = function(opts) {
        var modal = opts.modal;
        var form = opts.form;
        var courseid = opts.courseid;
        // Values the teacher saw in the preview; the server refuses to write over changed dates.
        var lastExpected = null;

        // Extract all UI labels from modal data-attributes so no
        // hardcoded language strings remain in the JS source.
        var lbl = readLabels(modal);

        var step1 = modal.querySelector('[data-ccwf-step="1"]');
        var step2 = modal.querySelector('[data-ccwf-step="2"]');
        var step3 = modal.querySelector('[data-ccwf-step="3"]');
        var titleEl = modal.querySelector('[data-ccwf-title]');

        /**
         * Switch the visible step panel.
         *
         * @param {string} stepNum Step number ('1', '2', or '3').
         */
        var showStep = function(stepNum) {
            [step1, step2, step3].forEach(function(s) {
                if (s) {
                    s.classList.add('d-none');
                }
            });
            var target = modal.querySelector('[data-ccwf-step="' + stepNum + '"]');
            if (target) {
                target.classList.remove('d-none');
            }
        };

        /**
         * Set the modal title text.
         *
         * @param {string} text New title text.
         */
        var setTitle = function(text) {
            if (titleEl) {
                titleEl.textContent = text;
            }
        };

        // Step 1 → preview
        if (step1) {
            var previewBtn = step1.querySelector('[data-ccwf-action="preview"]');
            if (previewBtn) {
                previewBtn.addEventListener('click', function() {
                    var targets = opts.getTargets ? opts.getTargets() : [];
                    // Fall back to getCmids for manage.php bulk-selection.
                    var previewcmids = [];
                    if (targets.length === 0 && opts.getCmids) {
                        previewcmids = opts.getCmids();
                    }
                    var delta = opts.getDelta();
                    // Validate inline — never open an empty modal.
                    var errEl = step1.querySelector('[data-ccwf-step1-error]');
                    if (errEl) {
                        errEl.textContent = '';
                        errEl.classList.add('d-none');
                    }
                    if (targets.length === 0 && previewcmids.length === 0) {
                        if (errEl) {
                            errEl.textContent = lbl.errNoselect;
                            errEl.classList.remove('d-none');
                        }
                        return;
                    }
                    if (delta === 0) {
                        if (errEl) {
                            errEl.textContent = lbl.errNodelta;
                            errEl.classList.remove('d-none');
                        }
                        return;
                    }
                    var payload = {delta: delta};
                    if (targets.length > 0) {
                        payload.targets = targets;
                    }
                    // Include followdeps so the preview expands dependents.
                    if (opts.getFollowdeps && opts.getFollowdeps()) {
                        payload.followdeps = 1;
                    }
                    previewBtn.disabled = true;
                    previewBtn.textContent = '\u2026';
                    fetchPreview(courseid, 'shift_dates', payload, previewcmids)
                        .then(function(preview) {
                            previewBtn.disabled = false;
                            previewBtn.textContent = lbl.btnPreview;
                            lastExpected = expectedFromPreview(preview);
                    var canExec = (preview.summary.changes || 0) > 0
                        || (preview.summary.skipped || 0) > 0;
                            var html = renderPreviewHtml(preview, lbl);

                            // Scantext checkbox — only shown when changes exist.
                            var scantextRow = (opts.getScanText !== undefined && canExec)
                                ? '<div class="d-flex align-items-start gap-2 mt-3">' +
                                  '<input type="checkbox" class="form-check-input flex-shrink-0" id="ccwf-scantext-cb"' +
                                  ' style="margin:0;float:none;margin-top:0.15rem">' +
                                  '<label class="form-check-label small" for="ccwf-scantext-cb"' +
                                  ' style="margin-left:1.25rem">' +
                                  escHtml(lbl.lblScanText) +
                                  '</label></div>'
                                : '';

                            if (step2) {
                                var previewBodyEl = step2.querySelector('[data-ccwf-preview-body]');
                                Templates.replaceNodeContents(previewBodyEl, html + scantextRow, '');
                                wirePreviewToggles(previewBodyEl);
                                var execBtn = step2.querySelector('[data-ccwf-action="execute"]');
                                if (execBtn) {
                                    // Always reset disabled state when re-entering step2.
                                    execBtn.disabled = false;
                                    execBtn.style.display = canExec ? '' : 'none';
                                }
                            }
                            setTitle(modal.getAttribute('data-label-preview') || '');
                            showStep('2');
                            return null;
                        })
                        .catch(function() {
                            previewBtn.disabled = false;
                            previewBtn.textContent = lbl.btnPreview;
                            return null;
                        });
                });
            }
        }

        // Step 2 → execute
        if (step2) {
            var execBtn = step2.querySelector('[data-ccwf-action="execute"]');
            var backBtn = step2.querySelector('[data-ccwf-action="back"]');
            if (backBtn) {
                backBtn.addEventListener('click', function() {
                    setTitle(modal.getAttribute('data-label-config') || '');
                    showStep('1');
                });
            }
            if (execBtn) {
                execBtn.addEventListener('click', function() {
                    var scantextCb = step2.querySelector('#ccwf-scantext-cb');
                    var doScan = 0;
                    if (scantextCb && scantextCb.checked) {
                        doScan = 1;
                    }
                    execBtn.disabled = true;

                    // Push cmids + delta into form hidden fields.
                    var deltaS = opts.getDelta();
                    // Populate cmids form field for manage.php legacy path.
                    if (opts.getCmids) {
                        var legacycmids = opts.getCmids();
                        var fCmids = form.querySelector('[name="cmids"]') ||
                                     form.querySelector('[id$="shift-cmids"]');
                        if (fCmids) {
                            fCmids.value = legacycmids.join(',');
                        }
                    }
                    var fDays = form.querySelector('[name="delta_days"]');
                    var fHours = form.querySelector('[name="delta_hours"]');
                    var days = Math.trunc(deltaS / 86400);
                    var hours = Math.trunc((deltaS % 86400) / 3600);
                    var minutes = Math.trunc((deltaS % 3600) / 60);
                    if (fDays) {
                        fDays.value = days;
                    }
                    if (fHours) {
                        fHours.value = hours;
                    }
                    var fMinutes = form.querySelector('[name="delta_minutes"]');
                    if (fMinutes) {
                        fMinutes.value = minutes;
                    }

                    // Show loading state in step2 body.
                    var previewBody = step2.querySelector('[data-ccwf-preview-body]');
                    if (previewBody) {
                        var spinnerHtml = '<div class="text-center py-3">' +
                            '<div class="spinner-border spinner-border-sm text-primary" role="status"></div>' +
                            '<p class="small text-muted mt-2 mb-0">' + escHtml(lbl.msgLoading) + '</p>' +
                            '</div>';
                        Templates.replaceNodeContents(previewBody, spinnerHtml, '');
                    }

                    // Closure vars so the flat promise chain can share state across .then() calls.
                    var shiftResult = null;
                    var successHtml = '';

                    doShift(form, doScan, lastExpected)
                        .then(function(result) {
                            shiftResult = result;
                            if (!result.success) {
                                if (previewBody) {
                                    var errDiv = document.createElement('div');
                                    errDiv.className = 'alert alert-danger py-2 small';
                                    errDiv.textContent = result.error || lbl.errGeneric;
                                    clearElement(previewBody);
                                    previewBody.appendChild(errDiv);
                                }
                                execBtn.disabled = false;
                                return null;
                            }
                            var s = result.summary;
                            var shiftedfields = s.fieldcount || s.success;
                            var shiftedacts = s.success;
                            successHtml =
                                '<div class="alert alert-success py-2 mb-2 small">' +
                                '<i class="fa fa-check-circle mr-1"></i>' +
                                '<strong>' + shiftedfields + '</strong> ' +
                                escHtml(lbl.msgShifted) +
                                ' <span class="text-muted">(' + shiftedacts + ' ' + escHtml(lbl.lblActivities) + ')</span>' +
                                (s.error > 0
                                    ? ', <strong class="text-danger">' +
                                      s.error + ' ' + escHtml(lbl.msgErrors) +
                                      '</strong>'
                                    : '') +
                                '</div>';

                            if (doScan === 0) {
                                if (previewBody) {
                                    Templates.replaceNodeContents(previewBody, successHtml, '');
                                }
                                if (execBtn) {
                                    execBtn.classList.add('d-none');
                                }
                                if (backBtn) {
                                    var backBtnClone = backBtn.cloneNode(true);
                                    backBtn.parentNode.replaceChild(backBtnClone, backBtn);
                                    backBtnClone.textContent = lbl.btnClose;
                                    backBtnClone.addEventListener('click', function() {
                                        if (opts.onComplete) {
                                            opts.onComplete(result);
                                        }
                                    });
                                }
                                return null;
                            }

                            // Text scan: show spinner, then return the hits promise.
                            // Returning the promise flattens the chain without nesting.
                            if (previewBody) {
                                var scanSpinner = successHtml +
                                    '<div class="text-center py-2">' +
                                    '<div class="spinner-border spinner-border-sm text-primary" role="status"></div>' +
                                    '<p class="small text-muted mt-2 mb-0">' + escHtml(lbl.lblScanning) + '</p>' +
                                    '</div>';
                                Templates.replaceNodeContents(previewBody, scanSpinner, '');
                            }
                            setTitle(modal.getAttribute('data-label-textreview') || '');
                            return fetchTextHits(courseid);
                        })
                        .then(function(data) {
                            if (!data || !shiftResult) {
                                return null;
                            }
                            var deltaSec = opts.getDelta();
                            // A failed scan is not "no dates in texts" (Local #74).
                            var hitsHtml = data.scanstatus === 'failed'
                                ? '<div class="alert alert-warning small mb-0" role="alert">' +
                                    escHtml(lbl.lblScanFailed) + '</div>'
                                : renderHitsHtml(data.hits, deltaSec, false, lbl);
                            if (step3) {
                                var hitsBodyEl = step3.querySelector('[data-ccwf-hits-body]');
                                var shiftResultEl = step3.querySelector('[data-ccwf-shift-result]');
                                if (hitsBodyEl) {
                                    Templates.replaceNodeContents(hitsBodyEl, hitsHtml, '');
                                }
                                if (shiftResultEl) {
                                    Templates.replaceNodeContents(shiftResultEl, successHtml, '');
                                }
                                var applyBtn3raw = step3.querySelector('[data-ccwf-action="apply-text"]');
                                if (applyBtn3raw) {
                                    var applyBtn3 = applyBtn3raw.cloneNode(true);
                                    applyBtn3raw.parentNode.replaceChild(applyBtn3, applyBtn3raw);
                                    var applyDelta = opts.getDelta();
                                    applyBtn3.addEventListener('click', function() {
                                        var ids = [];
                                        step3.querySelectorAll('.ccwf-hit-cb:checked').forEach(function(cb) {
                                            ids.push(parseInt(cb.getAttribute('data-hitid'), 10));
                                        });
                                        if (ids.length === 0) {
                                            if (opts.onComplete) {
                                                opts.onComplete(shiftResult);
                                            }
                                        } else {
                                            executeApplyText(
                                                applyBtn3,
                                                courseid,
                                                ids,
                                                applyDelta,
                                                shiftResult,
                                                opts.onComplete
                                            );
                                        }
                                    });
                                }
                                wireCtxToggles(step3);
                                showStep('3');
                            }
                            return null;
                        })
                        .catch(function(err) {
                            if (err && previewBody) {
                                var fallbackHtml = (successHtml || '') +
                                    '<p class="small text-muted mt-2 mb-0">' + escHtml(lbl.lblScanFailed) + '</p>';
                                Templates.replaceNodeContents(previewBody, fallbackHtml, '');
                            } else if (previewBody) {
                                var errHtml = '<div class="alert alert-danger py-2 small">' +
                                    escHtml((err && err.message) || lbl.lblErrTitle) + '</div>';
                                Templates.replaceNodeContents(previewBody, errHtml, '');
                            }
                            execBtn.disabled = false;
                            return null;
                        });
                });
            }
        }
    };

    /**
     * Reset the shift modal to step 1 and clear all state.
     * Call this when reopening the modal for a new shift.
     *
     * @param {HTMLElement} modal The modal root element.
     */
    var resetWorkflow = function(modal) {
        var steps = modal.querySelectorAll('[data-ccwf-step]');
        steps.forEach(function(s) {
            s.classList.add('d-none');
        });
        var step1 = modal.querySelector('[data-ccwf-step="1"]');
        if (step1) {
            step1.classList.remove('d-none');
        }
        var previewBody = modal.querySelector('[data-ccwf-preview-body]');
        if (previewBody) {
            clearElement(previewBody);
        }
        var hitsBody = modal.querySelector('[data-ccwf-hits-body]');
        if (hitsBody) {
            clearElement(hitsBody);
        }
        var shiftResult = modal.querySelector('[data-ccwf-shift-result]');
        if (shiftResult) {
            clearElement(shiftResult);
        }
        var titleEl = modal.querySelector('[data-ccwf-title]');
        if (titleEl) {
            titleEl.textContent = modal.getAttribute('data-label-config') || '';
        }
        var errEl = step1 ? step1.querySelector('[data-ccwf-step1-error]') : null;
        if (errEl) {
            errEl.textContent = '';
            errEl.classList.add('d-none');
        }
    };

    return {
        /**
         * Run the shift workflow.
         *
         * @param {object} opts Workflow options (see runWorkflow docs).
         */
        run: runWorkflow,
        /**
         * Reset the modal to step 1 for reuse.
         *
         * @param {HTMLElement} modal The modal root element.
         */
        reset: resetWorkflow,
        /**
         * Render text hits HTML (can be used standalone).
         *
         * @param {object[]} hits Hit objects from get_text_hits.
         * @return {string} HTML string.
         */
        renderHits: renderHitsHtml,
        /**
         * Read the localised UI labels from an element's data-attributes.
         *
         * @param {HTMLElement|null} el Element carrying the data-lbl-* attributes.
         * @return {object} Label map accepted by renderHits().
         */
        readLabels: readLabels,
        /**
         * Wire context-expand toggle buttons inside a panel.
         *
         * @param {Element} panel Container element.
         */
        wireCtx: wireCtxToggles,
    };
});
