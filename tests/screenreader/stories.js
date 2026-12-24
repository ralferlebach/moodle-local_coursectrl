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
 * What a person with a screen reader hears in Course Control Hub, the dates block and Learn Tip.
 *
 * Usage: node stories.js <report.md>, inside run.sh; needs the variables of the three seed.php.
 * Every step is one key or one move of the focus; the words in the lists must be spoken for it. The report
 * holds the complete transcript. Exit status 1 when something was not said.
 *
 * @module     local_coursectrl/screenreader/stories
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const fs = require('fs');
const path = require('path');
const { create } = require('./reader');
const { chromium, firefox } = require(path.join(process.env.PLAYWRIGHT_DIR, 'node_modules/@playwright/test'));
const { loginAs, open, env } = require(path.join(process.env.PLAYWRIGHT_DIR, 'helpers'));

const reader = create();
const lines = [];
let failed = 0;
const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

/**
 * Wait until the reader has nothing more to say, for example about a page that has just loaded.
 *
 * @returns {Promise<void>}
 */
async function quiet() {
  let count = -1;
  for (let i = 0; i < 20 && count !== reader.phrases().length; i++) {
    count = reader.phrases().length;
    await wait(1200);
    await reader.refresh();
  }
}

/**
 * Open a page and let the reader finish what it says about it.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string} url Address.
 * @returns {Promise<void>}
 */
async function visit(page, url) {
  await open(page, url);
  await page.bringToFront();
  // A click into the page, as a person would do; from then on keys belong to the page.
  await page.mouse.click(700, 30);
  await quiet();
}

/**
 * Do one step and check what is said for it.
 *
 * A reader driven by a program sometimes misses an event that comes while it is still busy. A step is then
 * repeated from its start; it counts only when one try says everything. The report tells the number of tries.
 *
 * @param {string} what Description for the report.
 * @param {Function} action The key or move.
 * @param {RegExp[]} expected Each must match something said for this step.
 * @param {Function|null} restore Brings the page back to the state before the step.
 * @returns {Promise<string>} Everything said, joined.
 */
async function step(what, action, expected, restore = null) {
  let said = [];
  let missing = [];
  let tries = 0;
  do {
    if (tries++ && restore) {
      await restore();
      await quiet();
    }
    const before = reader.phrases().length;
    await action();
    let seen = -1;
    for (let i = 0; i < 16; i++) {
      await wait(250);
      await reader.refresh();
      const now = reader.phrases().slice(before);
      if (now.length === seen && expected.every((e) => e.test(now.join(' | ')))) {
        break;
      }
      seen = now.length;
    }
    said = reader.phrases().slice(before).filter((phrase) => !/^(tab|left shift|shift|return|enter|escape|down|up|space|left|right)$/i.test(phrase));
    missing = expected.filter((e) => !e.test(said.join(' | ')));
  } while (missing.length && tries < 5);
  failed += missing.length;
  lines.push(`| ${what} | ${said.join(' ▸ ').replace(/\|/g, '/')} | ${tries} | ${missing.length ? `MISSING ${missing.join(', ')}` : 'ok'} |`);
  console.log(lines.at(-1));
  return said.join(' | ');
}

/**
 * Start a story.
 *
 * @param {string} title Title.
 */
function story(title) {
  lines.push('', `### ${title}`, '', '| Step | Spoken | Tries | Result |', '|---|---|---|---|');
}

const press = (key) => () => reader.press(key);
const name = (text) => new RegExp(text.trim().replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));

/**
 * The focus reaches an element (that Tab leads there in this order is tested in tests/playwright).
 *
 * @param {string} what Description.
 * @param {import('@playwright/test').Locator} target Element.
 * @param {RegExp[]} expected What must be said.
 * @returns {Promise<string>}
 */
function reach(what, target, expected) {
  return step(what, () => target.focus(), expected, () => target.evaluate(() => document.activeElement.blur()));
}

/**
 * Links of an activity: name, magnifier, cog, and where they lead.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string} lang Language.
 */
