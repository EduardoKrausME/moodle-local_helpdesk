@local @local_helpdesk @javascript
Feature: Use Helpdesk productivity tools
  In order to avoid repetitive support work
  As an authorised staff member
  I can save a reply template and confirm an individual batch operation

  Scenario: Create a response template and confirm a batch priority change
    Given I log in as "admin"
    When I visit "/local/helpdesk/canned.php"
    And I follow "New canned response"
    And I set the field "Response name" to "First reply"
    And I set the field "Response text" to "We will review this request."
    And I press "Save changes"
    Then I should see "First reply"
    When I visit "/local/helpdesk/categories.php?actionform=add"
    And I set the field "Category Name" to "Productivity support"
    And I press "Create Category"
    And I visit "/local/helpdesk/index.php?action=add"
    And I set the field "Subject" to "Productivity example"
    And I set the field "Category" to "Productivity support"
    And I set the field "Detailed Ticket Description" to "Original request"
    And I set the field "Priority" to "Medium"
    And I press "Create Ticket"
    And I visit "/local/helpdesk/index.php"
    And I set the field "Select current page" to "1"
    And I press "Bulk actions"
    And I set the field "bulk-operation" to "Change priority"
    And I set the field "bulk-priority" to "High"
    And I press "Review batch"
    Then I should see "Ready for confirmation"
    When I press "Confirm batch"
    Then I should see "Changed successfully"
    When I follow "Back to ticket central"
    And I follow "Productivity example"
    And I click on "#helpdesk-canned-picker summary" "css_element"
    And I set the field "cannedid" to "First reply"
    And I press "Load into new draft"
    Then the field "Message" matches value "We will review this request."
