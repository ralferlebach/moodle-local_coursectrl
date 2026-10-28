@local @local_coursectrl @local_coursectrl_simulation
Feature: Simulation scenarios have one source of truth and survive reloads
  As a teacher
  I want my assumed activity states to stay exactly as I set them
  So that the simulation shows what I asked for (issues #67, #68, #69)

  Background:
    Given the following "courses" exist:
      | fullname        | shortname | enablecompletion |
      | Scenario Course | SCEN      | 1                |
    And the following "users" exist:
      | username | firstname | lastname | email          |
      | teacher1 | Teacher   | One      | t1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | SCEN   | editingteacher |
    And the following "activities" exist:
      | activity | course | name       | grade | gradepass | completion | completionusegrade | completionpassgrade |
      | assign   | SCEN   | Graded Task | 100   | 50        | 2          | 1                  | 1                   |
    And the following "activities" exist:
      | activity | course | name      | completion |
      | page     | SCEN   | Read Page | 1          |
    And I log in as "teacher1"

  @javascript
  Scenario: Selecting and clearing "passed" changes the grade visibly and never re-checks silently
    Given I am on the checks page for course "SCEN" tab "simulation"
    When I click the simulated "passed" of "Graded Task"
    Then the simulated grade of "Graded Task" should be "50"
    And I should see "The grade was set to the pass grade."
    When I set the simulated grade of "Graded Task" to "80"
    And I click the simulated "passed" of "Graded Task"
    Then the simulated "passed" of "Graded Task" should be unchecked
    And the simulated grade of "Graded Task" should be ""
    And I should see "The passing grade was removed."
    When I press "Run simulation"
    Then the simulation scenario should be addressed by a token in the URL
    And the simulated "passed" of "Graded Task" should be unchecked
    And the simulated "completed" of "Graded Task" should be unchecked
    And the simulated grade of "Graded Task" should be ""
    And I should not see "Adjustments and notes"

  @javascript
  Scenario: Grade zero and an empty grade stay distinct across a run and a reload
    Given I am on the checks page for course "SCEN" tab "simulation"
    When I set the simulated grade of "Graded Task" to "0"
    And I click the simulated "completed" of "Read Page"
    And I press "Run simulation"
    Then the simulated grade of "Graded Task" should be "0"
    And the simulated "passed" of "Graded Task" should be unchecked
    And the simulated "completed" of "Read Page" should be checked
    When I reload the page
    Then the simulated grade of "Graded Task" should be "0"
    And the simulated "completed" of "Read Page" should be checked
    And I should see "Simulation scenario"

  @javascript
  Scenario: Completion requiring a pass selects "passed" and the threshold works at 49.9 and 50
    Given I am on the checks page for course "SCEN" tab "simulation"
    When I click the simulated "completed" of "Graded Task"
    Then the simulated "passed" of "Graded Task" should be checked
    And the simulated grade of "Graded Task" should be "50"
    When I set the simulated grade of "Graded Task" to "49,9"
    Then the simulated "passed" of "Graded Task" should be unchecked
    And the simulated "completed" of "Graded Task" should be unchecked
    And I should see "Completion was removed because it requires a passing grade."
    When I set the simulated grade of "Graded Task" to "50"
    Then the simulated "passed" of "Graded Task" should be checked
    And the simulated "completed" of "Graded Task" should be unchecked

  @javascript
  Scenario: An invalid grade blocks the run with a message instead of being sent
    Given I am on the checks page for course "SCEN" tab "simulation"
    When I set the simulated grade of "Graded Task" to "abc"
    And I press "Run simulation"
    Then I should see "Enter a number between 0 and 100"
    And I should not see "Simulation scenario"

  @javascript
  Scenario: Quick-edit controls in the next steps are proxies of the single canonical input
    Given I am on the checks page for course "SCEN" tab "simulation"
    And I press "Run simulation"
    Then the simulation page should have exactly one named input per activity field
    When I click the simulated "completed" of "Read Page" in the next steps
    Then the simulated "completed" of "Read Page" should be checked
    When I click the simulated "passed" of "Graded Task" in the next steps
    Then the simulated grade of "Graded Task" should be "50"
    And the simulated grade of "Graded Task" should be "50" in the next steps
    When I set the simulated grade of "Graded Task" to "20"
    Then the simulated "passed" of "Graded Task" should be unchecked in the next steps
    And the simulated grade of "Graded Task" should be "20" in the next steps
    When I press "Re-run simulation"
    Then the simulated "completed" of "Read Page" should be checked
    And the simulated grade of "Graded Task" should be "20"

  Scenario: Without JavaScript the canonical form works and contradictions are reported
    Given I am on the checks page for course "SCEN" tab "simulation"
    When I set the simulated grade of "Graded Task" to "80"
    And I press "Run simulation"
    Then the simulation scenario should be addressed by a token in the URL
    And the simulation page should have exactly one named input per activity field
    And I should see "Adjustments and notes"
    And I should see "\"passed\" is not selected, so the passing grade 80 was removed."
    And the simulated "passed" of "Graded Task" should be unchecked
    And the simulated grade of "Graded Task" should be ""

  Scenario: Without JavaScript a passed activity keeps its state after the run
    Given I am on the checks page for course "SCEN" tab "simulation"
    When I click the simulated "passed" of "Graded Task"
    And I set the simulated grade of "Graded Task" to "75"
    And I press "Run simulation"
    Then the simulated "passed" of "Graded Task" should be checked
    And the simulated grade of "Graded Task" should be "75"
    And I should not see "Adjustments and notes"

  Scenario: Reset removes the scenario
    Given I am on the checks page for course "SCEN" tab "simulation"
    And I click the simulated "completed" of "Read Page"
    And I press "Run simulation"
    And I should see "Simulation scenario"
    When I press "Reset scenario"
    Then I should not see "Simulation scenario"
    And the simulated "completed" of "Read Page" should be unchecked

  Scenario: An old query link is converted into a stored scenario
    When I open the legacy simulation link for course "SCEN" with grade "60" and passed for "Graded Task"
    Then the simulation scenario should be addressed by a token in the URL
    And I should see "old link (converted)"
    And the simulated "passed" of "Graded Task" should be checked
    And the simulated grade of "Graded Task" should be "60"
