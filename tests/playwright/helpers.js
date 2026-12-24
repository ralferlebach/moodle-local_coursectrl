/*
 * This file is part of Moodle - https://moodle.org/
 *
 * Moodle is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Moodle is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Moodle.  If not, see <https://www.gnu.org/licenses/>.
 */

/*
 * Shared helpers for the CourseCtrl browser user stories.
 *
 * Each plugin carries its own copy: a Moodle plugin repository has to stand on its own, and a
 * shared package would tie the three repositories together at test level as well.
 *
 * The awkward parts are deliberate and were each learned from a failing run - see the comments on
 * fillStable() and chooseCourse() in particular.
 */

const fs = require('fs');
const path = require('path');
const { expect, test } = require('@playwright/test');
const { default: AxeBuilder } = require('@axe-core/playwright');

/**
 * Fill a field and make sure the value survives.
 *
 * Moodle's login password uses the `toggle_sensitive` component, whose JavaScript initialises after
 * the markup is in place and resets the field. Filling before that happens silently produced an
 * empty password: the value looked right, and the server then answered "Invalid login".
 *
 * @param {import('@playwright/test').Locator} field The input to fill.
 * @param {string} value The value to enter.
 * @returns {Promise<void>}
 */
async function fillStable(field, value) {
  let current = '';
  for (let attempt = 0; attempt < 3; attempt++) {
    await field.fill(value);
    // Give a late-initialising component the chance to reset the field before trusting the value.
    await field.page().waitForTimeout(300);
    current = await field.inputValue();
    if (current === value) {
      return;
    }
  }
  throw new Error(`The field kept losing its value; it now holds "${current}".`);
}

/**
 * Log in through Moodle's login form.
 *
 * Scoped to the login form and with the entered values verified: filling `#password` page-wide can
 * land on a different element, and the empty value only surfaces later as "Invalid login" on the
 * server. Checking the field before submitting turns that into an immediate, obvious failure.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} username The username to use.
 * @param {string} password The password to use.
 * @returns {Promise<void>}
 */
async function loginAs(page, username, password) {
  // A login can be refused once with "Invalid login" although the credentials are right: the form's
  // login token belongs to the session the page was loaded in, and a parallel request (the PHP built-in
  // server under load) may already have rotated it. The second attempt loads a fresh form and token;
  // wrong credentials still fail on both attempts.
  for (let attempt = 1; attempt <= 2; attempt++) {
    await page.goto('/login/index.php');
    // Let the page's JavaScript settle first, otherwise a component that initialises afterwards can
    // still discard what was typed.
    await page.waitForLoadState('domcontentloaded');
    const form = page.locator('form[action*="login/index.php"]').first();
    await fillStable(form.locator('input[name="username"]'), username);
    await fillStable(form.locator('input[name="password"]'), password);
    // Wait until the POST has been answered: a page.goto() issued while it is still in flight cancels
    // it, and the test would then run as a guest.
    const answered = page.waitForResponse(
      (response) => response.request().method() === 'POST' && response.url().includes('/login/index.php'),
      {timeout: 60000});
    await form.locator('#loginbtn, button[type="submit"], input[type="submit"]').first().click();
    await answered;
    // A successful login redirects away from the login page; a refused one stays there.
    await page.waitForURL((url) => !url.pathname.endsWith('/login/index.php'), {timeout: 15000}).catch(() => null);
    if (!new URL(page.url()).pathname.endsWith('/login/index.php')) {
      return;
    }
  }
  throw new Error(`Login as ${username} failed twice (still on the login page).`);
}

/**
 * Fill a Moodle `passwordunmask` field.
 *
 * The element renders the real input behind an "click to enter text" anchor and keeps it hidden
 * until that anchor is used, so filling the input directly times out.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} name The form field name.
 * @param {string} value The password to type.
 * @returns {Promise<void>}
 */
async function fillPasswordUnmask(page, name, value) {
  const input = page.locator(`input[name="${name}"]`);
  // The element hides the real input behind a "click to enter text" anchor until it is used.
  const edit = page.locator(
    `[data-passwordunmask="wrapper"]:has(input[name="${name}"]) [data-passwordunmask="edit"]`
  );
  if (await edit.count() && !(await input.isVisible())) {
    await edit.first().click();
  }
  await input.waitFor({ state: 'visible' });
  await fillStable(input, value);
}

