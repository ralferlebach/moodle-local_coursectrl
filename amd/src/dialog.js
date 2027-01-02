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
 * Behaviour that all dialogs of the plugin share (#49): name and state for screen readers, focus inside
 * while open, Escape, one backdrop, and the focus back where it came from.
 *
 * @module     local_coursectrl/dialog
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define([], function() {

    'use strict';

    /** @var {string} Elements that can have the focus. */
    var FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), '
        + 'select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

    /** @var {object|null} The open dialog: element, opener, backdrop, close. */
    var current = null;

    /**
     * Elements of the open dialog that can have the focus and are visible, in tab order.
     *
     * @returns {HTMLElement[]}
     */
    var stops = function() {
        return Array.from(current.element.querySelectorAll(FOCUSABLE)).filter(function(el) {
            return el.getClientRects().length > 0;
        });
    };

    /**
     * Focus the title: read first, and Tab continues with the content.
     */
    var focusTitle = function() {
        var title = current && current.element.querySelector('.modal-title');
        if (title) {
            title.setAttribute('tabindex', '-1');
            title.focus();
        }
    };

    /**
     * Keys while a dialog is open.
     *
     * @param {KeyboardEvent} e Event.
     */
    var onKey = function(e) {
        if (!current) {
            return;
        }
        if (e.key === 'Escape') {
            e.preventDefault();
            current.close();
            return;
        }
        if (e.key !== 'Tab') {
            return;
        }
        var list = stops();
        if (!list.length) {
            e.preventDefault();
            return;
        }
        var index = list.indexOf(document.activeElement);
        var inside = current.element.contains(document.activeElement);
        if (e.shiftKey ? index <= 0 : !inside || index === list.length - 1) {
            e.preventDefault();
            list[e.shiftKey ? list.length - 1 : 0].focus();
        }
    };

    /**
     * Close a dialog and give the focus back.
     *
     * @param {HTMLElement} element Dialog.
     */
    var close = function(element) {
        element.style.display = 'none';
        element.classList.remove('show');
        element.setAttribute('aria-hidden', 'true');
        element.removeAttribute('aria-modal');
        if (!current || current.element !== element) {
            return;
        }
        var opener = current.opener;
        current.backdrop.remove();
        current = null;
        document.body.classList.remove('modal-open');
        document.removeEventListener('keydown', onKey, true);
        if (opener && opener.isConnected) {
            opener.focus();
        }
    };

    /**
     * Open a dialog; another open one is closed first.
     *
     * @param {HTMLElement} element Dialog.
     * @param {Function} [onclose] Called for Escape instead of closing only.
     */
    var open = function(element, onclose) {
        var opener = document.activeElement;
        if (current) {
            opener = current.opener;
            close(current.element);
        }
        var backdrop = document.createElement('div');
        backdrop.className = 'modal-backdrop fade show';
        document.body.appendChild(backdrop);
        document.body.classList.add('modal-open');
        element.style.display = 'block';
        element.classList.add('show');
        element.removeAttribute('aria-hidden');
        element.setAttribute('aria-modal', 'true');
        current = {element: element, opener: opener, backdrop: backdrop, close: onclose || function() {
            close(element);
        }};
        document.addEventListener('keydown', onKey, true);
        focusTitle();
    };

    /**
     * After the content of an open dialog changed: keep the focus in it.
     *
     * @param {HTMLElement} element Dialog.
     */
    var changed = function(element) {
        if (current && current.element === element && stops().indexOf(document.activeElement) === -1) {
            focusTitle();
        }
    };

    return {
        open: open,
        close: close,
        changed: changed
    };
});
