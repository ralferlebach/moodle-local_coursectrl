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
 * User story (Local #44): a teacher chooses between calendar days and elapsed time; the
 * preview, the timeline and the activity page show the same wall-clock time before and after the shift.
 *
 * @module     local_coursectrl/shift_mode.spec
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { loginAs, open, env } = require('./helpers');

const timeline = () => `/local/coursectrl/timeline.php?courseid=${env('COURSECTRL_SHIFTCOURSEID')}&showpast=1`;

/**
 * The timeline day header and slot time of an activity's due date.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} name Activity name.
 * @returns {Promise<{day: string, time: string}>}
 */
async function shownDue(page, name) {
  const entry = page.locator('[data-region="local_coursectrl-days"] li', { hasText: name }).first();
  await expect(entry).toBeVisible();
  const slot = entry.locator('xpath=ancestor::div[contains(@class,"card-body")][1]');
  const day = entry.locator('xpath=ancestor::div[@data-daykey][1]');
  return {
    day: (await day.getAttribute('data-daykey')) || '',
    time: ((await slot.locator('span.small.text-muted').first().textContent()) || '').trim(),
  };
}

/**
 * Shift one entry by one day in the given mode through the timeline dialog.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} name Activity name.
 * @param {'calendar'|'seconds'|null} mode Mode to click, or null to keep the preselection.
 * @returns {Promise<string>} The preview's mode and time-zone line.
 */
async function shiftByOneDay(page, name, mode) {
  const entry = page.locator('[data-region="local_coursectrl-days"] li', { hasText: name }).first();
  await entry.locator('[data-action="shift-entry"]').click();
  const dialog = page.locator('#coursectrl-shift-dialog');
  await expect(dialog).toBeVisible();
  await dialog.locator('#coursectrl-shift-delta-days').fill('1');
  await dialog.locator('#coursectrl-shift-delta-hours').fill('0');
  await dialog.locator('#coursectrl-shift-delta-minutes').fill('0');
  // Elapsed time is preselected (E9: behaviour of earlier releases).
  await expect(dialog.locator('#coursectrl-shift-mode-seconds')).toBeChecked();
  await expect(dialog.locator('[data-region="local_coursectrl-shift-timezone"]')).toContainText('Europe/Berlin');
  if (mode) {
    await dialog.locator(`#coursectrl-shift-mode-${mode}`).check();
  }
  await dialog.locator('[data-ccwf-action="preview"]').click();
  const plan = dialog.locator('[data-region="local_coursectrl-shift-plan"]');
  await expect(plan).toBeVisible();
  const planText = ((await plan.textContent()) || '').trim();
  const executed = page.waitForResponse((r) => r.url().includes('/local/coursectrl/shift.php') && r.request().method() === 'POST');
  await dialog.locator('[data-ccwf-step="2"] [data-ccwf-action="execute"]').click();
  const response = await executed;
  expect(response.status()).toBe(200);
  const body = await response.json();
  expect(body.success).toBe(true);
  return planText;
}

test('calendar days keep 09:00 across the clock change, elapsed time moves to 10:00', async ({ page }) => {
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  await loginAs(page, env('COURSECTRL_SHIFTTEACHER'), env('COURSECTRL_PASSWORD'));

  await open(page, timeline());
  expect(await shownDue(page, 'Spring calendar')).toEqual({ day: '2026-03-28', time: '09:00' });
  expect(await shownDue(page, 'Spring elapsed')).toEqual({ day: '2026-03-28', time: '09:00' });

  const calendarPlan = await shiftByOneDay(page, 'Spring calendar', 'calendar');
  expect(calendarPlan).toContain('Calendar days');
  expect(calendarPlan).toContain('Europe/Berlin');

  await open(page, timeline());
  const elapsedPlan = await shiftByOneDay(page, 'Spring elapsed', null);
  expect(elapsedPlan).toContain('Elapsed time');

  await open(page, timeline());
  expect(await shownDue(page, 'Spring calendar')).toEqual({ day: '2026-03-29', time: '09:00' });
  expect(await shownDue(page, 'Spring elapsed')).toEqual({ day: '2026-03-29', time: '10:00' });

  // The activity page shows the same wall-clock time as the timeline.
  for (const [name, clock] of [['Spring calendar', '9:00'], ['Spring elapsed', '10:00']]) {
    await open(page, timeline());
    const link = page.locator('[data-region="local_coursectrl-days"] li', { hasText: name }).first().locator('[data-link="view"]');
    const href = await link.getAttribute('href');
    await open(page, href);
    await expect(page.locator('[data-region="activity-dates"], .activity-dates').first())
      .toContainText(new RegExp(`29 March 2026, ${clock}\\s?AM`));
  }
  expect(errors).toEqual([]);
});

// The manage page keeps its settings on the page: the dialog opens straight on the preview, and a
// second opening executes once, not once per opening (Local #42, #44).
test('the manage page previews the chosen mode and executes once after reopening', async ({ page }) => {
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));
  await loginAs(page, env('COURSECTRL_SHIFTTEACHER'), env('COURSECTRL_PASSWORD'));
  await open(page, `/local/coursectrl/manage.php?courseid=${env('COURSECTRL_SHIFTCOURSEID')}`);

  await page.getByLabel('Spring elapsed').uncheck();
  await page.locator('#coursectrl-delta-days').fill('-1');
  await expect(page.locator('#coursectrl-manage-mode-seconds')).toBeChecked();
  await page.locator('#coursectrl-manage-mode-calendar').check();

  const dialog = page.locator('#coursectrl-manage-shift-dialog');
  for (let opening = 0; opening < 2; opening++) {
    await page.locator('#coursectrl-preview-btn').click();
    await expect(dialog.locator('[data-region="local_coursectrl-shift-plan"]')).toContainText('Calendar days');
    await expect(dialog.locator('[data-region="local_coursectrl-shift-plan"]')).toContainText('Europe/Berlin');
    if (opening === 0) {
      await dialog.locator('.modal-header [data-action="close-manage-dialog"]').click();
      await expect(dialog).toBeHidden();
    }
  }

  let posts = 0;
  page.on('request', (r) => {
    if (r.url().includes('/local/coursectrl/shift.php') && r.method() === 'POST') {
      posts++;
    }
  });
  const executed = page.waitForResponse((r) => r.url().includes('/local/coursectrl/shift.php') && r.request().method() === 'POST');
  await dialog.locator('[data-ccwf-action="execute"]').click();
  expect((await (await executed).json()).success).toBe(true);
  await page.waitForTimeout(1500);
  expect(posts).toBe(1);

  await open(page, timeline());
  expect(await shownDue(page, 'Spring calendar')).toEqual({ day: '2026-03-28', time: '09:00' });
  expect(errors).toEqual([]);
});
