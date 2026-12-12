@local @local_helpdesk @javascript
Feature: Attend a ticket while retaining the central view
  In order to respond without losing my place
  As an authorised support agent
  I can read and update a ticket and return to its filtered list

  Scenario: Reply and change priority before returning to the filtered central
    Given I log in as "admin"
    When I visit "/local/helpdesk/categories.php?actionform=add"
    And I set the field "Category Name" to "Detail support"
    And I press "Create Category"
    And I visit "/local/helpdesk/index.php?action=add"
    And I set the field "Subject" to "Detail example"
    And I set the field "Category" to "Detail support"
    And I set the field "Detailed Ticket Description" to "Initial support request"
    And I set the field "Priority" to "Medium"
    And I press "Create Ticket"
    And I visit "/local/helpdesk/index.php"
    And I set the field "search" to "Detail example"
    And I press "Search"
    And I follow "Detail example"
    Then I should see "Ticket properties"
    And I should see "Initial support request"
    When I set the field "Message" to "A response from the new screen"
    And I press "Reply ticket"
    Then I should see "A response from the new screen"
    When I set the field "helpdesk-property-priority" to "High"
    And I press "Save priority"
    Then the field "helpdesk-property-priority" matches value "high"
    When I follow "Back to ticket central"
    Then the field "search" matches value "Detail example"
    And I should see "Detail example"
