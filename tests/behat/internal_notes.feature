@local @local_helpdesk @javascript
Feature: Add a private internal note
  In order to coordinate support
  As an authorised agent
  I can create a private note without sending a public reply

  Scenario: Staff can record a note that the requester cannot see
    Given the following "users" exist:
      | username | firstname | lastname | email |
      | requester | Note | Requester | requester@example.com |
    And I log in as "admin"
    When I visit "/local/helpdesk/categories.php?actionform=add"
    And I set the field "Category Name" to "Note support"
    And I press "Create Category"
    And I log out
    And I log in as "requester"
    And I visit "/local/helpdesk/index.php?action=add"
    And I set the field "Subject" to "Private note example"
    And I set the field "Category" to "Note support"
    And I set the field "Detailed Ticket Description" to "Original request"
    And I set the field "Priority" to "Medium"
    And I press "Create Ticket"
    And I log out
    And I log in as "admin"
    And I visit "/local/helpdesk/index.php"
    And I follow "Private note example"
    And I click on ".helpdesk-internal-note summary" "css_element"
    And I set the field "Internal note" to "Staff-only discussion"
    And I press "Add internal note"
    Then I should see "Staff-only discussion"
    And I should see "Internal note saved."
    When I log out
    And I log in as "requester"
    And I visit "/local/helpdesk/index.php"
    And I follow "Private note example"
    Then I should not see "Staff-only discussion"
    And I should not see "Add internal note"
