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
 * User story (Local #39): every plugin page shows the plugin texts in the chosen language only.
 * Runs once in English and once in German; a text of the other language on the page fails.
 *
 * @module     local_coursectrl/i18n.spec
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const fs = require('node:fs');
const { test, expect } = require('@playwright/test');
const { loginAs, open, env } = require('./helpers');

// This file always records a trace, so that the CI artifact holds one also for a green run.
test.use({ trace: 'on' });

const pairs = JSON.parse(fs.readFileSync(env('COURSECTRL_LANGPAIRS'), 'utf8'));

const pages = (course) => [
  `/local/coursectrl/index.php?courseid=${course}`,
  `/local/coursectrl/timeline.php?courseid=${course}&showpast=1`,
  `/local/coursectrl/manage.php?courseid=${course}`,
  `/local/coursectrl/checks.php?courseid=${course}`,
  `/local/coursectrl/history.php?courseid=${course}`,
  `/local/coursectrl/simulation.php?courseid=${course}`,
];

for (const lang of ['en', 'de']) {
  const other = lang === 'en' ? 'de' : 'en';
  test(`plugin pages and the shift dialog show ${lang} texts only`, async ({ page }) => {
    await loginAs(page, env('COURSECTRL_SHIFTTEACHER'), env('COURSECTRL_PASSWORD'));
    const course = env('COURSECTRL_SHIFTCOURSEID');
    // The first page switches the session language; the others keep it.
    await open(page, `/local/coursectrl/index.php?courseid=${course}&lang=${lang}`);
    for (const url of pages(course)) {
      await open(page, url);
      const text = await page.locator('#region-main, [role="main"]').first().innerText();
      const leaked = pairs.filter((p) => text.includes(p[other]) && !text.includes(p[lang])).map((p) => p.key);
      expect(leaked, `${url} shows ${other} texts`).toEqual([]);
      expect(pairs.some((p) => text.includes(p[lang])), `${url} shows no ${lang} plugin text`).toBe(true);
    }
    // Texts that only scripts insert: the shift dialog with its mode choice and the preview.
    await open(page, `/local/coursectrl/timeline.php?courseid=${course}&showpast=1`);
    const entry = page.locator('[data-region="local_coursectrl-days"] li', { hasText: 'Spring calendar' }).first();
    await entry.locator('[data-action="shift-entry"]').click();
    const dialog = page.locator('#coursectrl-shift-dialog');
    await dialog.locator('#coursectrl-shift-delta-days').fill('1');
    const legend = pairs.find((p) => p.key === 'shift_mode_legend');
    await expect(dialog.locator('[data-region="local_coursectrl-shiftmode"] legend')).toHaveText(legend[lang]);
    await dialog.locator('[data-ccwf-action="preview"]').click();
    await expect(dialog.locator('[data-region="local_coursectrl-shift-plan"]')).toBeVisible();
    const dialogtext = await dialog.innerText();
    const leaked = pairs.filter((p) => dialogtext.includes(p[other]) && !dialogtext.includes(p[lang])).map((p) => p.key);
    expect(leaked, `shift dialog shows ${other} texts`).toEqual([]);
    const mode = pairs.find((p) => p.key === 'shift_lbl_mode_seconds');
    expect(dialogtext).toContain(mode ? mode[lang] : '');
  });
}
