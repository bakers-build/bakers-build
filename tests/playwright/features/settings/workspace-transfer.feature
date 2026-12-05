@functional @feature:workspace-transfer
Feature: Transferring a workspace from its Settings
  The owner of a workspace moves everything of it into another workspace they
  own from the danger zone on Settings: pick the target, read what moves and
  what changes, then type the slug. Other leads, contributors, guests and
  outsiders see no action and get 403 on the transfer page.

  Scenario: The owner transfers a workspace into another one they own
    Given a disposable "owned workspace with a transfer target" exists
    And I am logged in as the account "fixture-workspace-owner"
    When I open the page where the disposable entity is managed
    Then the page offers the action "Transfer workspace"
    And the Transfer action opens its dialog with the target workspace
    When I open the transfer page of the disposable workspace
    Then the transfer page offers the target workspace, not the disposable one
    When I choose the target workspace and continue
    Then the delete page names "Projects: 1"
    And the delete page names "Tickets: 1"
    And the delete page names "stop working"
    When I type "not-the-slug" to confirm
    And I confirm the transfer
    Then the delete page names "The slug does not match"
    When I type the slug of the disposable workspace to confirm
    And I confirm the transfer
    Then the delete page names "can now be deleted"
    And the ticket of the disposable workspace opens under the target workspace

  Scenario Outline: <account>, not the owner, gets no Transfer workspace
    Given I am logged in as the account "<account>"
    Then the Settings page of the workspace "bakers" offers no "Transfer workspace"
    And the "transfer" page of the workspace "bakers" answers 403

    Examples:
      | account           |
      | north-lead        |
      | north-contributor |
      | north-guest       |

  Scenario: An account of no workspace gets 403 on the transfer page
    Given I am logged in as the account "no-bakery"
    Then the "transfer" page of the workspace "bakers" answers 403
