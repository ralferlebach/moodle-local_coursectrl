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
 * User stories: a teacher understands and acts on a blockage found by the deep analysis (#71).
 *
 * @module     local_coursectrl/deep_analysis.spec
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const { test, expect } = require('@playwright/test');
const { loginAs, open, env, fitsViewport, expectAccessible } = require('./helpers');
const { withKey } = require('./session');

const risksurl = (run) => `/local/coursectrl/checks.php?courseid=${env('COURSECTRL_COURSEID')}&tab=risks`
  + (run ? '&run=1' : '');

test.beforeEach(async ({ page }) => {
  await loginAs(page, env('COURSECTRL_TEACHER'), env('COURSECTRL_PASSWORD'));
});

test('the report names status, cause, the five questions and what the teacher can change', async ({ page }) => {
  await open(page, await withKey(page, risksurl(true)));
  const overview = page.locator('[data-region="local_coursectrl-riskoverview"]');
  await expect(overview).toContainText('critical');
  await expect(overview).toContainText('worth checking');
  await expect(overview).toContainText('unclear');
  await expect(page.locator('[data-region="local_coursectrl-riskcoverage"]')).toContainText('Analysed:');

  const card = page.locator('[data-region="local_coursectrl-riskrow"][data-case="impossible_prerequisite"]')
    .filter({ hasText: 'Blocked Page' }).first();
  await expect(card.locator('[data-region="local_coursectrl-riskstatus"]')).toHaveText('confirmed');
  await expect(card).toContainText('It requires the completion of "Untracked Page", which has no completion tracking.');
  await expect(card.locator('[data-region="local_coursectrl-riskactions"]')).toContainText('Settings:');
  await card.locator('[data-region="local_coursectrl-riskevidence"] summary').click();
  for (const question of ['Accessible now?', 'Will it become accessible?', 'Already fulfilled?',
    'What depends on it?', 'Still feasible or improvable?']) {
    await expect(card).toContainText(question);
  }
  // No pseudo-probabilities or scores.
  await expect(page.locator('[data-region="panel-risks"]')).not.toContainText('Score');
});

test('the evidence can be exported as JSON', async ({ page }) => {
  await open(page, await withKey(page, risksurl(true)));
  const href = await page.locator('[data-action="local_coursectrl-riskexport"]').getAttribute('href');
  const response = await page.request.get(href);
  expect(response.status()).toBe(200);
  const data = await response.json();
  expect(data.format).toBe('local_coursectrl/deep-analysis');
  expect(data.findings.length).toBeGreaterThan(0);
  for (const finding of data.findings) {
    expect(finding).not.toHaveProperty('probability');
    expect(['confirmed', 'conditional', 'unknown', 'not_applicable']).toContain(finding.status);
  }
});

test('the witness scenario of a finding opens in the simulation', async ({ page }) => {
  await open(page, await withKey(page, risksurl(true)));
  const card = page.locator('[data-region="local_coursectrl-riskrow"][data-case="impossible_prerequisite"]').first();
  await card.getByRole('link', { name: 'Open in Simulation' }).click();
  await expect(page).toHaveURL(/scenario=[A-Za-z0-9]{20}/);
  await expect(page.locator('[data-region="local_coursectrl-simoverview"]')).toContainText('deep analysis finding');
});

test('the report fits 360 px and has no serious accessibility violations', async ({ page }) => {
  await open(page, await withKey(page, risksurl(true)));
  await page.setViewportSize({ width: 360, height: 800 });
  await open(page, risksurl(false));
  await fitsViewport(page, '[data-region="local_coursectrl-riskoverview"]');
  await expectAccessible(page, '[data-region="panel-risks"]');
});
