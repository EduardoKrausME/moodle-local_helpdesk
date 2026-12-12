@local @local_helpdesk @javascript
Feature: Manage ticket workflow
  In order to manage the lifecycle of a support request
  As an authorised support agent
  I can put a ticket on hold and reopen it with a reason

  Scenario: Change ticket status and reopen with a reason
    Given I log in as "admin"
    When I visit "/local/helpdesk/categories.php?actionform=add"
    And I set the field "Category Name" to "Workflow support"
    And I press "Create Category"
    And I visit "/local/helpdesk/index.php?action=add"
    And I set the field "Subject" to "Workflow example"
    And I set the field "Category" to "Workflow support"
    And I set the field "Detailed Ticket Description" to "A request for testing workflow"
    And I set the field "Priority" to "Medium"
    And I press "Create Ticket"
    And I click on "Workflow example" "text"
    And I follow "Ticket workflow"
    And I should see "Operational history"
    And I set the field "workflow-status" to "On hold"
    And I press "Change status"
    When I follow "Ticket workflow"
    Then the field "workflow-status" matches value "onhold"
    When I set the field "workflow-status" to "Closed"
    And I press "Change status"
    And I follow "Ticket workflow"
    And I set the field "Reason for reopening" to "Issue returned"
    And I press "Reopen ticket"
    When I follow "Ticket workflow"
    Then the field "workflow-status" matches value "progress"
    And I should see "Issue returned"
