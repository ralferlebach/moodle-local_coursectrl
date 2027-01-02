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
 * User story: every page leads to the same three places of an activity (issues #64, #54).
 *
 * @module     local_coursectrl/navigation.spec
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { loginAs, open, env } = require('./helpers');
const { withKey } = require('./session');

/**
 * Open a link of a page in the same tab and return the page.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {import('@playwright/test').Locator} link Link.
 * @returns {Promise<void>}
 */
async function follow(page, link) {
  await link.evaluate((el) => el.removeAttribute('target'));
  await link.focus();
  await page.keyboard.press('Enter');
}

/** User that is logged in, to log in only when it changes. */
let current = '';

test.beforeEach(() => {
  current = '';
});

/**
 * Log in unless this user is logged in already.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string} user User name.
 * @returns {Promise<void>}
 */
async function loginOnce(page, user) {
  if (current !== user) {
    // Leave the page first: its scripts would notice the ended session and redirect in between.
    await page.goto('about:blank');
    await page.context().clearCookies();
    await loginAs(page, user, env('COURSECTRL_PASSWORD'));
    current = user;
  }
}

const PAGES = [
  ['dashboard', 'index.php', 'COURSECTRL_COURSEID'],
  ['checks, consistency', 'checks.php', 'COURSECTRL_COURSEID', '&tab=consistency'],
  ['checks, risks', 'checks.php', 'COURSECTRL_COURSEID', '&tab=risks&run=1'],
  ['simulation', 'checks.php', 'COURSECTRL_COURSEID', '&tab=simulation'],
  ['timeline', 'timeline.php', 'COURSECTRL_SHIFTCOURSEID', '&showpast=1'],
  ['dependencies', 'dependencies.php', 'COURSECTRL_COURSEID'],
  ['manage', 'manage.php', 'COURSECTRL_SHIFTCOURSEID'],
  ['history', 'history.php', 'COURSECTRL_SHIFTCOURSEID'],
];
/** Pages that list activities with all three links. */
const FULL = ['dashboard', 'checks, consistency', 'checks, risks', 'timeline'];
const TARGETS = {
  position: /\/course\/(view|section)\.php\?[^#]*(#(module|section)-\d+)?$/,
  view: /\/mod\/[a-z0-9]+\/view\.php\?id=\d+$/,
  settings: /\/course\/(modedit\.php\?update=\d+|editsection\.php\?id=\d+)/,
};

/**
 * All links of one kind on the page.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string} kind position, view or settings.
 * @returns {Promise<object[]>} href, name, target and rel of each link.
 */
function links(page, kind) {
  return page.locator(`#region-main a[data-link="${kind}"]`).evaluateAll((els) => els.map((el) => ({
    href: el.href, label: el.getAttribute('aria-label') || el.textContent.trim(), title: el.title,
    target: el.target, rel: el.rel,
  })));
}

for (const lang of ['en', 'de']) {
  test(`${lang}: every page leads back and to the course, and every link of a kind has the same kind of target`,
    async ({ page }) => {
      test.setTimeout(240000);
      const visited = new Set();
      for (const [name, path, course, query] of PAGES) {
        const id = env(course);
        await loginOnce(page, course === 'COURSECTRL_COURSEID' ? env('COURSECTRL_TEACHER') : env('COURSECTRL_SHIFTTEACHER'));
        await open(page, await withKey(page, `/local/coursectrl/${path}?courseid=${id}${query || ''}&lang=${lang}`));
        const back = page.locator('[data-region="local_coursectrl-wayback"] [data-link="back"]');
        const tocourse = page.locator('[data-region="local_coursectrl-wayback"] [data-link="course"]');
        await expect(tocourse, name).toHaveText(lang === 'de' ? 'Zum Kurs' : 'To the course');
        await expect(tocourse).toHaveClass(/btn-outline-secondary/);
        await expect(back, name).toHaveCount(name === 'dashboard' ? 0 : 1);
        if (name !== 'dashboard') {
          await expect(back).toHaveClass(/btn-primary/);
        }
        const found = {};
        for (const [kind, pattern] of Object.entries(TARGETS)) {
          found[kind] = await links(page, kind);
          for (const link of found[kind]) {
            expect(link.href, `${name}: ${kind} of ${link.label}`).toMatch(pattern);
            expect([link.target, link.rel], `${name}: ${link.label}`).toEqual(['_blank', 'noopener noreferrer']);
            expect(link.label.length, `${name}: ${link.href}`).toBeGreaterThan(0);
            expect(kind === 'position' || link.title.length > 0, `${name}: tooltip of ${link.label}`).toBe(true);
            visited.add(link.href.replace(/#.*$/, ''));
          }
          if (FULL.includes(name)) {
            expect(found[kind].length, `${name} has no ${kind} links`).toBeGreaterThan(0);
          }
        }
        // Every text is complete: no placeholder and no missing string is shown.
        expect(await page.locator('#region-main').innerText(), name).not.toMatch(/\{\$a|\[\[/);
        // A control that is only an icon takes its name from the title: the icon's own character must not count.
        const nameless = await page.locator('#region-main').locator('button, a').evaluateAll((els) => els
          .filter((el) => !el.textContent.trim() && !el.getAttribute('aria-label')
            && (!el.title || el.querySelector('i:not([aria-hidden])'))).map((el) => el.outerHTML.slice(0, 200)));
        expect(nameless, name).toEqual([]);
        // No other link looks like an activity link without following the contract.
        const strays = await page.locator('#region-main a:not([data-link])').evaluateAll((els) => els
          .filter((el) => /\/mod\/[a-z0-9]+\/view\.php/.test(el.getAttribute('href') || '')
            || /^#$/.test(el.getAttribute('href') || '')).map((el) => el.outerHTML.slice(0, 200)));
        expect(strays, name).toEqual([]);
        await tocourse.click();
        await expect(page).toHaveURL(new RegExp(`/course/view\\.php\\?id=${id}$`));
        // Finished before the next login: a navigation still under way would cancel it.
        await page.waitForLoadState('load');
      }
      for (const href of visited) {
        expect((await page.request.get(href)).status(), href).toBeLessThan(404);
      }
    });
}

test('a teacher without editing rights sees names and activities, but no settings', async ({ page }) => {
  await loginAs(page, env('COURSECTRL_ASSISTANT'), env('COURSECTRL_PASSWORD'));
  for (const [name, path, course, query] of PAGES.filter(([key]) => FULL.includes(key))) {
    await open(page, await withKey(page, `/local/coursectrl/${path}?courseid=${env(course)}${query || ''}`));
    expect((await links(page, 'position')).length, name).toBeGreaterThan(0);
    expect((await links(page, 'view')).length, name).toBeGreaterThan(0);
    expect(await links(page, 'settings'), name).toEqual([]);
  }
});

for (const [name, path, course, user, activity] of [
  ['timeline', 'timeline.php', 'COURSECTRL_SHIFTCOURSEID', 'COURSECTRL_SHIFTTEACHER', 'Spring calendar'],
  ['consistency check', 'checks.php', 'COURSECTRL_COURSEID', 'COURSECTRL_TEACHER', 'Blocked Page'],
]) {
  test(`${name}: the name leads to the place in the course, magnifier and cog to the activity and its settings`,
    async ({ page }) => {
      await loginAs(page, env(user), env('COURSECTRL_PASSWORD'));
      const visit = async (kind, cmid = '') => {
        await open(page, `/local/coursectrl/${path}?courseid=${env(course)}`);
        const link = kind === 'position'
          ? page.locator('a[data-link="position"]').filter({ hasText: activity }).first()
          : page.locator(`a[data-link="${kind}"][href*="=${cmid}"][aria-label$=": ${activity}"]`).first();
        await link.evaluate((el) => el.closest('details')?.setAttribute('open', ''));
        return link;
      };
      const position = await visit('position');
      const cmid = (await position.getAttribute('href')).match(/#module-(\d+)$/)[1];
      await follow(page, position);
      await expect(page).toHaveURL(new RegExp(`/course/.*#module-${cmid}$`));
      await expect(page.locator(`#module-${cmid}`)).toBeInViewport();
      await follow(page, await visit('view', cmid));
      await expect(page).toHaveURL(new RegExp(`/mod/[a-z]+/view\\.php\\?id=${cmid}`));
      await follow(page, await visit('settings', cmid));
      await expect(page).toHaveURL(new RegExp(`modedit\\.php\\?update=${cmid}`));
    });
}
