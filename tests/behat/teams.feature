@local @local_helpdesk
Feature: Manage Helpdesk teams
  In order to organise support users
  As an administrator
  I can create teams within a department without granting ticket permissions

  Scenario: Create a team and deactivate it
    Given I log in as "admin"
    When I visit "/local/helpdesk/departments.php"
    And I follow "New department"
    And I set the field "Department name" to "Support for teams"
    And I set the field "Sort order" to "5"
    And I press "Save changes"
    And I visit "/local/helpdesk/teams.php"
    And I follow "New team"
    And I set the field "Department" to "Support for teams"
    And I set the field "Team name" to "First level"
    And I set the field "Sort order" to "1"
    And I press "Save changes"
    Then I should see "First level"
    When I visit "/local/helpdesk/teams.php"
    And I follow "Deactivate First level"
    And I press "Deactivate"
    Then I should see "Inactive" in the "First level" "table_row"
