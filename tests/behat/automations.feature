@local @local_helpdesk
Feature: Configure opt-in Helpdesk automations
  In order to reduce repetitive ticket handling
  As an authorised administrator
  I can configure structured automation rules without enabling them by default

  Scenario: Create and explicitly enable an automation rule
    Given I log in as "admin"
    When I visit "/local/helpdesk/categories.php?actionform=add"
    And I set the field "Category Name" to "Automation support"
    And I press "Create Category"
    And I visit "/local/helpdesk/automations.php"
    Then I should see "Enable automations"
    When I follow "New rule"
    And I set the field "Rule name" to "Raise priority"
    And I set the field "Trigger event" to "Ticket created"
    And I set the field "Action" to "Change priority"
    And I set the field "Action value" to "high"
    And I press "Save changes"
    Then I should see "Raise priority"
    And I should see "Disabled rule"
    When I follow "Edit Raise priority"
    And I set the field "Enabled rule" to "1"
    And I press "Save changes"
    Then I should see "Enabled rule"
    When I press "Enable automations"
    Then I should see "Disable all automations"
    When I press "Disable all automations"
    Then I should see "Enable automations"
