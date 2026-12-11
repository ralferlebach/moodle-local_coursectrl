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
 * User stories (Local #55): preview, execute and undo as one workflow; a failed preview request;
 * a student without the capability.
 *
 * @module     local_coursectrl/workflow.spec
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { loginAs, open, env } = require('./helpers');

const timeline = () => `/local/coursectrl/timeline.php?courseid=${env('COURSECTRL_SHIFTCOURSEID')}&showpast=1`;

/**
 * Day and time the timeline shows for an activity's due date.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} name Activity name.
 * @returns {Promise<string>}
 */
async function shown(page, name) {
  const entry = page.locator('[data-region="local_coursectrl-days"] li', { hasText: name }).first();
  const day = await entry.locator('xpath=ancestor::div[@data-daykey][1]').getAttribute('data-daykey');
  const time = await entry.locator('xpath=ancestor::div[contains(@class,"card-body")][1]')
    .locator('span.small.text-muted').first().textContent();
  return `${day} ${(time || '').trim()}`;
}

test('preview, execute and undo bring the date back', async ({ page }) => {
  await loginAs(page, env('COURSECTRL_SHIFTTEACHER'), env('COURSECTRL_PASSWORD'));
  await open(page, timeline());
  const before = await shown(page, 'Spring elapsed');

  const entry = page.locator('[data-region="local_coursectrl-days"] li', { hasText: 'Spring elapsed' }).first();
  await entry.locator('[data-action="shift-entry"]').click();
  const dialog = page.locator('#coursectrl-shift-dialog');
  await dialog.locator('#coursectrl-shift-delta-days').fill('2');
  await dialog.locator('[data-ccwf-action="preview"]').click();
  await expect(dialog.locator('[data-region="local_coursectrl-shift-plan"]')).toBeVisible();
  const executed = page.waitForResponse((r) => r.url().includes('/local/coursectrl/shift.php') && r.request().method() === 'POST');
  await dialog.locator('[data-ccwf-step="2"] [data-ccwf-action="execute"]').click();
  expect((await (await executed).json()).success).toBe(true);
  await open(page, timeline());
  expect(await shown(page, 'Spring elapsed')).not.toBe(before);

  await open(page, `/local/coursectrl/history.php?courseid=${env('COURSECTRL_SHIFTCOURSEID')}`);
  page.once('dialog', (d) => d.accept());
  await page.locator('a.btn-outline-danger[href*="rollback.php"]').first().click();
  await expect(page.locator('.alert-success, .alert-warning').first()).toBeVisible();
  await open(page, timeline());
  expect(await shown(page, 'Spring elapsed')).toBe(before);
});

test('a failed preview request is shown and nothing is executed', async ({ page }) => {
  await loginAs(page, env('COURSECTRL_SHIFTTEACHER'), env('COURSECTRL_PASSWORD'));
  await page.route('**/lib/ajax/service.php**', async (route) => {
    if ((route.request().postData() || '').includes('local_coursectrl_preview_bulk_action')) {
      await route.fulfill({ status: 500, contentType: 'text/html', body: '<h1>Internal Server Error</h1>' });
      return;
    }
    await route.continue();
  });
  let posts = 0;
  page.on('request', (r) => {
    if (r.url().includes('/local/coursectrl/shift.php') && r.method() === 'POST') {
      posts++;
    }
  });
  await open(page, timeline());
  const entry = page.locator('[data-region="local_coursectrl-days"] li', { hasText: 'Spring elapsed' }).first();
  await entry.locator('[data-action="shift-entry"]').click();
  const dialog = page.locator('#coursectrl-shift-dialog');
  await dialog.locator('#coursectrl-shift-delta-days').fill('1');
  await dialog.locator('[data-ccwf-action="preview"]').click();
  await expect(dialog.locator('[data-ccwf-step1-error]')).toBeVisible();
  await expect(dialog.locator('[data-ccwf-step="2"]')).toBeHidden();
  expect(posts).toBe(0);
  await page.unrouteAll({ behavior: 'ignoreErrors' });
});

test('a student cannot open the timeline or post a shift', async ({ page }) => {
  await loginAs(page, env('COURSECTRL_STUDENT'), env('COURSECTRL_PASSWORD'));
  const response = await page.goto(`/local/coursectrl/timeline.php?courseid=${env('COURSECTRL_COURSEID')}`);
  await expect(page.locator('[data-region="local_coursectrl-days"]')).toHaveCount(0);
  // Moodle answers a missing capability with its error page (HTTP 500 under the built-in server).
  expect(response.status()).not.toBe(200);
  await expect(page.locator('#coursectrl-shift-dialog')).toHaveCount(0);
  // A forged POST without a session key changes nothing either.
  const forged = await page.request.post('/local/coursectrl/shift.php', {
    form: { courseid: env('COURSECTRL_COURSEID'), action_type: 'shift_dates', delta_days: '1', format: 'json' },
  });
  expect(await forged.text()).not.toContain('"success":true');
  // Every write entry point refuses forged or old requests of this user (Local #50, docs/entry-points.md).
  const course = env('COURSECTRL_COURSEID');
  const attempts = [
    ['/local/coursectrl/shift.php', {courseid: course, action_type: 'shift_dates', delta_days: '1', format: 'json'}],
    ['/local/coursectrl/execute.php', {courseid: course, action: 'shift_dates', payloadjson: '{"delta":86400}', cmidsjson: '[]'}],
    ['/local/coursectrl/fix_action.php', {courseid: course, action: 'unhide_cm', cmid: '1'}],
    ['/local/coursectrl/rollback.php', {courseid: course, batchid: '1'}],
  ];
  for (const [url, form] of attempts) {
    const post = await page.request.post(url, {form: form});
    const body = await post.text();
    expect(post.status() !== 200 || /errorcode|error|sesskey|permission/i.test(body), `${url} accepted a forged POST`).toBe(true);
    expect(body).not.toContain('"success":true');
    // An old link (GET with the same parameters) is refused as well.
    const get = await page.request.get(`${url}?${new URLSearchParams(form)}`);
    expect(get.status() !== 200 || /error|sesskey|permission/i.test(await get.text()), `${url} accepted an old link`).toBe(true);
  }
});