async function links(page, lang) {
  const words = lang === 'de' ? { view: /Aktivität öffnen/, settings: /Einstellungen/ } : { view: /Open activity/, settings: /Settings/ };
  story(`Links of an activity on the timeline (${lang}), #54, #64`);
  await visit(page, `/local/coursectrl/timeline.php?courseid=${env('COURSECTRL_SHIFTCOURSEID')}&showpast=1&lang=${lang}`);
  const list = page.locator('[data-region="local_coursectrl-days"]');
  const link = (kind) => list.locator(`a[data-link="${kind}"]`).first();
  await link('position').evaluate((el) => el.closest('details')?.setAttribute('open', ''));
  const activity = name(await link('position').textContent());
  await reach('Name', link('position'), [activity, /link/i]);
  await reach('Magnifier', link('view'), [words.view, activity, /link/i]);
  await reach('Cog', link('settings'), [words.settings, activity, /link/i]);
  const targets = { position: /section|course|abschnitt|kurs/i, view: activity, settings: /edit|bearbeiten|aktualisier/i };
  for (const [kind, target] of Object.entries(targets)) {
    let popup = null;
    const close = async () => {
      await popup?.close();
      await page.bringToFront();
      await link(kind).focus();
    };
    await link(kind).focus();
    await quiet();
    await step(`Enter on "${kind}"`, async () => {
      [popup] = await Promise.all([page.context().waitForEvent('page'), reader.press('Enter')]);
      await popup.waitForLoadState('load');
    }, [target], close);
    if (kind === 'position') {
      // The reader stands at the place in the course: from there one line on and back is the activity.
      await step('Down, then Up in the course', async () => {
        await reader.press('Down');
        await wait(1500);
        await reader.press('Up');
      }, [activity], async () => {
        await close();
        await quiet();
        [popup] = await Promise.all([page.context().waitForEvent('page'), reader.press('Enter')]);
        await popup.waitForLoadState('load');
      });
    }
    await close();
  }
}

/**
 * The dialog to move a date.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function dialog(page) {
  story('Dialog to move a date, #49');
  await visit(page, `/local/coursectrl/timeline.php?courseid=${env('COURSECTRL_SHIFTCOURSEID')}&showpast=1&lang=en`);
  const opener = page.locator('[data-region="local_coursectrl-days"] [data-action="shift-entry"]').first();
  const box = page.locator('#coursectrl-shift-dialog');
  await opener.evaluate((el) => el.closest('details')?.setAttribute('open', ''));
  await reach('Button', opener, [/Shift/, /button/i]);
  // Orca says "dialog" with the title or with the first control in it.
  const start = lines.length;
  await step('Enter opens the dialog', press('Enter'), [name(await box.locator('.modal-title').textContent())], async () => {
    if (await box.isVisible()) {
      await page.keyboard.press('Escape');
      await box.waitFor({ state: 'hidden' });
    }
    await opener.focus();
  });
  await step('Tab to the close button', press('Tab'), [/Close/, /button/i], () => box.locator('.modal-title').focus());
  for (const [field, word] of [['days', /days/i], ['hours', /hours/i], ['minutes', /minutes/i]]) {
    await reach(`Field for ${field}`, box.locator(`#coursectrl-shift-delta-${field}`), [word, /spin|entry|edit/i]);
  }
  if (!/dialog/i.test(lines.slice(start).join(' '))) {
    failed++;
    lines.push('| The dialog is announced as one | – | – | MISSING |');
  }
  await step('Escape returns to the button', press('Escape'), [/Shift/, /button/i], async () => {
    await opener.focus();
    await page.keyboard.press('Enter');
    await box.waitFor({ state: 'visible' });
  });
  if (!(await opener.evaluate((el) => el === document.activeElement))) {
    failed++;
    lines.push('| The focus is on the button | – | – | MISSING |');
  }
}

/**
 * The block with the dates of the course.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function dates(page) {
  story('Dates block, Dates #7');
  const block = page.locator('[data-region="block-coursectrldates"]');
  await visit(page, `/course/view.php?id=${env('COURSECTRLDATES_COURSEID')}&lang=en`);
  await reach('A day with dates in the calendar', block.locator('a.coursectrl-cal-daylink, [data-daykey] a, a[data-daykey]').first(), [/\d{4}: \d+ date/, /link/i]);
  const entry = block.locator('[data-region="coursectrldates-eventlist"] li').filter({ hasText: 'Essay due soon' });
  await reach('Name of an entry', entry.locator('[data-link="position"]'), [/Essay due soon/, /link/i]);
  await reach('Magnifier', entry.locator('[data-link="view"]'), [/Open activity/, /Essay due soon/, /link/i]);
  await reach('Cog', entry.locator('[data-link="settings"]'), [/Settings/, /Essay due soon/, /link/i]);
  await visit(page, `/course/view.php?id=${env('COURSECTRLDATES_NEWCOURSEID')}&lang=en`);
  const splash = block.locator('[data-region="coursectrldates-splash"]');
  await reach('Assistant: check now', splash.locator('a, button').first(), [/Check dates now/, /button|link/i]);
  await reach('Assistant: later', splash.locator('[data-action="defer-help"]'), [/Later/, /button/i]);
}

/**
 * The Learn Tip block of a learner.
 *
 * @param {import('@playwright/test').Page} page Page.
 */
