@local @local_helpdesk @javascript
Feature: Rate a resolved Helpdesk ticket
  In order to give voluntary feedback
  As a requester
  I can submit one satisfaction rating per offered cycle

  Scenario: Submit an evaluation after resolving my ticket
    Given the following config values are set as admin:
      | satisfactionenabled | 1 | local_helpdesk |
    And I log in as "admin"
    When I visit "/local/helpdesk/categories.php?actionform=add"
    And I set the field "Category Name" to "Survey support"
    And I press "Create Category"
    And I visit "/local/helpdesk/index.php?action=add"
    And I set the field "Subject" to "Survey example"
    And I set the field "Category" to "Survey support"
    And I set the field "Detailed Ticket Description" to "A request for survey testing"
    And I set the field "Priority" to "Medium"
    And I press "Create Ticket"
    And I click on "Survey example" "text"
    And I follow "Ticket workflow"
    And I set the field "workflow-status" to "Resolved"
    And I press "Change status"
    And I visit "/local/helpdesk/index.php"
    And I click on "Survey example" "text"
    Then I should see "How was your support experience?"
    When I click on "#satisfaction-rating-5" "css_element"
    And I set the field "Comment (optional)" to "Helpful support"
    And I press "Submit rating"
    Then I should see "Thank you for your rating."
    And I should see "Helpful support"
    And I should not see "Submit rating"
