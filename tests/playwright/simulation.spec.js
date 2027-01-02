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
 * User stories: a teacher simulates a learner journey (issues #67-#69).
 *
 * @module     local_coursectrl/simulation.spec
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { loginAs, open, env, fitsViewport, expectAccessible } = require('./helpers');

const courseid = () => env('COURSECTRL_COURSEID');
const simurl = () => `/local/coursectrl/checks.php?courseid=${courseid()}&tab=simulation`;

/**
 * Canonical input of an activity in the scenario form.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {string} name Activity name.
 * @param {string} field completed | passed | grade.
 * @returns {import('@playwright/test').Locator}
 */
function field(page, name, field) {
  return page.locator(`tr[data-region="local-coursectrl-sim-row"][data-name="${name}"] [data-field="${field}"]`);
}

/**
 * Open the activity states and wait for the client store.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @returns {Promise<void>}
 */
async function openStates(page) {
  await expect(page.locator('[data-region="local_coursectrl-simulation"][data-sim-ready="1"]')).toHaveCount(1);
  const details = page.locator('[data-region="local_coursectrl-simstates"]');
  if (!(await details.evaluate((d) => d.open))) {
    await details.locator('summary').click();
  }
}

test.beforeEach(async ({ page }) => {
  await loginAs(page, env('COURSECTRL_TEACHER'), env('COURSECTRL_PASSWORD'));
});

test('a teacher selects and clears "passed" and sees every follow-up change explained', async ({ page }) => {
  await open(page, simurl());
  await openStates(page);
  const changes = page.locator('[data-region="local_coursectrl-simchanges"]');

  await field(page, 'Graded Task', 'passed').check();
  await expect(field(page, 'Graded Task', 'grade')).toHaveValue('50');
  await expect(changes).toContainText('The grade was set to the pass grade.');

  await field(page, 'Graded Task', 'grade').fill('80');
  await field(page, 'Graded Task', 'grade').blur();
  await field(page, 'Graded Task', 'passed').uncheck();
  await expect(field(page, 'Graded Task', 'grade')).toHaveValue('');
  await expect(changes).toContainText('The passing grade was removed.');

  // Exactly one named input per activity field; the quick-edit proxies have no name.
  const names = await page.locator('input[name^="sim_"]').evaluateAll((els) => els.map((e) => e.name));
  expect(new Set(names).size).toBe(names.length);
});

test('a run is stored as a token, survives reload, back and forward, and keeps 0 apart from empty', async ({ page }) => {
  await open(page, simurl());
  await openStates(page);
  await field(page, 'Graded Task', 'grade').fill('0');
  await field(page, 'Graded Task', 'grade').blur();
  await field(page, 'Read Page', 'completed').check();
  await page.getByRole('button', { name: 'Run simulation', exact: true }).click();

  await expect(page).toHaveURL(/[?&]scenario=[A-Za-z0-9]{20}/);
  expect(page.url()).not.toMatch(/sim_(complete|passed|grade)/);
  const tokenurl = page.url();
  await openStates(page);
  await expect(field(page, 'Graded Task', 'grade')).toHaveValue('0');
  await expect(field(page, 'Read Page', 'completed')).toBeChecked();

  await page.reload();
  await openStates(page);
  await expect(field(page, 'Graded Task', 'grade')).toHaveValue('0');

  // A second run creates a new token; going back restores the first scenario unchanged.
  await field(page, 'Read Page', 'completed').uncheck();
  await page.getByRole('button', { name: 'Run simulation', exact: true }).click();
  await expect(page).not.toHaveURL(tokenurl);
  await page.goBack();
  await expect(page).toHaveURL(tokenurl);
  await openStates(page);
  await expect(field(page, 'Read Page', 'completed')).toBeChecked();
  await page.goForward();
  await openStates(page);
  await expect(field(page, 'Read Page', 'completed')).not.toBeChecked();
});

test('quick-edit controls in the next steps change the same scenario', async ({ page }) => {
  await open(page, simurl());
  await page.getByRole('button', { name: 'Run simulation', exact: true }).click();
  await expect(page).toHaveURL(/scenario=/);
  const proxy = page.locator('tr[data-region="local-coursectrl-sim-proxyrow"]').filter({ hasText: 'Read Page' })
    .locator('[data-proxy-field="completed"]');
  await proxy.check();
  await openStates(page);
  await expect(field(page, 'Read Page', 'completed')).toBeChecked();
  await page.getByRole('button', { name: 'Re-run simulation' }).click();
  await openStates(page);
  await expect(field(page, 'Read Page', 'completed')).toBeChecked();
});

test('two windows of the same course keep their own scenario', async ({ page, context }) => {
  const other = await context.newPage();
  for (const [window, value] of [[page, '20'], [other, '80']]) {
    await open(window, simurl());
    await openStates(window);
    await field(window, 'Graded Task', 'grade').fill(value);
    await field(window, 'Graded Task', 'grade').blur();
    await window.getByRole('button', { name: 'Run simulation', exact: true }).click();
    await expect(window).toHaveURL(/scenario=/);
  }
  // The second run must not leak into the first window, neither on reload nor on a new run.
  await page.reload();
  await openStates(page);
  await expect(field(page, 'Graded Task', 'grade')).toHaveValue('20');
  await page.getByRole('button', { name: 'Run simulation', exact: true }).click();
  await openStates(page);
  await expect(field(page, 'Graded Task', 'grade')).toHaveValue('20');
  await other.reload();
  await openStates(other);
  await expect(field(other, 'Graded Task', 'grade')).toHaveValue('80');
  await other.close();
});

test('changing the list an activity belongs to never changes its values, and one action is one change', async ({ page }) => {
  await open(page, simurl());
  await openStates(page);
  const changes = page.locator('[data-region="local_coursectrl-simchanges"] li');
  await field(page, 'Graded Task', 'passed').check();
  const once = await changes.count();
  await field(page, 'Graded Task', 'grade').fill('30');
  await field(page, 'Graded Task', 'grade').blur();

  // Next step, then done, then next step again: the grade of the other activity stays.
  for (const done of [true, false, true, false]) {
    await field(page, 'Read Page', 'completed').setChecked(done);
    await page.getByRole('button', { name: 'Run simulation', exact: true }).click();
    await expect(page).toHaveURL(/scenario=/);
    await openStates(page);
    await expect(field(page, 'Graded Task', 'grade')).toHaveValue('30');
    await expect(field(page, 'Read Page', 'completed')).toBeChecked({ checked: done });
  }
  // After several runs, one action still reports exactly one set of changes (no second listener).
  await field(page, 'Graded Task', 'grade').fill('');
  await field(page, 'Graded Task', 'grade').blur();
  const before = await changes.count();
  await field(page, 'Graded Task', 'passed').check();
  expect(await changes.count() - before).toBeLessThanOrEqual(Math.max(once, 1));
});

test('the simulation can be used with the keyboard alone', async ({ page }) => {
  await open(page, simurl());
  await expect(page.locator('[data-region="local_coursectrl-simulation"][data-sim-ready="1"]')).toHaveCount(1);
  const details = page.locator('[data-region="local_coursectrl-simstates"]');
  if (await details.evaluate((d) => d.open)) {
    await details.locator('summary').click();
  }
  await details.locator('summary').focus();
  await page.keyboard.press('Enter');
  await expect(details).toHaveJSProperty('open', true);
  await field(page, 'Read Page', 'completed').focus();
  await page.keyboard.press('Space');
  await expect(field(page, 'Read Page', 'completed')).toBeChecked();
  await page.getByRole('button', { name: 'Run simulation', exact: true }).focus();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/scenario=/);
});

