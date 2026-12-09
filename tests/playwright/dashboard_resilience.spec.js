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
 * User stories: the dashboard survives a failing optional AJAX call (Local #73) and does not
 * rescan a course whose texts hold no dates (Local #74).
 *
 * @module     local_coursectrl/dashboard_resilience.spec
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { loginAs, open, env } = require('./helpers');

// Local #73, DoD3: an optional AJAX call of the dashboard that fails with HTTP 500 must not
// remove the dashboard that is already on the page.
test('an HTTP 500 of the background text scan keeps the dashboard root and its tiles', async ({ page }) => {
  await loginAs(page, env('COURSECTRL_TEACHER'), env('COURSECTRL_PASSWORD'));
  let failed = 0;
  await page.route('**/lib/ajax/service.php**', async (route) => {
    if ((route.request().postData() || '').includes('local_coursectrl_get_text_hits')) {
      failed++;
      await route.fulfill({ status: 500, contentType: 'text/html', body: '<h1>Internal Server Error</h1>' });
      return;
    }
    await route.continue();
  });
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));

  await open(page, `/local/coursectrl/index.php?courseid=${env('COURSECTRL_COURSEID')}`);
  await expect.poll(() => failed, { timeout: 15000 }).toBeGreaterThan(0);

  const root = page.locator('[data-region="local_coursectrl-dashboard"]');
  await expect(root).toBeVisible();
  await expect(root.locator('[data-region="local_coursectrl-dashboard-tile"]')).toHaveCount(4);
  await expect(page.locator('[data-rel="fatalerror"]')).toHaveCount(0);
  expect(errors).toEqual([]);
  // No retry storm and no reload loop after the failure.
  await page.waitForTimeout(3000);
  expect(failed).toBe(1);
  await page.unrouteAll({ behavior: 'ignoreErrors' });
});

// Local #74, DoD2: an empty course is scanned once; opening the dashboard again starts no scan.
test('an empty course is scanned once, not on every visit', async ({ page }) => {
  await loginAs(page, env('COURSECTRL_TEACHER'), env('COURSECTRL_PASSWORD'));
  let scans = 0;
  page.on('request', (request) => {
    if (request.url().includes('/lib/ajax/service.php') && (request.postData() || '').includes('local_coursectrl_get_text_hits')) {
      scans++;
    }
  });
  const url = `/local/coursectrl/index.php?courseid=${env('COURSECTRL_EMPTYCOURSEID')}`;

  await open(page, url);
  await expect.poll(() => scans, { timeout: 15000 }).toBe(1);
  await page.waitForLoadState('networkidle');

  await open(page, url);
  await page.waitForLoadState('networkidle');
  await page.waitForTimeout(2000);
  expect(scans).toBe(1);
  await expect(page.locator('[data-region="local_coursectrl-texthits-state"]')).toHaveAttribute('data-state', 'empty');
});
