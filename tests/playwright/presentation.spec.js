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
 * User stories: every page on every screen, in both themes, dark and with high contrast (#49).
 *
 * @module     local_coursectrl/presentation.spec
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { loginAs, open, env, expectAccessible, setDark, shot, axe } = require('./helpers');
const { withKey } = require('./session');

const PAGES = [
  ['dashboard', 'index.php', ''],
  ['consistency', 'checks.php', '&tab=consistency'],
  ['risks', 'checks.php', '&tab=risks&run=1'],
  ['simulation', 'checks.php', '&tab=simulation'],
  ['timeline', 'timeline.php', '&showpast=1'],
  ['dependencies', 'dependencies.php', ''],
  ['manage', 'manage.php', ''],
  ['history', 'history.php', ''],
  ['my learning', 'mylearning.php', ''],
];
const MAIN = '#region-main';
const THEMES = env('COURSECTRL_THEMES').split(',');

/**
 * Hooks for scripts and tests, module and icon names: no styles. form-control-feedback and help-icon
 * come from Moodle's own form; form-switch is a plain checkbox where the theme has Bootstrap 4.
 */
const HOOKS = /^(coursectrl-|local[_-]coursectrl|form-control-feedback$|help-icon$|form-switch$|cc-|cc$|ccwf-|fa$|fa-|icon$|iconsize|activityicon|month-current|js-|gantt|mform|fitem|felement|col-form|id_|ftoggler|fcontainer|modicon|badge-)/;

/**
 * Open a page of the plugin.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string[]} entry Entry of PAGES.
 * @param {string} theme Theme.
 * @returns {Promise<void>}
 */
async function visit(page, [, path, query], theme) {
  await open(page, await withKey(page, `/local/coursectrl/${path}?courseid=${env('COURSECTRL_SHIFTCOURSEID')}${query}&theme=${theme}`));
  expect(await page.evaluate(() => M.cfg.theme)).toBe(theme);
}

/**
 * Serious and critical findings of axe in the content region, one line each.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @returns {Promise<string[]>}
 */
async function findings(page) {
  const { violations } = await axe(page, MAIN);
  return violations.filter((v) => ['serious', 'critical'].includes(v.impact)).flatMap((v) => v.nodes.map((node) => {
    const data = node.any[0]?.data;
    return `${v.id}: ${node.html.slice(0, 150)} ${data?.fgColor ? `${data.fgColor} on ${data.bgColor}` : ''}`;
  }));
}

for (const theme of THEMES) {
  for (const width of [320, 360, 768, 1280]) {
    test(`${theme}, ${width} px: all pages fit and are accessible`, async ({ page }) => {
      test.setTimeout(300000);
      await page.setViewportSize({ width, height: 900 });
      await loginAs(page, env('COURSECTRL_SHIFTTEACHER'), env('COURSECTRL_PASSWORD'));
      for (const entry of PAGES) {
        await visit(page, entry, theme);
        // Nothing sticks out of the page; wide tables and diagrams scroll in their own region.
        const wide = await page.locator(MAIN).evaluate((main) => {
          const limit = document.documentElement.clientWidth + 1;
          const scrolls = (el) => {
            for (let p = el.parentElement; p; p = p.parentElement) {
              if (/(auto|scroll|hidden)/.test(getComputedStyle(p).overflowX) && p.getBoundingClientRect().right <= limit) {
                return true;
              }
            }
            return false;
          };
          return [...main.querySelectorAll('*')].filter((el) => {
            const box = el.getBoundingClientRect();
            return box.width > 0 && box.height > 0 && box.right > limit && !el.closest('.sr-only, .visually-hidden') && !scrolls(el);
          }).slice(0, 3).map((el) => el.outerHTML.slice(0, 160));
        });
        expect.soft(wide, `${entry[0]} at ${width}`).toEqual([]);
        // Magnifier and cog can be clicked, however long the name beside them is.
        const covered = await page.locator(`${MAIN} a[data-link="view"]:visible, ${MAIN} a[data-link="settings"]:visible`)
          .evaluateAll((els) => els.filter((el) => {
            el.scrollIntoView({ block: 'center', behavior: 'instant' });
            const box = el.getBoundingClientRect();
            const hit = document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2);
            return !el.contains(hit);
          }).map((el) => el.outerHTML.slice(0, 160)));
        expect.soft(covered, `${entry[0]} at ${width}: icons`).toEqual([]);
        expect.soft(await findings(page), `${entry[0]}: axe`).toEqual([]);
        await shot(page, `${theme}-${width}-${entry[0]}`);
      }
    });
  }

  test(`${theme}: every style class the pages use exists in this theme`, async ({ page }) => {
    test.setTimeout(200000);
    await loginAs(page, env('COURSECTRL_SHIFTTEACHER'), env('COURSECTRL_PASSWORD'));
    const missing = {};
    for (const entry of PAGES) {
      await visit(page, entry, theme);
      const found = await page.evaluate((selector) => {
        const defined = new Set();
        const collect = (rules) => {
          for (const rule of rules) {
            for (const match of (rule.selectorText || '').matchAll(/\.((?:[\w-]|\\.)+)/g)) {
              defined.add(match[1].replace(/\\/g, ''));
            }
            if (rule.cssRules) {
              collect(rule.cssRules);
            }
          }
        };
        [...document.styleSheets].forEach((sheet) => collect(sheet.cssRules));
        const root = document.querySelector(`${selector} [role="main"]`);
        const elements = [...root.querySelectorAll('*')];
        // Pairs for both Bootstrap versions: enough when one of them exists on the same element.
        const partner = (c) => [c.replace(/^(m|p)s(?=-|$)/, '$1l'), c.replace(/^(m|p)e(?=-|$)/, '$1r'),
          c.replace(/^(m|p)l(?=-|$)/, '$1s'), c.replace(/^(m|p)r(?=-|$)/, '$1e'), c.replace(/^float-end$/, 'float-right'),
          c.replace(/^float-right$/, 'float-end'), c.replace(/^sr-only$/, 'visually-hidden'),
          c.replace(/^visually-hidden$/, 'sr-only'), c.replace(/^custom-select$/, 'form-select'),
          c.replace(/^form-select/, 'custom-select'), c.replace(/^btn-close$/, 'close'), c.replace(/^close$/, 'btn-close')]
          .filter((p) => p !== c);
        const names = new Set();
        elements.forEach((el) => el.classList.forEach((c) => {
          if (!defined.has(c) && !partner(c).some((p) => el.classList.contains(p) && defined.has(p))) {
            names.add(c);
          }
        }));
        return [...names];
      }, MAIN);
      found.filter((name) => !HOOKS.test(name)).forEach((name) => {
        (missing[name] ??= []).push(entry[0]);
      });
    }
    expect(missing).toEqual({});
  });
}