test('the scenario form fits a 360 px wide screen and has no serious accessibility violations', async ({ page }) => {
  await page.setViewportSize({ width: 360, height: 800 });
  await open(page, simurl());
  await openStates(page);
  await fitsViewport(page, '[data-region="local_coursectrl-simform"]');
  await expect(page.getByRole('button', { name: 'Run simulation', exact: true })).toBeVisible();
  await expectAccessible(page, '[data-region="local_coursectrl-simform"]');
});

test('names lead to the course position, the magnifier to the activity and the cog to its settings', async ({ page }) => {
  await open(page, simurl());
  await page.getByRole('button', { name: 'Run simulation', exact: true }).click();
  await expect(page).toHaveURL(/scenario=/);
  const row = page.locator('tr[data-region="local-coursectrl-sim-proxyrow"]').filter({ hasText: 'Read Page' });
  const position = await row.locator('[data-link="position"]').getAttribute('href');
  const view = await row.locator('[data-link="view"]').getAttribute('href');
  const settings = await row.locator('[data-link="settings"]').getAttribute('href');
  expect(position).toMatch(/\/course\/(view|section)\.php\?id=\d+#module-\d+$/);
  expect(view).toMatch(/\/mod\/page\/view\.php\?id=\d+/);
  expect(settings).toMatch(/\/course\/modedit\.php\?update=\d+/);
  for (const href of [position, view, settings]) {
    const response = await page.request.get(href);
    expect(response.status(), href).toBe(200);
  }
});
