@local @local_helpdesk
Feature: Manage institutional support departments
  In order to organise support categories
  As an administrator
  I can create and deactivate departments without changing ticket permissions

  Scenario: Create and deactivate a department
    Given I log in as "admin"
    When I visit "/local/helpdesk/departments.php"
    And I follow "New department"
    And I set the field "Department name" to "Academic support"
    And I set the field "Sort order" to "5"
    And I press "Save changes"
    Then I should see "Academic support"
    When I follow "Deactivate Academic support"
    And I press "Deactivate"
    Then I should see "Inactive" in the "Academic support" "table_row"