for (const [name, media, dark] of [['dark', { colorScheme: 'dark' }, true], ['high contrast', { forcedColors: 'active' }, false]]) {
  test(`${name}: all pages stay readable`, async ({ page }) => {
    test.setTimeout(200000);
    await page.emulateMedia(media);
    await loginAs(page, env('COURSECTRL_SHIFTTEACHER'), env('COURSECTRL_PASSWORD'));
    for (const entry of PAGES) {
      await visit(page, entry, 'boost');
      if (dark) {
        test.skip(!await setDark(page), 'Moodle itself is not readable with dark colours in this release');
      }
      expect.soft(await findings(page), `${entry[0]}: axe`).toEqual([]);
      await shot(page, `${name}-${entry[0]}`);
    }
  });
}

/**
 * A dialog behaves as one: name, state, focus inside in both directions, Escape, focus back.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string} id Id of the dialog.
 * @param {import('@playwright/test').Locator} opener Button that opens it.
 * @returns {Promise<void>}
 */
async function checkDialog(page, id, opener) {
  const dialog = page.locator(`#${id}`);
  // Twice: closing leaves nothing behind that a second opening would add to.
  for (let round = 0; round < 2; round++) {
    await opener.focus();
    await page.keyboard.press('Enter');
    await expect(dialog).toBeVisible();
    await expect(dialog).toHaveAttribute('aria-modal', 'true');
    await expect(page.getByRole('dialog', { name: /./ })).toHaveCount(1);
    await expect(page.locator('.modal-backdrop')).toHaveCount(1);
    await expect(dialog.locator('.modal-title')).toBeFocused();
    await expect(dialog.locator('.fa-spinner, .spinner-border')).toHaveCount(0);
    if (round === 0) {
      await expectAccessible(page, `#${id}`);
      const box = await dialog.locator('.modal-content').boundingBox();
      expect(box.x + box.width).toBeLessThanOrEqual(page.viewportSize().width + 1);
      for (const key of ['Tab', 'Shift+Tab']) {
        for (let i = 0; i < 20; i++) {
          await page.keyboard.press(key);
          const inside = await dialog.evaluate((el) => el.contains(document.activeElement));
          expect(inside, `${key} ${i + 1} left ${id}`).toBe(true);
        }
      }
    }
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await expect(page.locator('.modal-backdrop')).toHaveCount(0);
    await expect(opener).toBeFocused();
  }
}

for (const [name, width, height, theme] of [
  ['200 % zoom of 1280 px', 640, 360, 'boost'], ['320 px', 320, 700, 'boost'], [`1280 px, ${THEMES.at(-1)}`, 1280, 800, THEMES.at(-1)],
]) {
  test(`${name}: every dialog can be used with the keyboard, keeps the focus inside and gives it back`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await loginAs(page, env('COURSECTRL_SHIFTTEACHER'), env('COURSECTRL_PASSWORD'));
    await visit(page, PAGES[4], theme);
    const days = page.locator('[data-region="local_coursectrl-days"]');
    await checkDialog(page, 'coursectrl-shift-dialog', days.locator('[data-action="shift-entry"]').first());
    await checkDialog(page, 'coursectrl-delete-dialog', days.locator('[data-action="delete-entry"]').first());
    await visit(page, PAGES[6], theme);
    await page.locator('input[name="cmids[]"]').first().check();
    await page.locator('#coursectrl-delta-days').fill('1');
    await checkDialog(page, 'coursectrl-manage-shift-dialog', page.locator('#coursectrl-preview-btn'));
  });
}

