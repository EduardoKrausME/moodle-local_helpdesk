@local @local_helpdesk @javascript
Feature: Work with the authorised ticket central
  In order to find and organise my tickets
  As an authorised support agent
  I can filter, select and save my current view

  Scenario: Search and save private filters with current-page selection
    Given I log in as "admin"
    When I visit "/local/helpdesk/categories.php?actionform=add"
    And I set the field "Category Name" to "Central support"
    And I press "Create Category"
    And I visit "/local/helpdesk/index.php?action=add"
    And I set the field "Subject" to "Central example"
    And I set the field "Category" to "Central support"
    And I set the field "Detailed Ticket Description" to "Searchable test request"
    And I set the field "Priority" to "High"
    And I press "Create Ticket"
    And I visit "/local/helpdesk/index.php"
    And I set the field "search" to "Central example"
    And I set the field "find_priority" to "High"
    And I press "Search"
    Then I should see "1–1 of 1 tickets"
    And I should see "Central example"
    When I set the field "Select current page" to "1"
    Then I should see "Selected: 1"
    When I press "Clear selection"
    Then I should see "Selected: 0"
    When I click on "Personal saved views" "text"
    And I set the field "View name" to "My central filter"
    And I press "Save current filters"
    And I follow "Clear filters"
    And I click on "Personal saved views" "text"
    And I follow "My central filter"
    Then the field "search" matches value "Central example"
    And the field "find_priority" matches value "high"
    And I should see "1–1 of 1 tickets"
