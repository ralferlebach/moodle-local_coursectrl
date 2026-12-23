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
 * Focus, Escape and state of the dialogs (amd/src/dialog.js, #49) with a minimal document.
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

/**
 * Module with a fake document.
 *
 * @returns {object} dialog module, document, factory for elements, key press.
 */
function fixture() {
    const listeners = [];
    const document = {
        activeElement: null,
        body: {classes: new Set(), children: []},
        addEventListener: (type, handler) => listeners.push(handler),
        removeEventListener: (type, handler) => listeners.splice(listeners.indexOf(handler), 1),
    };
    const element = (visible = true) => {
        const attributes = {};
        const classes = new Set();
        const el = {
            style: {}, attributes, classes, isConnected: true, children: [],
            classList: {add: (c) => classes.add(c), remove: (c) => classes.delete(c)},
            setAttribute: (name, value) => {
                attributes[name] = value;
            },
            removeAttribute: (name) => {
                delete attributes[name];
            },
            getClientRects: () => (el.visible ? [1] : []),
            focus: () => {
                document.activeElement = el;
            },
            visible,
        };
        return el;
    };
    const makeDialog = (count = 3) => {
        const dialog = element();
        dialog.title = element();
        dialog.stops = Array.from({length: count}, () => element());
        dialog.querySelector = () => dialog.title;
        dialog.querySelectorAll = () => dialog.stops;
        dialog.contains = (el) => el === dialog.title || dialog.stops.includes(el);
        return dialog;
    };
    document.body.classList = {add: (c) => document.body.classes.add(c), remove: (c) => document.body.classes.delete(c)};
    document.body.appendChild = (el) => document.body.children.push(el);
    document.createElement = () => {
        const el = element();
        el.remove = () => document.body.children.splice(document.body.children.indexOf(el), 1);
        return el;
    };
    let module = null;
    const file = path.join(__dirname, '..', '..', 'amd', 'src', 'dialog.js');
    vm.runInThisContext('(function(define, document) {' + fs.readFileSync(file, 'utf8') + '\n})', {filename: file})(
        (deps, factory) => {
            module = factory();
        }, document);
    const press = (key, shiftKey = false) => {
        const event = {key, shiftKey, prevented: false, preventDefault: () => {
            event.prevented = true;
        }};
        [...listeners].forEach((handler) => handler(event));
        return event.prevented;
    };
    return {module, document, element, makeDialog, press, listeners};
}

test('opening names the state, moves the focus in; closing gives it back', () => {
    const f = fixture();
    const opener = f.element();
    opener.focus();
    const dialog = f.makeDialog();
    f.module.open(dialog);
    assert.equal(dialog.attributes['aria-modal'], 'true');
    assert.equal('aria-hidden' in dialog.attributes, false);
    assert.equal(f.document.activeElement, dialog.title);
    assert.equal(f.document.body.children.length, 1);
    f.press('Escape');
    assert.equal(dialog.attributes['aria-hidden'], 'true');
    assert.equal('aria-modal' in dialog.attributes, false);
    assert.equal(dialog.style.display, 'none');
    assert.equal(f.document.activeElement, opener);
    assert.equal(f.document.body.children.length, 0);
    assert.equal(f.document.body.classes.size, 0);
    assert.equal(f.listeners.length, 0);
});

test('Tab stays inside in both directions and skips what is hidden', () => {
    const f = fixture();
    const dialog = f.makeDialog(4);
    dialog.stops[3].visible = false;
    f.module.open(dialog);
    assert.equal(f.press('Tab'), false, 'From the title the browser goes on by itself');
    dialog.stops[2].focus();
    assert.equal(f.press('Tab'), true);
    assert.equal(f.document.activeElement, dialog.stops[0]);
    assert.equal(f.press('Tab', true), true);
    assert.equal(f.document.activeElement, dialog.stops[2]);
    dialog.stops[1].focus();
    assert.equal(f.press('Tab'), false);
    // Focus lost to the page behind: the next Tab comes back.
    f.element().focus();
    assert.equal(f.press('Tab'), true);
    assert.equal(f.document.activeElement, dialog.stops[0]);
});

test('a second dialog replaces the first and still knows the opener', () => {
    const f = fixture();
    const opener = f.element();
    opener.focus();
    const [first, second] = [f.makeDialog(), f.makeDialog()];
    f.module.open(first);
    f.module.open(second);
    assert.equal(first.attributes['aria-hidden'], 'true');
    assert.equal(f.document.body.children.length, 1);
    assert.equal(f.listeners.length, 1);
    f.module.close(first);
    assert.equal(second.attributes['aria-modal'], 'true', 'Closing the other one changes nothing');
    f.module.close(second);
    assert.equal(f.document.activeElement, opener);
});

test('Escape calls the own close function; changed content keeps the focus inside', () => {
    const f = fixture();
    const dialog = f.makeDialog();
    let closed = 0;
    f.module.open(dialog, () => {
        closed++;
    });
    dialog.stops[0].focus();
    f.module.changed(dialog);
    assert.equal(f.document.activeElement, dialog.stops[0]);
    dialog.stops[0].visible = false;
    f.module.changed(dialog);
    assert.equal(f.document.activeElement, dialog.title);
    f.press('Escape');
    assert.equal(closed, 1);
});
