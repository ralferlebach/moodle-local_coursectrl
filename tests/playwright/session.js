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
 * Addresses that need the session key of the signed-in user.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Add the session key to the address of a fresh deep analysis; any other address stays as it is.
 *
 * @param {import('@playwright/test').Page} page Page of the signed-in user.
 * @param {string} url Address.
 * @returns {Promise<string>}
 */
async function withKey(page, url) {
  return url.includes('run=1') ? `${url}&sesskey=${await page.evaluate(() => window.M.cfg.sesskey)}` : url;
}

module.exports = { withKey };