/**
 * Open a page and assert it rendered rather than redirecting to login or erroring out.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} url The URL to open.
 * @returns {Promise<void>}
 */
async function open(page, url) {
  const response = await page.goto(url);
  // Deliberately not 'networkidle': pages carrying an AJAX autocomplete keep polling and never
  // reach that state, which consumed the whole test timeout.
  await page.waitForLoadState('domcontentloaded');
  expect(response, `No response for ${url}`).not.toBeNull();
  expect(response.status(), `Unexpected HTTP status for ${url}`).toBe(200);
  await expect(page.locator('body')).not.toContainText(/Coding error|Exception|Debug info/i);
  await jsReady(page);
}

/**
 * Wait until Moodle's JavaScript has initialised (no pending AMD/AJAX work left).
 *
 * Interacting earlier, for example pressing a button before its handler is attached,
 * silently does nothing - especially right after a cache purge, when modules load slowly.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @returns {Promise<void>}
 */
async function jsReady(page) {
  await page.waitForFunction(() => window.M && M.util && Array.isArray(M.util.pending_js)
    && M.util.pending_js.length === 0, null, { timeout: 30000 });
}

/**
 * Submit the form on the current page.
 *
 * Scoped to the form itself: a page-wide "first submit button" can pick up an unrelated control
 * from the header, which then never completes the action and only surfaces as a timeout.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @returns {Promise<void>}
 */
async function submitForm(page) {
  // Moodle gives the primary submit of a moodleform the id `id_submitbutton`. Searching for "the
  // first form containing an input" instead picked up the search box in the page header, whose
  // button never completes the action and only showed up as a timeout.
  const button = page
    .locator('#id_submitbutton')
    .or(page.locator('[role="main"] button[type="submit"], [role="main"] input[type="submit"]'))
    .first();
  await button.waitFor({ state: 'visible' });
  await button.click();
}

/**
 * Choose a course in Moodle's AJAX course selector.
 *
 * The visible control is an autocomplete; the value that gets submitted lives in a hidden select
 * behind it. Calling selectOption on a plain `select[name="courseid"]` therefore silently did
 * nothing and left the required field empty.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} courseId The course id to select.
 * @returns {Promise<void>}
 */
async function chooseCourse(page, courseId, courseName) {
  const hidden = page.locator('select[name="courseid"]');
  // The hidden select starts out EMPTY: Moodle fills it over AJAX once a search has run. Calling
  // selectOption on it therefore waits forever for an option that does not exist yet, so the
  // autocomplete has to be driven the way a user would.
  if (await hidden.locator(`option[value="${courseId}"]`).count()) {
    await hidden.selectOption(courseId, { force: true });
    return;
  }
  const input = page.locator('input[id^="form_autocomplete_input"]').first();
  await input.click();
  // Typed rather than set, so the widget's key handlers fire and the search actually starts.
  await input.pressSequentially(courseName);
  // Pick the suggestion that actually names the seeded course, not merely the first one the
  // search happened to return.
  const suggestion = page
    .locator('[id^="form_autocomplete_suggestions"] [role="option"]')
    .filter({ hasText: courseName })
    .first();
  await suggestion.waitFor({ state: 'visible', timeout: 15000 });
  await suggestion.click();
  // Confirm the choice reached the field that is actually submitted.
  await expect(hidden).toHaveValue(courseId);
}

/**
 * Read a required environment variable written by seed.php.
 *
 * @param {string} name Variable name.
 * @returns {string}
 */
function env(name) {
  const value = process.env[name];
  if (!value) {
    throw new Error(`${name} is not set - run "eval \"$(php seed.php)\"" first.`);
  }
  return value;
}

/**
 * Assert that the page does not scroll horizontally (layout fits a narrow viewport).
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} selector Region that must fit the viewport.
 * @returns {Promise<void>}
 */
async function fitsViewport(page, selector) {
  const result = await page.locator(selector).first().evaluate((el) => {
    const rect = el.getBoundingClientRect();
    return {right: Math.round(rect.right), width: window.innerWidth, scroll: el.scrollWidth, client: el.clientWidth};
  });
  expect(result.right, `${selector} extends beyond the viewport`).toBeLessThanOrEqual(result.width + 1);
  expect(result.scroll, `${selector} scrolls horizontally`).toBeLessThanOrEqual(result.client + 1);
}

