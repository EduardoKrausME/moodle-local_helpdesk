@local @local_helpdesk
Feature: Explicit Helpdesk staff authorisation
  In order to manage support staff safely
  As a site administrator
  I can explicitly grant and revoke scoped support

  Scenario: Enable and revoke scoped support for a user
    Given the following "users" exist:
      | username | firstname | lastname | email |
      | agent1 | Support | Agent | agent1@example.com |
    And I log in as "admin"
    When I visit "/local/helpdesk/agents.php"
    And I set the field "Search users by name or username" to "agent1"
    And I press "Search"
    And I follow "Edit Support Agent"
    Then I should see "Scoped support capability"
    When I set the field "I confirm this role change." to "1"
    And I press "Enable scoped support"
    Then I should see "Remove plugin-managed scoped role"
    When I set the field "I confirm this role change." to "1"
    And I press "Remove plugin-managed scoped role"
    Then I should see "Enable scoped support"
