@local @local_helpdesk
Feature: Configure team distribution
  In order to distribute newly created tickets
  As a team administrator
  I can explicitly change a team's distribution strategy and capacity

  Scenario: Enable round-robin and return to manual distribution
    Given I log in as "admin"
    When I visit "/local/helpdesk/departments.php"
    And I follow "New department"
    And I set the field "Department name" to "Distribution department"
    And I set the field "Sort order" to "1"
    And I press "Save changes"
    And I visit "/local/helpdesk/teams.php"
    And I follow "New team"
    And I set the field "Department" to "Distribution department"
    And I set the field "Team name" to "Distribution team"
    And I set the field "Sort order" to "1"
    And I press "Save changes"
    And I follow "Distribution"
    Then the field "Distribution strategy" matches value "manual"
    And the field "Active ticket limit per agent" matches value "0"
    When I set the field "Distribution strategy" to "Round-robin"
    And I set the field "Active ticket limit per agent" to "2"
    And I press "Save changes"
    Then the field "Distribution strategy" matches value "roundrobin"
    And the field "Active ticket limit per agent" matches value "2"
    When I set the field "Distribution strategy" to "Manual"
    And I press "Save changes"
    Then the field "Distribution strategy" matches value "manual"