test('from the preview back to the settings the focus stays in the dialog', async ({ page }) => {
  await loginAs(page, env('COURSECTRL_SHIFTTEACHER'), env('COURSECTRL_PASSWORD'));
  await visit(page, PAGES[4], 'boost');
  await page.locator('[data-region="local_coursectrl-days"] [data-action="shift-entry"]').first().click();
  const dialog = page.locator('#coursectrl-shift-dialog');
  await dialog.locator('#coursectrl-shift-delta-days').fill('1');
  for (const action of ['preview', 'back']) {
    const button = dialog.locator(`[data-ccwf-action="${action}"]`);
    await button.focus();
    await page.keyboard.press('Enter');
    await expect(button).toBeHidden();
    await expect.poll(() => dialog.evaluate((el) => el.contains(document.activeElement))).toBe(true);
  }
  await expect(dialog.locator('#coursectrl-shift-delta-days')).toHaveValue('1');
});

test('with the keyboard from a calendar day to its dates', async ({ page }) => {
  await loginAs(page, env('COURSECTRL_TEACHER'), env('COURSECTRL_PASSWORD'));
  await open(page, `/local/coursectrl/timeline.php?courseid=${env('COURSECTRL_COURSEID')}`);
  const calendar = page.locator('[data-region="local_coursectrl-calrow"]');
  await expect(calendar.locator('[aria-current="date"]')).toHaveCount(1);
  const day = calendar.locator('a.coursectrl-cal-daylink').first();
  const key = await day.getAttribute('data-daykey');
  await day.focus();
  await page.keyboard.press('Enter');
  await expect(page.locator(`#day-${key}`)).toBeFocused();
  await expectAccessible(page, '[data-region="local_coursectrl-calrow"]');
  // From the dashboard the same day leads to the same place.
  await open(page, `/local/coursectrl/index.php?courseid=${env('COURSECTRL_COURSEID')}`);
  await page.locator(`a.coursectrl-cal-daylink[href*="focus_day=${key}"]`).click();
  await expect(page.locator(`#day-${key}`)).toBeInViewport();
});

test('after a shift the history explains its effect, on every screen and as a file', async ({ page }) => {
  await loginAs(page, env('COURSECTRL_SHIFTTEACHER'), env('COURSECTRL_PASSWORD'));
  await visit(page, PAGES[4], 'boost');
  await page.locator('[data-region="local_coursectrl-days"] li', { hasText: 'Spring elapsed' })
    .locator('[data-action="shift-entry"]').click();
  const dialog = page.locator('#coursectrl-shift-dialog');
  await dialog.locator('#coursectrl-shift-delta-days').fill('1');
  await dialog.locator('[data-ccwf-action="preview"]').click();
  const executed = page.waitForResponse((r) => r.url().includes('/local/coursectrl/shift.php'));
  await dialog.locator('[data-ccwf-step="2"] [data-ccwf-action="execute"]').click();
  await executed;
  // The dialog says that this is the result now, and the focus is still in it.
  await expect(dialog.locator('[data-ccwf-title]')).toHaveText('Execution result');
  await expect(dialog.locator('[data-ccwf-title]')).toBeFocused();
  await visit(page, PAGES[7], 'boost');
  await expect(page.locator('[data-region="local_coursectrl-history"]')).toContainText('Executed');
  await page.locator('[data-region="local_coursectrl-history-impact"]').first().click();
  const report = page.locator('[data-region="local_coursectrl-impact"]');
  const row = report.locator('tr', { hasText: 'Spring elapsed' }).first();
  await expect(row).toContainText('changed by this action');
  await expect(row.locator('[data-link="position"]')).toBeVisible();
  await expect(report).toContainText('No real learner data is used');
  for (const width of [320, 1280]) {
    await page.setViewportSize({ width, height: 900 });
    expect(await findings(page), `${width} px`).toEqual([]);
    expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
    await shot(page, `effect-${width}`, { fullPage: true });
  }
  const download = page.waitForEvent('download');
  await report.getByRole('link', { name: 'Download as JSON' }).click();
  const data = JSON.parse(require('node:fs').readFileSync(await (await download).path(), 'utf8'));
  expect(data.format).toBe('local_coursectrl/impact');
  expect(data.comparisons.execute.items.length).toBeGreaterThan(0);
  // Undone from the history: the second comparison shows the way back, and the date is the old one.
  await page.locator('[data-link="back"]').click();
  page.once('dialog', (d) => d.accept());
  await page.locator('a.btn-outline-danger[href*="rollback.php"]').first().click();
  await expect(page.locator('.alert-success').first()).toBeVisible();
  await page.locator('[data-region="local_coursectrl-history-impact"]').first().click();
  await expect(report.locator('section')).toHaveCount(2);
  const back = report.locator('section').nth(1).locator('tr', { hasText: 'Due date' });
  await expect(back.locator('td').nth(2)).toHaveText(await row.locator('td').nth(1).innerText());
});