async function learntip(page) {
  const block = page.locator('[data-region="block_coursectrllearntip-content"]');
  story('Learn Tip: the next step, Learn Tip #2');
  const course = `/course/view.php?id=${env('LEARNTIP_COURSEID')}&lang=en`;
  await visit(page, course);
  const tip = block.locator('[data-region="block_coursectrllearntip-tiplink"]');
  await reach('The recommended activity', tip, [/First steps/, /link/i]);
  await step('Enter opens the activity', press('Enter'), [/First steps/], async () => {
    await visit(page, course);
    await tip.focus();
  });
  story('Learn Tip: the matrix, Learn Tip #6, #8');
  await visit(page, `/course/view.php?id=${env('LEARNTIP_MATRIXID')}&lang=en`);
  const filters = block.locator('[data-region="block_coursectrllearntip-filters"] button');
  await reach('The active filter', filters.first(), [/toggle button/i, /pressed/i]);
  await reach('Another filter', filters.nth(1), [/toggle button/i, /not pressed/i]);
  await step('Space switches it', press('Space'), [/pressed/i], async () => {
    await filters.first().click();
    await filters.nth(1).focus();
  });
  await filters.first().click();
  const tiles = block.locator('[data-region="block_coursectrllearntip-tile"] a');
  await reach('First tile', tiles.first(), [/open|locked|over/i, /completed|completion/i, /graded|grade/i]);
  for (let i = 1; i < 5; i++) {
    const label = name((await tiles.nth(i).getAttribute('aria-label')).split(':')[0]);
    await step('Right', press('Right'), [label], async () => {
      await tiles.nth(i - 1).evaluate((el) => el.blur());
      await tiles.nth(i - 1).focus();
    });
  }
  await step('Enter shows the details', press('Enter'), [/expanded/i], async () => {
    await page.keyboard.press('Escape');
    await tiles.nth(4).focus();
  });
}

(async () => {
  await reader.start();
  const browser = process.platform === 'win32'
    ? await firefox.launch({ headless: false })
    : await chromium.launch({ headless: false, args: ['--force-renderer-accessibility', '--no-sandbox', '--kiosk', '--disable-features=Translate,TranslateUI'] });
  const session = async (user, password, base, stories) => {
    const context = await browser.newContext({ baseURL: base, viewport: null, locale: 'en-GB' });
    const page = await context.newPage();
    await page.bringToFront();
    await loginAs(page, user, password);
    for (const run of stories) {
      try {
        await run(page);
      } catch (error) {
        failed++;
        lines.push(`| – | – | – | ERROR ${String(error.message).split('\n')[0]} |`);
        console.error(error);
      }
    }
    await context.close();
  };
  const base = env('COURSECTRL_BASE_URL');
  await session(env('COURSECTRL_SHIFTTEACHER'), env('COURSECTRL_PASSWORD'), base,
    [(p) => links(p, 'en'), (p) => links(p, 'de'), dialog]);
  if (process.env.DATES_TEACHER) {
    await session(env('DATES_TEACHER'), env('DATES_PASSWORD'), base, [dates]);
  }
  if (process.env.LEARNTIP_STUDENT) {
    await session(env('LEARNTIP_STUDENT'), env('LEARNTIP_PASSWORD'), base, [learntip]);
  }
  await browser.close();
  await reader.stop();
  const head = [`# Spoken by ${reader.name}`, '', `${new Date().toISOString()}, ${base}, ${failed} missing.`];
  fs.writeFileSync(process.argv[2], `${head.concat(lines).join('\n')}\n`);
  process.exit(failed ? 1 : 0);
})();
