<?php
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
 * Behat step definitions for local_coursectrl.
 *
 * @package    local_coursectrl
 * @category   test
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// NOTE: no MOODLE_INTERNAL check here as this file is used by Behat.

use Behat\Mink\Exception\ExpectationException;

/**
 * Behat steps for local_coursectrl.
 */
class behat_local_coursectrl extends behat_base {
    // Navigation steps.

    /**
     * Navigate to the checks page for the given course (consistency tab).
     *
     * @Given /^I am on the checks page for course "(?P<shortname_string>(?:[^"]|\\")*)"$/
     * @param string $shortname Course short name.
     * @return void
     */
    public function i_am_on_the_checks_page_for_course(string $shortname): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $url = new moodle_url('/local/coursectrl/checks.php', ['courseid' => $course->id]);
        $this->getSession()->visit($this->locate_path($url->out_as_local_url(false)));
        $this->wait_for_pending_js();
    }

    /**
     * Navigate to a specific tab on the checks page.
     *
     * @Given /^I am on the checks page for course "(?P<shortname_string>(?:[^"]|\\")*)" tab "(?P<tab_string>(?:[^"]|\\")*)"$/
     * @param string $shortname Course short name.
     * @param string $tab       Tab name: consistency | risks | simulation.
     * @return void
     */
    public function i_am_on_the_checks_page_tab(string $shortname, string $tab): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $url = new moodle_url(
            '/local/coursectrl/checks.php',
            ['courseid' => $course->id, 'tab' => $tab]
        );
        $this->getSession()->visit($this->locate_path($url->out_as_local_url(false)));
        $this->wait_for_pending_js();
    }

    /**
     * Trigger a fresh risk assessment run for the given course.
     *
     * @Given /^I run the risk assessment for course "(?P<shortname_string>(?:[^"]|\\")*)"$/
     * @param string $shortname Course short name.
     * @return void
     */
    public function i_run_the_risk_assessment(string $shortname): void {
        $this->visit_risks($shortname);
        // Only the link of the page carries the session key, and without it no analysis starts.
        $parts = array_map(fn ($part) => "contains(@href, '{$part}')", ['tab=risks', 'run=1', 'sesskey=']);
        $link = $this->find('xpath', '//a[' . implode(' and ', $parts) . ']');
        $this->getSession()->visit($link->getAttribute('href'));
        $this->wait_for_pending_js();
    }

    /**
     * Open the address of a fresh risk assessment without the session key, as a link on another site would.
     *
     * @Given /^I follow a foreign link to the risk assessment for course "(?P<shortname_string>(?:[^"]|\\")*)"$/
     * @param string $shortname Course short name.
     * @return void
     */
    public function i_follow_a_foreign_link_to_the_risk_assessment(string $shortname): void {
        $this->visit_risks($shortname, ['run' => 1]);
    }

    /**
     * Open the risk assessment of a course.
     *
     * @param string $shortname Course short name.
     * @param array $params More parameters of the address.
     */
    private function visit_risks(string $shortname, array $params = []): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $url = new moodle_url('/local/coursectrl/checks.php', ['courseid' => $course->id, 'tab' => 'risks'] + $params);
        $this->getSession()->visit($this->locate_path($url->out_as_local_url(false)));
        $this->wait_for_pending_js();
    }

    /**
     * Navigate to the Course Control Hub dashboard for a course.
     *
     * @Given I am on the coursectrl dashboard for course :shortname
     * @param string $shortname Course shortname.
     * @return void
     */
    public function i_am_on_the_coursectrl_dashboard_for_course(string $shortname): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $url = new moodle_url('/local/coursectrl/index.php', ['courseid' => $course->id]);
        $this->getSession()->visit($this->locate_path($url->out_as_local_url(false)));
        $this->wait_for_pending_js();
    }

    /**
     * The real dashboard root is on the page, with exactly its four stat tiles (Local #73, AK5).
     *
     * Fails on error pages, on a 404 and on the "no valid course" notice, because none of them
     * carries the root marker.
     *
     * @Then the coursectrl dashboard root with its four tiles should be shown
     * @return void
     */
    public function the_coursectrl_dashboard_root_with_its_four_tiles_should_be_shown(): void {
        $page = $this->getSession()->getPage();
        if ($page->find('css', "[data-rel='fatalerror']")) {
            throw new ExpectationException('The page shows a fatal error.', $this->getSession());
        }
        $root = $page->find('css', "[data-region='local_coursectrl-dashboard']");
        if (!$root) {
            throw new ExpectationException('The dashboard root is missing.', $this->getSession());
        }
        $tiles = $root->findAll('css', "[data-region='local_coursectrl-dashboard-tile']");
        if (count($tiles) !== 4) {
            throw new ExpectationException('Expected 4 dashboard tiles, found ' . count($tiles) . '.', $this->getSession());
        }
    }

    /**
     * The dashboard root is not on the page.
     *
     * @Then the coursectrl dashboard root should not exist
     * @return void
     */
    public function the_coursectrl_dashboard_root_should_not_exist(): void {
        if ($this->getSession()->getPage()->find('css', "[data-region='local_coursectrl-dashboard']")) {
            throw new ExpectationException('The dashboard root is present.', $this->getSession());
        }
    }

    /**
     * Navigate to the timeline page for a course.
     *
     * @Given I am on the timeline page for course :shortname
     * @param string $shortname Course shortname.
     * @return void
     */
    public function i_am_on_the_timeline_page_for_course(string $shortname): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $url = new moodle_url('/local/coursectrl/timeline.php', ['courseid' => $course->id]);
        $this->getSession()->visit($this->locate_path($url->out_as_local_url(false)));
        $this->wait_for_pending_js();
    }

    /**
     * Navigate to the timeline textreview tab for a course.
     *
     * @Given I am on the textreview tab for course :shortname
     * @param string $shortname Course shortname.
     * @return void
     */
    public function i_am_on_the_textreview_tab_for_course(string $shortname): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $url = new moodle_url(
            '/local/coursectrl/timeline.php',
            ['courseid' => $course->id, 'tab' => 'textreview']
        );
        $this->getSession()->visit($this->locate_path($url->out_as_local_url(false)));
        $this->wait_for_pending_js();
    }

    /**
     * Navigate to the manage page for the given course.
     *
     * @Given /^I am on the manage page for course "(?P<shortname_string>(?:[^"]|\\")*)"$/
     * @param string $shortname Course short name.
     * @return void
     */
    public function i_am_on_the_manage_page_for_course(string $shortname): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $url = new moodle_url('/local/coursectrl/manage.php', ['courseid' => $course->id]);
        $this->getSession()->visit($this->locate_path($url->out_as_local_url(false)));
        $this->wait_for_pending_js();
    }

    /**
     * Navigate to the history page for the given course.
     *
     * @Given /^I am on the history page for course "(?P<shortname_string>(?:[^"]|\\")*)"$/
     * @param string $shortname Course short name.
     * @return void
     */
    public function i_am_on_the_history_page_for_course(string $shortname): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $url = new moodle_url('/local/coursectrl/history.php', ['courseid' => $course->id]);
        $this->getSession()->visit($this->locate_path($url->out_as_local_url(false)));
        $this->wait_for_pending_js();
    }

    // Shift-modal interaction steps.

    /**
     * Click the first shift-slot button visible on the timeline.
     *
     * @When I click the first slot shift button on the timeline
     * @return void
     */
    public function i_click_first_slot_shift_button(): void {
        $btn = $this->find('css', '[data-action="shift-slot"]');
        if ($btn === null) {
            throw new ExpectationException('No shift-slot button found on the timeline', $this->getSession());
        }
        $btn->click();
        $this->wait_for_pending_js();
    }

    /**
     * Click the first shift-following button visible on the timeline.
     *
     * @When I click the first following shift button on the timeline
     * @return void
     */
    public function i_click_first_following_shift_button(): void {
        $btn = $this->find('css', '[data-action="shift-following"]');
        if ($btn === null) {
            throw new ExpectationException('No shift-following button found on the timeline', $this->getSession());
        }
        $btn->click();
        $this->wait_for_pending_js();
    }

    /**
     * Click the first shift-entry button for a specific module type on the timeline.
     *
     * @When I click the entry shift button for :modtype on the timeline
     * @param string $modtype Module type, e.g. "assign", "forum".
     * @return void
     */
    public function i_click_entry_shift_button_for_modtype(string $modtype): void {
        // The entry row renders the module monologo icon; its image URL contains "/mod_<modname>/".
        $modtype = clean_param($modtype, PARAM_PLUGIN);
        $xpath = "//li[.//img[contains(@src, '/mod_{$modtype}/')]]//button[@data-action='shift-entry']";
        $buttons = $this->getSession()->getPage()->findAll('xpath', $xpath);
        if (empty($buttons)) {
            throw new ExpectationException(
                'No shift-entry button found for module type \'' . $modtype . '\'',
                $this->getSession()
            );
        }
        reset($buttons)->click();
        $this->wait_for_pending_js();
    }

    /**
     * Set the days delta input in the open shift modal.
     *
     * @When I set the shift days to :days
     * @param int $days Number of days.
     * @return void
     */
    public function i_set_shift_days(int $days): void {
        $this->getSession()->executeScript(
            "document.getElementById('coursectrl-shift-delta-days').value = '" . (int) $days . "';"
        );
    }

    /**
     * Set the hours delta input in the open shift modal.
     *
     * @When I set the shift hours to :hours
     * @param int $hours Number of hours.
     * @return void
     */
    public function i_set_shift_hours(int $hours): void {
        $this->getSession()->executeScript(
            "document.getElementById('coursectrl-shift-delta-hours').value = '" . (int) $hours . "';"
        );
    }

    /**
     * Set the minutes delta input in the open shift modal.
     *
     * @When I set the shift minutes to :minutes
     * @param int $minutes Number of minutes.
     * @return void
     */
    public function i_set_shift_minutes(int $minutes): void {
        $this->getSession()->executeScript(
            "document.getElementById('coursectrl-shift-delta-minutes').value = '" . (int) $minutes . "';"
        );
    }

    /**
     * Enable the followdeps checkbox in the shift modal.
     *
     * @When I enable the followdeps checkbox in the shift modal
     * @return void
     */
    public function i_enable_followdeps_checkbox(): void {
        $cb = $this->find('css', '#coursectrl-shift-followdeps-cb');
        if ($cb === null) {
            throw new ExpectationException('Followdeps checkbox not found in shift modal', $this->getSession());
        }
        if (!$cb->isChecked()) {
            $cb->click();
        }
    }

    /**
     * Assert the followdeps checkbox is visible and unchecked by default.
     *
     * @Then the followdeps checkbox should be present and unchecked
     */
    public function followdeps_checkbox_should_be_unchecked(): void {
        $cb = $this->find('css', '#coursectrl-shift-followdeps-cb');
        if ($cb === null) {
            throw new ExpectationException('Followdeps checkbox not found', $this->getSession());
        }
        if ($cb->isChecked()) {
            throw new ExpectationException('Followdeps checkbox should be unchecked', $this->getSession());
        }
    }

    /**
     * Click the Preview button in the shift modal and wait for the AJAX response.
     *
     * @When I click the shift preview button and wait
     * @return void
     */
    public function i_click_shift_preview_and_wait(): void {
        $btn = $this->find('css', '[data-ccwf-action="preview"]');
        if ($btn === null) {
            throw new ExpectationException('Shift preview button not found', $this->getSession());
        }
        $btn->click();
        $this->getSession()->wait(4000);
        $this->wait_for_pending_js();
    }

    /**
     * Assert that the shift preview summary matches the given text fragment.
     *
     * @Then the shift preview summary should contain :text
     * @param string $text Expected text fragment (e.g. "1 Felder in 1 Aktivität").
     */
    public function shift_preview_summary_should_contain(string $text): void {
        $body = $this->find('css', '[data-ccwf-preview-body]');
        if ($body === null) {
            throw new ExpectationException('Shift preview body not found', $this->getSession());
        }
        if (strpos($body->getText(), $text) === false) {
            throw new ExpectationException(
                "Shift preview body does not contain '{$text}'. Got: " . substr($body->getText(), 0, 200),
                $this->getSession()
            );
        }
    }

    /**
     * Assert that the preview contains an activity icon for a specific module type.
     *
     * @Then the shift preview should contain a :modtype activity icon
     * @param string $modtype Module type, e.g. "assign".
     */
    public function preview_should_contain_activity_icon(string $modtype): void {
        $img = $this->find('css', '[data-ccwf-preview-body] img[src*="mod_' . $modtype . '"]');
        if ($img === null) {
            throw new ExpectationException(
                "No '{$modtype}' activity icon found in shift preview",
                $this->getSession()
            );
        }
    }

    /**
     * Click the (i) info-toggle button in the preview for a given index (1-based).
     *
     * @When I click the preview info button :index
     * @param int $index 1-based index of the info button.
     * @return void
     */
    public function i_click_preview_info_button(int $index): void {
        $buttons = $this->find_all('css', '[data-ccwf-preview-body] .ccwf-preview-toggle');
        $idx = (int) $index - 1;
        if (!isset($buttons[$idx])) {
            throw new ExpectationException(
                "Preview info button #{$index} not found (found " . count($buttons) . ')',
                $this->getSession()
            );
        }
        $buttons[$idx]->click();
        $this->wait_for_pending_js();
    }

    /**
     * Enable the "text review after shift" checkbox in the preview step.
     *
     * @When I enable the text review checkbox in the shift preview
     * @return void
     */
    public function i_enable_text_review_checkbox(): void {
        $cb = $this->find('css', '#ccwf-scantext-cb');
        if ($cb === null) {
            throw new ExpectationException(
                'Text-review checkbox (#ccwf-scantext-cb) not found in preview step',
                $this->getSession()
            );
        }
        if (!$cb->isChecked()) {
            $cb->click();
        }
    }

    /**
     * Click "Verschiebung anwenden" and wait for the AJAX result.
     *
     * @When I apply the shift and wait
     * @return void
     */
    public function i_apply_shift_and_wait(): void {
        $btn = $this->find('css', '[data-ccwf-action="execute"]');
        if ($btn === null) {
            throw new ExpectationException('Execute shift button not found', $this->getSession());
        }
        $btn->click();
        $this->getSession()->wait(5000);
        $this->wait_for_pending_js();
    }

    /**
     * Assert the shift success message.
     *
     * @Then the shift modal should show :count shifted entry message
     * @param int $count Expected number of shifted entries.
     */
    public function shift_modal_should_show_success(int $count): void {
        $body = $this->find('css', '[data-ccwf-preview-body]');
        if ($body === null) {
            throw new ExpectationException('Shift preview body not found after apply', $this->getSession());
        }
        $text = $body->getText();
        if (strpos($text, (string) $count) === false) {
            throw new ExpectationException(
                "Expected count '{$count}' not found in success message. Got: " . substr($text, 0, 200),
                $this->getSession()
            );
        }
    }

    /**
     * Assert the shift modal is currently visible (display:block or visible class).
     *
     * @Then the shift modal should be visible
     */
    public function shift_modal_should_be_visible(): void {
        $dialog = $this->find('css', '#coursectrl-shift-dialog');
        if ($dialog === null) {
            throw new ExpectationException('Shift dialog element not found', $this->getSession());
        }
        $style = $dialog->getAttribute('style') ?? '';
        $classes = $dialog->getAttribute('class') ?? '';
        if (strpos($style, 'display: block') === false && strpos($classes, 'show') === false) {
            throw new ExpectationException('Shift dialog is not visible', $this->getSession());
        }
    }

    /**
     * Assert the shift modal is closed (hidden).
     *
     * @Then the shift modal should be closed
     */
    public function shift_modal_should_be_closed(): void {
        $dialog = $this->find('css', '#coursectrl-shift-dialog');
        if ($dialog === null) {
            return; // Already gone from DOM = closed.
        }
        $style = $dialog->getAttribute('style') ?? '';
        if (strpos($style, 'display: none') !== false || strpos($style, 'display:none') !== false) {
            return;
        }
        $classes = $dialog->getAttribute('class') ?? '';
        if (strpos($classes, 'show') !== false) {
            throw new ExpectationException('Shift dialog is still visible (has class "show")', $this->getSession());
        }
    }

    /**
     * Assert that the text review modal (step 3) is visible.
     *
     * @Then the text review step should be visible in the shift modal
     */
    public function text_review_step_should_be_visible(): void {
        $step3 = $this->find('css', '[data-ccwf-step="3"]:not(.d-none)');
        if ($step3 === null) {
            throw new ExpectationException(
                'Text review step 3 is not visible in the shift modal',
                $this->getSession()
            );
        }
    }

    /**
     * Click the first (i) context button in the text review step and wait.
     *
     * @When I click the first context button in the text review step
     * @return void
     */
    public function i_click_first_context_button_in_text_review(): void {
        $btn = $this->find('css', '[data-ccwf-step="3"] .ccwf-ctx-btn');
        if ($btn === null) {
            throw new ExpectationException('No context button found in text review step', $this->getSession());
        }
        $btn->click();
        $this->wait_for_pending_js();
    }

    /**
     * Select the first N text hit checkboxes in the text review step.
     *
     * @When I select the first :count text hit checkboxes
     * @param int $count Number of checkboxes to check.
     * @return void
     */
    public function i_select_first_text_hit_checkboxes(int $count): void {
        $checkboxes = $this->find_all('css', '[data-ccwf-step="3"] .ccwf-hit-cb');
        $n = min((int) $count, count($checkboxes));
        for ($i = 0; $i < $n; $i++) {
            if (!$checkboxes[$i]->isChecked()) {
                $checkboxes[$i]->click();
            }
        }
    }

    /**
     * Click "Ausgewählte Textänderungen anwenden" and wait.
     *
     * @When I apply the selected text changes and wait
     * @return void
     */
    public function i_apply_selected_text_changes(): void {
        $btn = $this->find('css', '[data-ccwf-action="apply-text"]');
        if ($btn === null) {
            throw new ExpectationException('Apply-text button not found', $this->getSession());
        }
        $btn->click();
        $this->getSession()->wait(5000);
        $this->wait_for_pending_js();
    }

    // Text-review tab interaction steps.

    /**
     * Assert that an activity icon for a given module type is present in
     * the text review table on the timeline Textprüfung tab.
     *
     * @Then the textreview table should contain a :modtype icon
     * @param string $modtype Module type, e.g. "assign".
     */
    public function textreview_table_should_contain_icon(string $modtype): void {
        $img = $this->find('css', '#coursectrl-textreview-table img[src*="mod_' . $modtype . '"]');
        if ($img === null) {
            throw new ExpectationException(
                "No '{$modtype}' icon found in text review table",
                $this->getSession()
            );
        }
    }

    /**
     * Set the text review delta days input (spinner) by clicking the up/down arrow
     * or by directly setting the value via JS.
     *
     * @When I set the textreview delta to :days days
     * @param int $days Delta in days (positive or negative).
     * @return void
     */
    public function i_set_textreview_delta_days(int $days): void {
        $this->getSession()->executeScript(
            "var el = document.getElementById('coursectrl-textreview-delta-days');"
            . "if (el) { el.value = '" . (int) $days . "'; el.dispatchEvent(new Event('change')); }"
        );
    }

    /**
     * Apply text changes from the Textprüfung tab (not from the shift modal).
     *
     * @When I apply text changes from the textreview tab and wait
     * @return void
     */
    public function i_apply_text_changes_from_tab(): void {
        $btn = $this->find('css', '#coursectrl-textreview-apply-btn');
        if ($btn === null) {
            throw new ExpectationException('Text review apply button not found on tab', $this->getSession());
        }
        $btn->click();
        $this->getSession()->wait(1000); // Confirmation modal opens.
        $this->wait_for_pending_js();
        // Confirm in the modal if it appears.
        $confirmbtn = $this->getSession()->getPage()->find('css', '#coursectrl-textreview-modal-apply');
        if ($confirmbtn !== null && $confirmbtn->isVisible()) {
            $confirmbtn->click();
            $this->getSession()->wait(5000);
            $this->wait_for_pending_js();
        }
    }

    // Database assertion steps.

    /**
     * Assert that the duedate of an assignment was shifted by a given number of days.
     * The original duedate is read from the DB and compared to the shifted expectation.
     *
     * @Then /^the duedate of assign "?(.+?)"? in course "?(\S+?)"? should be shifted by (-?\d+) day\(s\) from (-?\d+)$/
     * @param string $name        Assignment name.
     * @param string $shortname   Course shortname.
     * @param int    $days        Number of days to shift.
     * @param int    $originalts  Original Unix timestamp to compute expected value from.
     * @return void
     */
    public function duedate_should_be_shifted(
        string $name,
        string $shortname,
        int $days,
        int $originalts
    ): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $assign = $DB->get_record('assign', ['course' => $course->id, 'name' => $name], 'id, duedate', MUST_EXIST);
        $expected = $originalts + ($days * DAYSECS);
        $actual   = (int) $assign->duedate;
        // 60 s tolerance for DST edge cases.
        if (abs($actual - $expected) > 60) {
            throw new ExpectationException(
                "Expected duedate ~{$expected}, got {$actual} (diff " . ($actual - $expected) . ' s)',
                $this->getSession()
            );
        }
    }

    /**
     * Assert that the completionexpected of a course module was shifted by a given
     * number of days from a known original timestamp.
     *
     * @Then /^the completionexpected of (\w+) "?(.+?)"? in course "?(\S+?)"? should be shifted by (-?\d+) day\(s\) from (-?\d+)$/
     * @param string $modtype     Module type (e.g. "forum").
     * @param string $name        Module instance name.
     * @param string $shortname   Course shortname.
     * @param int    $days        Number of days to shift.
     * @param int    $originalts  Original Unix timestamp.
     * @return void
     */
    public function completionexpected_should_be_shifted(
        string $modtype,
        string $name,
        string $shortname,
        int $days,
        int $originalts
    ): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $instance = $DB->get_record($modtype, ['course' => $course->id, 'name' => $name], 'id', MUST_EXIST);
        $module   = $DB->get_record('modules', ['name' => $modtype], 'id', MUST_EXIST);
        $cm = $DB->get_record(
            'course_modules',
            ['course' => $course->id, 'module' => $module->id, 'instance' => $instance->id],
            'id, completionexpected',
            MUST_EXIST
        );
        $expected = $originalts + ($days * DAYSECS);
        $actual   = (int) $cm->completionexpected;
        if (abs($actual - $expected) > 60) {
            throw new ExpectationException(
                "Expected completionexpected ~{$expected}, got {$actual}",
                $this->getSession()
            );
        }
    }

    /**
     * Assert that the duedate of an assignment is still the original value (not shifted).
     *
     * @Then the duedate of assign :name in course :shortname should still be :originalts
     * @param string $name       Assignment name.
     * @param string $shortname  Course shortname.
     * @param int    $originalts Expected original Unix timestamp.
     * @return void
     */
    public function duedate_should_still_be(string $name, string $shortname, int $originalts): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $assign = $DB->get_record('assign', ['course' => $course->id, 'name' => $name], 'id, duedate', MUST_EXIST);
        $actual = (int) $assign->duedate;
        if (abs($actual - $originalts) > 60) {
            throw new ExpectationException(
                "Expected duedate to remain {$originalts}, but got {$actual}",
                $this->getSession()
            );
        }
    }

    /**
     * Set completionexpected for a course module directly in the database.
     * Needed because Behat generators do not expose this CM-level field.
     *
     * @Given the completionexpected of :modtype :name in course :shortname is :timestamp
     * @param string $modtype   Module type.
     * @param string $name      Module instance name.
     * @param string $shortname Course shortname.
     * @param int    $timestamp Unix timestamp to set.
     * @return void
     */
    public function set_completionexpected(
        string $modtype,
        string $name,
        string $shortname,
        int $timestamp
    ): void {
        global $DB;
        $course   = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $instance = $DB->get_record($modtype, ['course' => $course->id, 'name' => $name], 'id', MUST_EXIST);
        $module   = $DB->get_record('modules', ['name' => $modtype], 'id', MUST_EXIST);
        $cm = $DB->get_record(
            'course_modules',
            ['course' => $course->id, 'module' => $module->id, 'instance' => $instance->id],
            'id',
            MUST_EXIST
        );
        $DB->set_field('course_modules', 'completionexpected', $timestamp, ['id' => $cm->id]);
        rebuild_course_cache($course->id, true);
    }
    /**
     * Click the shift-entry button for a specific activity name and field key.
     * More precise than the module-type-only variant when multiple activities
     * of the same type appear on the timeline.
     *
     * @When I click the entry shift button for activity :name and field :fieldkey
     * @param string $name     Activity name as displayed in the timeline link text.
     * @param string $fieldkey Raw technical field key, e.g. "duedate".
     * @return void
     */
    public function i_click_entry_shift_button_for_activity_and_field(
        string $name,
        string $fieldkey
    ): void {
        $selector = '[data-action="shift-entry"][data-field="' . $fieldkey . '"]';
        $buttons = $this->find_all('css', $selector);
        foreach ($buttons as $btn) {
            $li = $btn->getParent()->getParent();
            if ($li && strpos($li->getText(), $name) !== false) {
                $btn->click();
                $this->wait_for_pending_js();
                return;
            }
        }
        throw new \Behat\Mink\Exception\ExpectationException(
            "No shift-entry button found for activity '{$name}' and field '{$fieldkey}'",
            $this->getSession()
        );
    }

    /**
     * Assert that the entry shift button for a given activity + field carries
     * the correct data-source and data-field attributes (not a localized label).
     *
     * @Then the entry shift button for :name and fieldkey :fieldkey should carry correct data attributes
     * @param string $name     Activity name.
     * @param string $fieldkey Expected raw field key in data-field attribute.
     */
    public function entry_shift_button_should_carry_correct_data_attrs(
        string $name,
        string $fieldkey
    ): void {
        // Use find_all + parent traversal to avoid non-portable :contains() / :has().
        $buttons = $this->find_all('css', '[data-action="shift-entry"][data-field="' . $fieldkey . '"]');
        $btn = null;
        foreach ($buttons as $candidate) {
            $li = $candidate->find('xpath', 'ancestor::li[1]');
            if ($li && strpos($li->getText(), $name) !== false) {
                $btn = $candidate;
                break;
            }
        }
        if ($btn === null) {
            throw new ExpectationException(
                'Shift-entry button with data-field="' . $fieldkey . '" not found for activity "' . $name . '".' .
                ' Check that fieldkey (not fieldlabel) is used in data-field.',
                $this->getSession()
            );
        }
        $source = $btn->getAttribute('data-source');
        if ($source === null || $source === '') {
            throw new ExpectationException(
                'data-source attribute is missing on shift-entry button for "' . $name . '" / "' . $fieldkey . '".',
                $this->getSession()
            );
        }
        $timestamp = $btn->getAttribute('data-timestamp');
        if ($timestamp === null || $timestamp === '') {
            throw new ExpectationException(
                'data-timestamp attribute is missing on shift-entry button for "' . $name . '" / "' . $fieldkey . '".',
                $this->getSession()
            );
        }
    }

    /**
     * Click the slot-shift button for the slot at a specific Unix timestamp.
     *
     * @When I click the slot shift button for timestamp :ts
     * @param int $ts Unix timestamp of the target slot.
     * @return void
     */
    public function i_click_slot_shift_button_for_timestamp(int $ts): void {
        $btn = $this->find(
            'css',
            '[data-action="shift-slot"][data-timestamp="' . $ts . '"]'
        );
        if ($btn === null) {
            throw new ExpectationException(
                'No slot-shift button found for timestamp ' . $ts,
                $this->getSession()
            );
        }
        $btn->click();
        $this->wait_for_pending_js();
    }

    /**
     * Click the following-shift button for the slot at a specific Unix timestamp.
     *
     * @When I click the following shift button for timestamp :ts
     * @param int $ts Unix timestamp of the target slot.
     * @return void
     */
    public function i_click_following_shift_button_for_timestamp(int $ts): void {
        $btn = $this->find(
            'css',
            '[data-action="shift-following"][data-timestamp="' . $ts . '"]'
        );
        if ($btn === null) {
            throw new ExpectationException(
                'No following-shift button found for timestamp ' . $ts,
                $this->getSession()
            );
        }
        $btn->click();
        $this->wait_for_pending_js();
    }

    /**
     * Set a completion-based availability dependency between two activities
     * by writing the Moodle availability JSON directly to course_modules.
     *
     * @Given the availability of :modtype :name in course :shortname depends on completion of :modtype2 :name2
     * @param string $modtype    Module type of the dependent activity (e.g. "quiz").
     * @param string $name       Name of the dependent activity.
     * @param string $shortname  Course shortname.
     * @param string $modtype2   Module type of the prerequisite activity.
     * @param string $name2      Name of the prerequisite activity.
     * @return void
     */
    public function set_availability_completion_dependency(
        string $modtype,
        string $name,
        string $shortname,
        string $modtype2,
        string $name2
    ): void {
        global $DB;
        $course  = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $prereq  = $DB->get_record($modtype2, ['course' => $course->id, 'name' => $name2], 'id', MUST_EXIST);
        $prereqcm = get_coursemodule_from_instance($modtype2, (int) $prereq->id, (int) $course->id, false, MUST_EXIST);
        $mod = $DB->get_record($modtype, ['course' => $course->id, 'name' => $name], 'id', MUST_EXIST);
        $cm  = get_coursemodule_from_instance($modtype, (int) $mod->id, (int) $course->id, false, MUST_EXIST);
        $avail = json_encode([
            'op'   => '&',
            'c'    => [['type' => 'completion', 'cm' => (int) $prereqcm->id, 'e' => 1]],
            'showc' => [true],
        ]);
        $DB->set_field('course_modules', 'availability', $avail, ['id' => $cm->id]);
        rebuild_course_cache((int) $course->id, true);
    }

    /**
     * Assert that the timeopen of a quiz was shifted by a number of days.
     *
     * @Then /^the timeopen of quiz "?(.+?)"? in course "?(\S+?)"? should be shifted by (-?\d+) day\(s\) from (-?\d+)$/
     * @param string $name       Quiz instance name.
     * @param string $shortname  Course shortname.
     * @param int    $days       Number of days shifted.
     * @param int    $originalts Original Unix timestamp.
     * @return void
     */
    public function timeopen_of_quiz_should_be_shifted(
        string $name,
        string $shortname,
        int $days,
        int $originalts
    ): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $row = $DB->get_record('quiz', ['course' => $course->id, 'name' => $name], 'timeopen', MUST_EXIST);
        $expected = $originalts + ($days * DAYSECS);
        $actual = (int) $row->timeopen;
        if (abs($actual - $expected) > 60) {
            throw new \Behat\Mink\Exception\ExpectationException(
                'quiz.timeopen: expected ~' . $expected . ', got ' . $actual,
                $this->getSession()
            );
        }
    }

    /**
     * Assert that the timeopen of a quiz has not changed.
     *
     * @Then the timeopen of quiz :name in course :shortname should still be :originalts
     * @param string $name       Quiz instance name.
     * @param string $shortname  Course shortname.
     * @param int    $originalts Expected unchanged timestamp.
     * @return void
     */
    public function timeopen_of_quiz_should_still_be(
        string $name,
        string $shortname,
        int $originalts
    ): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $row = $DB->get_record('quiz', ['course' => $course->id, 'name' => $name], 'timeopen', MUST_EXIST);
        $actual = (int) $row->timeopen;
        if (abs($actual - $originalts) > 60) {
            throw new \Behat\Mink\Exception\ExpectationException(
                'quiz.timeopen: expected to remain ' . $originalts . ', got ' . $actual,
                $this->getSession()
            );
        }
    }

    /**
     * Assert that the timeclose of a quiz was shifted by a number of days.
     *
     * @Then /^the timeclose of quiz "?(.+?)"? in course "?(\S+?)"? should be shifted by (-?\d+) day\(s\) from (-?\d+)$/
     * @param string $name       Quiz instance name.
     * @param string $shortname  Course shortname.
     * @param int    $days       Number of days shifted.
     * @param int    $originalts Original Unix timestamp.
     * @return void
     */
    public function timeclose_of_quiz_should_be_shifted(
        string $name,
        string $shortname,
        int $days,
        int $originalts
    ): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $row = $DB->get_record('quiz', ['course' => $course->id, 'name' => $name], 'timeclose', MUST_EXIST);
        $expected = $originalts + ($days * DAYSECS);
        $actual = (int) $row->timeclose;
        if (abs($actual - $expected) > 60) {
            throw new \Behat\Mink\Exception\ExpectationException(
                'quiz.timeclose: expected ~' . $expected . ', got ' . $actual,
                $this->getSession()
            );
        }
    }

    /**
     * Assert that the timeclose of a quiz has not changed.
     *
     * @Then the timeclose of quiz :name in course :shortname should still be :originalts
     * @param string $name       Quiz instance name.
     * @param string $shortname  Course shortname.
     * @param int    $originalts Expected unchanged timestamp.
     * @return void
     */
    public function timeclose_of_quiz_should_still_be(
        string $name,
        string $shortname,
        int $originalts
    ): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $row = $DB->get_record('quiz', ['course' => $course->id, 'name' => $name], 'timeclose', MUST_EXIST);
        $actual = (int) $row->timeclose;
        if (abs($actual - $originalts) > 60) {
            throw new \Behat\Mink\Exception\ExpectationException(
                'quiz.timeclose: expected to remain ' . $originalts . ', got ' . $actual,
                $this->getSession()
            );
        }
    }

    /**
     * Assert that the completionexpected of an assign was shifted by a number of days.
     *
     * No Behat annotation here: covered by the generic completionexpected step above.
     * @param string $name       Assign instance name.
     * @param string $shortname  Course shortname.
     * @param int    $days       Number of days shifted.
     * @param int    $originalts Original Unix timestamp.
     * @return void
     */
    public function completionexpected_of_assign_should_be_shifted(
        string $name,
        string $shortname,
        int $days,
        int $originalts
    ): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $assign = $DB->get_record('assign', ['course' => $course->id, 'name' => $name], 'id', MUST_EXIST);
        $cm = get_coursemodule_from_instance('assign', (int) $assign->id, (int) $course->id, false, MUST_EXIST);
        $expected = $originalts + ($days * DAYSECS);
        $actual = (int) $DB->get_field('course_modules', 'completionexpected', ['id' => $cm->id]);
        if (abs($actual - $expected) > 60) {
            throw new \Behat\Mink\Exception\ExpectationException(
                'completionexpected: expected ~' . $expected . ', got ' . $actual,
                $this->getSession()
            );
        }
    }

    /**
     * Assert that completionexpected of a course module has not changed.
     *
     * @Then the completionexpected of :modtype :name in course :shortname should still be :originalts
     * @param string $modtype    Module type (e.g. "forum").
     * @param string $name       Activity name.
     * @param string $shortname  Course shortname.
     * @param int    $originalts Expected unchanged timestamp.
     * @return void
     */
    public function completionexpected_should_still_be(
        string $modtype,
        string $name,
        string $shortname,
        int $originalts
    ): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $mod = $DB->get_record($modtype, ['course' => $course->id, 'name' => $name], 'id', MUST_EXIST);
        $cm = get_coursemodule_from_instance($modtype, $mod->id, $course->id, false, MUST_EXIST);
        $actual = (int) $DB->get_field('course_modules', 'completionexpected', ['id' => $cm->id]);
        if (abs($actual - $originalts) > 60) {
            throw new ExpectationException(
                "Expected completionexpected to remain {$originalts}, but got {$actual}",
                $this->getSession()
            );
        }
    }

    /**
     * Assert that the current user is refused access to a plugin page.
     *
     * Opens the page, checks that Moodle rendered the "no permissions" error
     * and then returns to the site home page, so that the expected error
     * page is not reported as an unexpected exception after the step.
     *
     * @Then I should be denied access to the :page page for course :shortname
     * @param string $page      Entry point name without ".php", e.g. "history".
     * @param string $shortname Course short name.
     * @return void
     */
    public function i_should_be_denied_access_to_page(string $page, string $shortname): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $url = new moodle_url('/local/coursectrl/' . clean_param($page, PARAM_ALPHANUMEXT) . '.php', [
            'courseid' => $course->id,
        ]);
        $this->getSession()->visit($this->locate_path($url->out_as_local_url(false)));
        $expected = explode(' (', get_string('nopermissions', 'error', ''))[0];
        $text = $this->getSession()->getPage()->getText();
        $this->getSession()->visit($this->locate_path('/'));
        if (strpos($text, $expected) === false) {
            throw new ExpectationException(
                "Expected access to '{$page}' to be denied, but the page did not show the permission error.",
                $this->getSession()
            );
        }
    }

    // Simulation scenario steps (issues #67-#69).

    /**
     * Canonical input of an activity in the simulation form.
     *
     * @param string $field completed | passed | grade.
     * @param string $activity Activity name.
     * @param bool $proxy True for the quick-edit proxy in the next-step card.
     * @return \Behat\Mink\Element\NodeElement
     */
    protected function simulation_input(string $field, string $activity, bool $proxy = false): \Behat\Mink\Element\NodeElement {
        if (!$proxy && $this->running_javascript()) {
            // The canonical inputs live in a collapsible <details> element.
            $this->getSession()->executeScript(
                "document.querySelectorAll('[data-region=\"local_coursectrl-simstates\"]').forEach(function(d) { d.open = true; });"
            );
        }
        $literal = behat_context_helper::escape($activity);
        if ($proxy) {
            $xpath = "//tr[@data-region='local-coursectrl-sim-proxyrow'][.//a[normalize-space(.)={$literal}]]"
                . "//input[@data-proxy-field='{$field}']";
        } else {
            $xpath = "//tr[@data-region='local-coursectrl-sim-row'][@data-name={$literal}]//input[@data-field='{$field}']";
        }
        return $this->find('xpath', $xpath);
    }

    /**
     * Click the completed or passed checkbox of an activity in the simulation form.
     *
     * @When /^I click the simulated "(?P<field>completed|passed)" of "(?P<activity>(?:[^"]|\\")*)"(?P<proxy> in the next steps)?$/
     * @param string $field Field.
     * @param string $activity Activity name.
     * @param string $proxy Non-empty for the next-step proxy.
     * @return void
     */
    public function i_click_the_simulated_field(string $field, string $activity, string $proxy = ''): void {
        $input = $this->simulation_input($field, $activity, $proxy !== '');
        if ($this->running_javascript()) {
            $input->click();
        } else if ($input->isChecked()) {
            $input->uncheck();
        } else {
            $input->check();
        }
        $this->wait_for_pending_js();
    }

    /**
     * Enter a grade for an activity in the simulation form (fires a change event in JS runs).
     *
     * @When /^I set the simulated grade of "(?P<activity>(?:[^"]|\\")*)" to "(?P<value>[^"]*)"(?P<proxy> in the next steps)?$/
     * @param string $activity Activity name.
     * @param string $value Grade text, may be empty.
     * @param string $proxy Non-empty for the next-step proxy.
     * @return void
     */
    public function i_set_the_simulated_grade(string $activity, string $value, string $proxy = ''): void {
        $input = $this->simulation_input('grade', $activity, $proxy !== '');
        $input->setValue($value);
        if ($this->running_javascript()) {
            $this->getSession()->executeScript(
                "document.activeElement && document.activeElement.blur();"
            );
        }
        $this->wait_for_pending_js();
    }

    /**
     * Check the state of a simulation checkbox.
     *
     * @Then /^the simulated "(completed|passed)" of "([^"]*)" should be (checked|unchecked)( in the next steps)?$/
     * @param string $field Field.
     * @param string $activity Activity name.
     * @param string $state checked | unchecked.
     * @param string $proxy Non-empty for the next-step proxy.
     * @return void
     */
    public function the_simulated_field_should_be(string $field, string $activity, string $state, string $proxy = ''): void {
        $checked = $this->simulation_input($field, $activity, $proxy !== '')->isChecked();
        if ($checked !== ($state === 'checked')) {
            throw new ExpectationException("Simulated {$field} of '{$activity}' is not {$state}.", $this->getSession());
        }
    }

    /**
     * Check the grade value of an activity in the simulation form.
     *
     * @Then /^the simulated grade of "(?P<activity>(?:[^"]|\\")*)" should be "(?P<value>[^"]*)"(?P<proxy> in the next steps)?$/
     * @param string $activity Activity name.
     * @param string $value Expected text ('' for empty).
     * @param string $proxy Non-empty for the next-step proxy.
     * @return void
     */
    public function the_simulated_grade_should_be(string $activity, string $value, string $proxy = ''): void {
        $actual = (string) $this->simulation_input('grade', $activity, $proxy !== '')->getValue();
        if ($actual !== $value) {
            throw new ExpectationException(
                "Simulated grade of '{$activity}' is '{$actual}', expected '{$value}'.",
                $this->getSession()
            );
        }
    }

    /**
     * Every activity field has exactly one named input on the page (issue #67).
     *
     * @Then the simulation page should have exactly one named input per activity field
     * @return void
     */
    public function one_named_input_per_activity_field(): void {
        $page = $this->getSession()->getPage();
        $counts = [];
        foreach ($page->findAll('xpath', "//input[starts-with(@name, 'sim_')]") as $input) {
            $name = (string) $input->getAttribute('name');
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }
        $duplicates = array_keys(array_filter($counts, fn($n) => $n > 1));
        if (empty($counts) || !empty($duplicates)) {
            throw new ExpectationException(
                'Duplicate or missing simulation inputs: ' . implode(', ', $duplicates),
                $this->getSession()
            );
        }
        if ($page->findAll('xpath', "//input[@data-proxy-field][@name]")) {
            throw new ExpectationException('A quick-edit proxy has a name and would be submitted.', $this->getSession());
        }
    }

    /**
     * The page address addresses a stored scenario and contains no activity state.
     *
     * @Then the simulation scenario should be addressed by a token in the URL
     * @return void
     */
    public function the_scenario_should_be_addressed_by_token(): void {
        $url = $this->getSession()->getCurrentUrl();
        if (!preg_match('/[?&]scenario=[A-Za-z0-9]{20}(&|$)/', $url) || preg_match('/sim_(complete|passed|grade)/', $url)) {
            throw new ExpectationException("Unexpected simulation URL: {$url}", $this->getSession());
        }
    }

    /**
     * Open an old-style simulation link (query parameters) for one activity.
     *
     * @Given /^I open the legacy simulation link for course "([^"]*)" with grade "([^"]*)" and passed for "([^"]*)"$/
     * @param string $shortname Course short name.
     * @param string $grade Grade.
     * @param string $activity Activity name.
     * @return void
     */
    public function i_open_the_legacy_simulation_link(string $shortname, string $grade, string $activity): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $cmid = $this->get_cm_by_activity_name_in_course($course->id, $activity);
        $url = (new moodle_url('/local/coursectrl/simulation.php', ['courseid' => $course->id, 'run' => 1,
            'simdate' => '2026-07-01', 'simtime' => '10:00']))->out_as_local_url(false)
            . '&sim_grade%5B' . $cmid . '%5D=' . rawurlencode($grade) . '&sim_passed%5B' . $cmid . '%5D=1';
        $this->getSession()->visit($this->locate_path($url));
        $this->wait_for_pending_js();
    }

    /**
     * Restrict an activity to the completion of another activity of the same course.
     *
     * @Given /^the activity "([^"]*)" in course "([^"]*)" requires completion of "([^"]*)"$/
     * @param string $activity Restricted activity.
     * @param string $shortname Course short name.
     * @param string $prereq Prerequisite activity.
     * @return void
     */
    public function the_activity_requires_completion_of(string $activity, string $shortname, string $prereq): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $cmid = $this->get_cm_by_activity_name_in_course((int) $course->id, $activity);
        $prereqid = $this->get_cm_by_activity_name_in_course((int) $course->id, $prereq);
        $DB->set_field('course_modules', 'availability', json_encode(['op' => '&', 'showc' => [true],
            'c' => [['type' => 'completion', 'cm' => $prereqid, 'e' => 1]]]), ['id' => $cmid]);
        rebuild_course_cache((int) $course->id, true);
    }

    /**
     * Restrict an activity to a grouping, to its own grouping or to members of any group.
     *
     * @Given /^the activity "([^"]*)" in course "([^"]*)" is restricted to (grouping "[^"]*"|its own grouping|any group)$/
     * @param string $activity Restricted activity.
     * @param string $shortname Course short name.
     * @param string $what Kind of restriction.
     * @return void
     */
    public function the_activity_is_restricted_to(string $activity, string $shortname, string $what): void {
        global $DB;
        $course = $DB->get_record('course', ['shortname' => $shortname], 'id', MUST_EXIST);
        $cmid = $this->get_cm_by_activity_name_in_course((int) $course->id, $activity);
        if ($what === 'any group') {
            $condition = ['type' => 'group'];
        } else if ($what === 'its own grouping') {
            $condition = ['type' => 'grouping', 'activity' => true];
        } else {
            $name = trim(substr($what, strlen('grouping ')), '"');
            $condition = ['type' => 'grouping', 'id' => (int) $DB->get_field(
                'groupings',
                'id',
                ['courseid' => $course->id, 'name' => $name],
                MUST_EXIST
            )];
        }
        $DB->set_field('course_modules', 'availability', json_encode(['op' => '&', 'showc' => [true],
            'c' => [$condition]]), ['id' => $cmid]);
        rebuild_course_cache((int) $course->id, true);
    }

    /**
     * Access of an activity in the result table of the simulation.
     *
     * @Then /^the simulated access of "([^"]*)" should be "(pass|fail|unknown)"$/
     * @param string $activity Activity name.
     * @param string $status Expected status.
     * @return void
     */
    public function the_simulated_access_should_be(string $activity, string $status): void {
        $name = \behat_context_helper::escape($activity);
        $badge = ['pass' => 'yes', 'fail' => 'no', 'unknown' => 'sim_access_unknown'][$status];
        $label = \behat_context_helper::escape(get_string($badge, $status === 'unknown' ? 'local_coursectrl' : 'core'));
        $xpath = "//tr[@data-simaccess='{$status}'][.//a[normalize-space(.)={$name}]]"
            . "//span[contains(concat(' ', @class, ' '), ' badge ')][normalize-space(.)={$label}]";
        $this->find('xpath', $xpath, new ExpectationException(
            "'{$activity}' is not shown with access '{$status}'.",
            $this->getSession()
        ));
    }

    /**
     * Course completion criteria, stored through core's criterion classes.
     *
     * Rows: activity | name, grade | minimum course grade, self | 1, aggregation | all or any (overall).
     *
     * @Given /^the course "([^"]*)" is completed by:$/
     * @param string $shortname Course short name.
     * @param \Behat\Gherkin\Node\TableNode $criteria Criteria.
     * @return void
     */
    public function the_course_is_completed_by(string $shortname, \Behat\Gherkin\Node\TableNode $criteria): void {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');
        foreach (['activity', 'grade', 'self'] as $type) {
            require_once($CFG->dirroot . '/completion/criteria/completion_criteria_' . $type . '.php');
        }
        $courseid = (int) $DB->get_field('course', 'id', ['shortname' => $shortname], MUST_EXIST);
        $DB->delete_records('course_completion_criteria', ['course' => $courseid]);
        $data = (object) ['id' => $courseid];
        $overall = COMPLETION_AGGREGATION_ALL;
        foreach ($criteria->getRows() as [$type, $value]) {
            if ($type === 'activity') {
                $data->criteria_activity[$this->get_cm_by_activity_name_in_course($courseid, $value)] = 1;
            } else if ($type === 'grade') {
                $data->criteria_grade = 1;
                $data->criteria_grade_value = (float) $value;
            } else if ($type === 'self') {
                $data->criteria_self = 1;
            } else {
                $overall = $value === 'any' ? COMPLETION_AGGREGATION_ANY : COMPLETION_AGGREGATION_ALL;
            }
        }
        foreach (['activity', 'grade', 'self'] as $type) {
            if (isset($data->{'criteria_' . $type})) {
                $class = '\completion_criteria_' . $type;
                (new $class())->update_config($data);
            }
        }
        $aggregation = new \completion_aggregation(['course' => $courseid, 'criteriatype' => null]);
        $aggregation->setMethod($overall);
        $aggregation->save();
        \cache::make('core', 'completion')->purge();
    }

    /**
     * Course module id of an activity by name.
     *
     * @param int $courseid Course id.
     * @param string $name Activity name.
     * @return int
     */
    protected function get_cm_by_activity_name_in_course(int $courseid, string $name): int {
        foreach (get_fast_modinfo($courseid)->get_cms() as $cm) {
            if ($cm->name === $name) {
                return (int) $cm->id;
            }
        }
        throw new ExpectationException("Activity '{$name}' not found.", $this->getSession());
    }
}
