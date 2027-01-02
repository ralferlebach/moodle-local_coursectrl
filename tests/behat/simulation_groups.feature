@local @local_coursectrl @local_coursectrl_simulationgroups
Feature: Groupings in the simulation follow from the selected groups
  As a teacher
  I want to choose groups only
  So that the simulated learner can never be in a grouping without a group (issues #63, #66)

  Background:
    Given the following "courses" exist:
      | fullname     | shortname | enablecompletion |
      | Group Course | GRPS      | 1                |
    And the following "users" exist:
      | username | firstname | lastname | email          |
      | teacher1 | Teacher   | One      | t1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | GRPS   | editingteacher |
    And the following "groups" exist:
      | name | course | idnumber |
      | G1   | GRPS   | G1       |
      | G2   | GRPS   | G2       |
      | G3   | GRPS   | G3       |
    And the following "groupings" exist:
      | name      | course | idnumber |
      | Grouping A | GRPS  | GA       |
      | Grouping B | GRPS  | GB       |
    And the following "grouping groups" exist:
      | grouping | group |
      | GA       | G1    |
      | GB       | G1    |
      | GA       | G2    |
    And the following "activities" exist:
      | activity | course | name          | completion |
      | page     | GRPS   | For grouping  | 1          |
      | page     | GRPS   | For any group | 1          |
      | page     | GRPS   | Unresolved    | 1          |
    And the activity "For grouping" in course "GRPS" is restricted to grouping "Grouping B"
    And the activity "For any group" in course "GRPS" is restricted to any group
    And the activity "Unresolved" in course "GRPS" is restricted to its own grouping
    And I log in as "teacher1"
    And I am on the checks page for course "GRPS" tab "simulation"

  @javascript
  Scenario: Selecting a group shows its groupings at once and the run and a reload keep them
    Given "Grouping A" "text" in the "[data-region='local_coursectrl-simgroupings']" "css_element" should not be visible
    When I click on "Select groups …" "text"
    And I click on "G1" "checkbox"
    Then "Grouping A" "text" in the "[data-region='local_coursectrl-simgroupings']" "css_element" should be visible
    And "Grouping B" "text" in the "[data-region='local_coursectrl-simgroupings']" "css_element" should be visible
    When I click on "G1" "checkbox"
    And I click on "G2" "checkbox"
    Then "Grouping A" "text" in the "[data-region='local_coursectrl-simgroupings']" "css_element" should be visible
    And "Grouping B" "text" in the "[data-region='local_coursectrl-simgroupings']" "css_element" should not be visible
    When I click on "G1" "checkbox"
    And I press "Run simulation"
    Then "Grouping B" "text" in the "[data-region='local_coursectrl-simgroupings']" "css_element" should be visible
    And the simulated access of "For grouping" should be "pass"
    And the simulated access of "For any group" should be "pass"
    And the simulated access of "Unresolved" should be "unknown"
    When I reload the page
    Then the simulated access of "For grouping" should be "pass"

  Scenario: Without a group nothing that needs a group or grouping is accessible
    When I press "Run simulation"
    Then the simulated access of "For grouping" should be "fail"
    And the simulated access of "For any group" should be "fail"
    And the simulated access of "Unresolved" should be "unknown"
