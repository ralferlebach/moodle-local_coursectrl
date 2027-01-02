@local @local_coursectrl @local_coursectrl_coursecompletion
Feature: The deep analysis judges the course completion by all of its criteria
  As a teacher
  I want criteria that were not examined to be named as unknown
  So that I never read a course as completable without evidence (issue #46)

  Background:
    Given the following "courses" exist:
      | fullname          | shortname | enablecompletion |
      | Completion Course | COMP      | 1                |
    And the following "users" exist:
      | username | firstname | lastname | email          |
      | teacher1 | Teacher   | One      | t1@example.com |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | COMP   | editingteacher |
    And the following "activities" exist:
      | activity | course | name      | completion |
      | page     | COMP   | Untracked | 0          |
      | page     | COMP   | Open      | 1          |
      | page     | COMP   | Blocked   | 1          |
    And the activity "Blocked" in course "COMP" requires completion of "Untracked"
    And I log in as "teacher1"

  Scenario: A link without the session key starts no analysis
    When I follow a foreign link to the risk assessment for course "COMP"
    Then I should see "The risk assessment has not yet been run"
    And I should not see "Last assessment"
    When I run the risk assessment for course "COMP"
    Then I should see "Last assessment"

  Scenario: Every criterion is examined and can be met
    Given the course "COMP" is completed by:
      | activity | Open |
    When I run the risk assessment for course "COMP"
    Then I should not see "Whether course completion can be reached is not known"
    And I should not see "Course completion is not reachable for"

  Scenario: All criteria are needed and one activity is blocked
    Given the course "COMP" is completed by:
      | activity    | Open    |
      | activity    | Blocked |
      | aggregation | all     |
    When I run the risk assessment for course "COMP"
    Then I should see "Course completion is not reachable for"
    And I should not see "Whether course completion can be reached is not known"

  Scenario: A course grade that is possible stays unknown
    Given the course "COMP" is completed by:
      | activity | Open |
      | grade    | 60   |
    When I run the risk assessment for course "COMP"
    Then I should see "Course completion not determinable"
    And I should see "Whether course completion can be reached is not known"

  Scenario: A criterion that is not examined is never released
    Given the course "COMP" is completed by:
      | activity | Open |
      | self     | 1    |
    When I run the risk assessment for course "COMP"
    Then I should see "Course completion not determinable"
    And I should see "Whether course completion can be reached is not known"

  Scenario: Any criterion is enough, so an examined one decides
    Given the course "COMP" is completed by:
      | activity    | Open |
      | self        | 1    |
      | aggregation | any  |
    When I run the risk assessment for course "COMP"
    Then I should not see "Whether course completion can be reached is not known"
    And I should not see "Course completion is not reachable for"
