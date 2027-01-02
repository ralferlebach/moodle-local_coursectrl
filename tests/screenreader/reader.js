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
 * Two real screen readers behind one interface: Orca on Linux, NVDA on Windows (through Guidepup).
 *
 * Keys go to the operating system, not to the page, so the screen reader handles them as for a person.
 *
 * @module     local_coursectrl/screenreader/reader
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const fs = require('fs');
const { execFileSync } = require('child_process');

/** Orca: reads what it says from its debug log (started by run.sh). */
class Orca {
  /**
   * @param {string} log Debug log of Orca.
   */
  constructor(log) {
    this.log = log;
    this.name = 'Orca';
  }

  /** Nothing to start: run.sh did it. */
  async start() {
    if (!this.phrases().some((phrase) => phrase.startsWith('Screen reader on'))) {
      throw new Error('Orca is not running; use run.sh.');
    }
  }

  /** Nothing to stop. */
  async stop() {}

  /** The log is always current. */
  async refresh() {}

  /**
   * Everything said so far.
   *
   * @returns {string[]} Phrases.
   */
  phrases() {
    return [...fs.readFileSync(this.log, 'utf8').matchAll(/SPEECH OUTPUT: (['"])(.*?)\1 \{/g)].map((m) => m[2]);
  }

  /**
   * Press a key.
   *
   * @param {string} key Tab, Shift+Tab, Enter, Escape, Down, Up, Left, Right, Space.
   */
  async press(key) {
    const names = { Enter: 'Return', Space: 'space', 'Shift+Tab': 'shift+Tab' };
    execFileSync('xdotool', ['key', '--clearmodifiers', names[key] || key]);
  }
}

/** NVDA through Guidepup; the package exists on Windows only. */
class Nvda {
  /** Loads the package. */
  constructor() {
    this.nvda = require('@guidepup/guidepup').nvda;
    this.name = 'NVDA';
    this.said = [];
  }

  /** Start NVDA. */
  async start() {
    await this.nvda.start();
  }

  /** Stop NVDA. */
  async stop() {
    await this.nvda.stop();
  }

  /**
   * Everything said so far.
   *
   * @returns {string[]} Phrases.
   */
  phrases() {
    return this.said;
  }

  /**
   * Press a key.
   *
   * @param {string} key See Orca.
   */
  async press(key) {
    const names = { Down: 'ArrowDown', Up: 'ArrowUp', Left: 'ArrowLeft', Right: 'ArrowRight' };
    await this.nvda.press(names[key] || key);
    await this.refresh();
  }

  /** Fetch what was said meanwhile, for example for a move of the focus. */
  async refresh() {
    this.said = await this.nvda.spokenPhraseLog();
  }
}

module.exports = { create: () => (process.platform === 'win32' ? new Nvda() : new Orca(process.env.ORCA_LOG)) };