/**
 * Write a file of the machine-readable reports (folder reports/, uploaded by the CI).
 *
 * @param {string} folder Subfolder: axe or screenshots.
 * @param {string} name Free text; becomes the file name together with the name of the story.
 * @param {string} extension File extension.
 * @param {string|Buffer} content Content.
 * @returns {void}
 */
function report(folder, name, extension, content) {
  const info = test.info();
  const dir = path.join(__dirname, 'reports', folder);
  fs.mkdirSync(dir, { recursive: true });
  const base = [path.basename(info.file, '.spec.js'), info.title, name].join('-')
    .toLowerCase().replace(/[^a-z0-9]+/g, '-').slice(0, 150);
  // One file per call: a story may look at the same region more than once.
  let file = path.join(dir, `${base}.${extension}`);
  for (let i = 2; fs.existsSync(file); i++) {
    file = path.join(dir, `${base}-${i}.${extension}`);
  }
  fs.writeFileSync(file, content);
}

/**
 * Take a screenshot for the report.
 *
 * @param {import('@playwright/test').Page|import('@playwright/test').Locator} target Page or region.
 * @param {string} name Name of the picture.
 * @param {object} options Options of screenshot().
 * @returns {Promise<void>}
 */
async function shot(target, name, options = {}) {
  report('screenshots', name, 'png', await target.screenshot(options));
}

/**
 * Run axe on a region, keep its complete answer as JSON and return it.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} selector Region to scan.
 * @returns {Promise<object>} Answer of axe.
 */
async function axe(page, selector) {
  const results = await new AxeBuilder({ page }).include(selector).analyze();
  report('axe', selector, 'json', JSON.stringify({
    url: results.url, selector, timestamp: results.timestamp, engine: results.testEngine,
    viewport: page.viewportSize(), violations: results.violations, incomplete: results.incomplete,
    passes: results.passes.map((rule) => ({ id: rule.id, nodes: rule.nodes.length })),
  }, null, 1));
  return results;
}

/**
 * Run axe on a region and fail on serious or critical violations.
 *
 * Scoped to the plugin's own markup: theme and core issues are not this plugin's to fix.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @param {string} selector Region to scan.
 * @returns {Promise<void>}
 */
async function expectAccessible(page, selector) {
  const results = await axe(page, selector);
  const blocking = results.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical');
  const summary = blocking.map((v) => `${v.id}: ${v.help} (${v.nodes.length})`).join('\n');
  expect(blocking, summary).toEqual([]);
}

/**
 * Switch the page to Bootstrap's dark colours.
 *
 * Moodle 4.5 ignores the attribute. Moodle 5.0 takes the light text but keeps its own page white, so that
 * Moodle's own texts are unreadable: there the plugins cannot be judged.
 *
 * @param {import('@playwright/test').Page} page The page under test.
 * @returns {Promise<boolean>} Whether Moodle's own content region stays readable.
 */
async function setDark(page) {
  await page.evaluate(() => document.documentElement.setAttribute('data-bs-theme', 'dark'));
  // The theme fades between colours; measured too early they are neither light nor dark.
  await page.waitForTimeout(700);
  return page.evaluate(() => {
    const light = (colour) => {
      const [r, g, b] = colour.match(/[\d.]+/g).map(Number);
      return 0.2126 * r + 0.7152 * g + 0.0722 * b > 128;
    };
    let el = document.querySelector('#region-main');
    const text = getComputedStyle(el).color;
    while (el.parentElement && /rgba\(0, 0, 0, 0\)|transparent/.test(getComputedStyle(el).backgroundColor)) {
      el = el.parentElement;
    }
    const background = getComputedStyle(el).backgroundColor;
    return light(text) !== (/rgba\(0, 0, 0, 0\)|transparent/.test(background) ? true : light(background));
  });
}

module.exports = { fillStable, loginAs, fillPasswordUnmask, open, submitForm, chooseCourse, env, fitsViewport,
  expectAccessible, axe, shot, jsReady, setDark };
