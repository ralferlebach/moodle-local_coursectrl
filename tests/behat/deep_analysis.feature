@local @local_coursectrl @local_coursectrl_deepanalysis
Feature: Deep analysis explains blockages with evidence and actions
  As a teacher
  I want to know why an activity can never be opened and what I can change
  So that I can fix the course design (issue #71)

  Background:
    Given the following "courses" exist:
      | fullname    | shortname | enablecompletion |
      | Deep Course | DEEP      | 1                |
    And the following "users" exist:
      | username | firstname | lastname | email          |
      | teacher1 | Teacher   | One      | t1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | DEEP   | editingteacher |
    And the following "activities" exist:
      | activity | course | name      | completion |
      | page     | DEEP   | Untracked | 0          |
      | page     | DEEP   | Blocked   | 1          |
      | page     | DEEP   | Follow-up | 1          |
    And the activity "Blocked" in course "DEEP" requires completion of "Untracked"
    And the activity "Follow-up" in course "DEEP" requires completion of "Blocked"
    And I log in as "teacher1"

  @javascript
  Scenario: The report shows status, cause, the five questions and actions by kind
    When I run the risk assessment for course "DEEP"
    Then I should see "critical" in the "[data-region='local_coursectrl-riskoverview']" "css_element"
    And I should see "confirmed" in the "[data-region='local_coursectrl-riskstatus']" "css_element"
    And I should see "Impossible prerequisite"
    And I should see "It requires the completion of \"Untracked\", which has no completion tracking."
    And I should see "Settings: Edit the access restrictions"
    And I should see "Analysed: 1 group profile(s)"
    And I should not see "Score"
    When I click on "Evidence: five questions and blocking conditions" "text"
    Then I should see "Will it become accessible?"
    And I should see "Follow-up" in the "[data-region='local_coursectrl-riskevidence']" "css_element"

  @javascript
  Scenario: Filters narrow the list by status and course goal
    When I run the risk assessment for course "DEEP"
    And I set the field "Status" to "confirmed"
    Then "[data-region='local_coursectrl-riskrow'][data-case='impossible_prerequisite']" "css_element" should be visible
    When I set the field "Affects course completion" to "1"
    Then "[data-region='local_coursectrl-riskrow'][data-case='impossible_prerequisite']" "css_element" should not be visible
    When I set the field "Affects course completion" to "0"
    Then "[data-region='local_coursectrl-riskrow'][data-case='impossible_prerequisite']" "css_element" should be visible

  Scenario: The simulation link opens the witness scenario of the finding
    When I run the risk assessment for course "DEEP"
    And I click on "Open in Simulation" "link" in the "[data-region='local_coursectrl-riskrow'][data-case='impossible_prerequisite']" "css_element"
    Then the simulation scenario should be addressed by a token in the URL
    And I should see "deep analysis finding"
