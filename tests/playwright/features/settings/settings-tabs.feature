@feature:settings-tabs
Feature: Settings tabs edit their entity
  A Settings tab is the entity's own edit form. Workspace, project, group and
  team Settings save on an explicit Save through a native page round trip, never
  on blur, and land back on the same Settings screen with Drupal's ordinary
  status message. An edit left unsaved is discarded, with no warning. Each
  scenario edits a disposable workspace world of its own, so no seeded
  fixture name changes under a concurrent worker.

  Scenario Outline: <surface> Settings changes wait for Save
    Given I lead a disposable workspace world
    When I open the <surface> Settings
    And I set the name to "Edited <surface>" and leave the field
    Then the <surface> name is still stored unchanged
    And Save is visible and reachable by keyboard
    And the form Save sits at the right of the action row below its fields
    When I save the Settings
    Then the <surface> name is stored as "Edited <surface>"
    And I am on the <surface> Settings with a saved message
    And the saved confirmation is a toast that hides again
    When I set the name to "Edited <surface> twice" and save the Settings
    Then the <surface> name is stored as "Edited <surface> twice"

    Examples:
      | surface   |
      | workspace |
      | project   |
      | group     |
      | team      |

  Scenario: Settings opened by its tab save with the page's own assets
    Given I lead a disposable workspace world
    When I open the project page
    And I click the tab "Runs"
    And I click the tab "Settings"
    And I set the name to "Saved from the tab" and save the Settings
    Then the project name is stored as "Saved from the tab"
    And I am on the project Settings with a saved message
    And the page loaded its own assets without htmx transport keys
    When I click the tab "Runs"
    And I click the tab "Settings"
    And I submit the name empty past browser validation
    Then the name is reported as required
    And the page loaded its own assets without htmx transport keys

  Scenario: A renamed team shows its new name in the rail
    Given I lead a disposable workspace world
    When I open the team Settings
    And I set the name to "Renamed team" and save the Settings
    Then the rail links "Renamed team"

  Scenario: A team image chosen in Settings shows on the team page and in the rail until removed
    Given I lead a disposable workspace world
    Then the team page and its rail row show its initials
    When I open the team Settings
    And I choose the image "avatar-wide.png" in the Settings
    And I apply the crop
    And I save the Settings
    Then the team page and its rail row show its image
    When I open the team Settings
    And I remove the image in the Settings
    Then the team page and its rail row show its initials

  Scenario: A favorite project shows its image in the rail, its initials without one
    Given I lead a disposable workspace world
    And the project is my favorite
    Then the rail row of the favorite project shows its initials
    When I open the project Settings
    And I choose the image "avatar-wide.png" in the Settings
    And I apply the crop
    And I save the Settings
    Then the rail row of the favorite project shows its image

  Scenario: The workspace slug and Settings address survive a rename
    Given I lead a disposable workspace world
    When I open the workspace Settings
    And I set the name to "Renamed workspace" and save the Settings
    Then the workspace slug is unchanged
    And I am on the workspace Settings with a saved message

  Scenario: Workspace Settings explain that run-log storage is unavailable
    Given I lead a disposable workspace world
    When I open the workspace Settings
    Then run-log storage is shown as unavailable without a checkbox
    When I set the name to "No run logs here" and save the Settings
    Then the workspace run-log opt-in is stored as off

  Scenario: Invalid Settings can be corrected
    Given I lead a disposable workspace world
    When I open the project Settings
    And I submit the name empty past browser validation
    Then the name is reported as required
    And the project name is still stored unchanged
    When I set the name to "Corrected project" and save the Settings
    Then the project name is stored as "Corrected project"

  Scenario: Leaving without Save discards the edit
    Given I lead a disposable workspace world
    When I open the project Settings
    And I set the name to "Never saved" and leave the field
    And I reload the page
    Then the name field shows the stored project name

  Scenario: A Settings submission with a forged form token writes nothing
    Given I lead a disposable workspace world
    When I open the project Settings
    And I set the name to "Forged" and submit with a tampered form token
    Then the project name is still stored unchanged

  Scenario: An outsider cannot open the Settings
    Given I lead a disposable workspace world
    When a stranger requests the project Settings
    Then the stranger is denied

  Scenario: A workspace admin creates, replaces and revokes the VPN sign-in client
    Given I lead a disposable workspace world
    When I open the workspace Settings
    Then no VPN sign-in client is offered
    When I set "VPN login server" to "https://vpn.example.test" on the Settings
    And I save the Settings
    And I press "Create sign-in client" in the VPN sign-in client dialog
    Then the VPN client ID and a new secret are shown
    When I close the VPN sign-in client dialog
    And I press "Replace secret" in the VPN sign-in client dialog
    Then the VPN client ID and a new secret are shown
    When I close the VPN sign-in client dialog
    And I press "Revoke" in the VPN sign-in client dialog
    Then a toast confirms "VPN sign-in client revoked."
    And the VPN sign-in client dialog offers "Create sign-in client"

  Scenario Outline: Admins of two workspaces agree on one private network and the <side> ends it
    Given I lead a disposable workspace world
    And my workspace has a service account
    And "fixture-vpn-guest" leads another workspace
    When I open the workspace Settings
    And I set "VPN login server" to "https://vpn.example.test" on the Settings
    And I save the Settings
    And I create an invitation code for the other workspace
    Given I am signed in as "fixture-vpn-guest"
    When I open the other workspace Settings
    And I enter the invitation code
    Then the dialog asks to attach to the network of my workspace
    When I confirm the network
    Then the VPN login server is locked to "https://vpn.example.test"
    And no VPN sign-in client is offered
    Given I am signed in as my workspace's admin
    When I open the workspace Settings
    Then the shared network lists the other workspace
    Given I am signed in as <admin>
    When I open <settings> Settings
    And I <detach>
    Then a toast confirms that the other workspace is detached
    Given I am signed in as "fixture-vpn-guest"
    When I open the other workspace Settings
    Then the VPN login server is empty and editable
    Given I am signed in as my workspace's admin
    When I open the workspace Settings
    Then the shared network lists no workspace

    Examples:
      | side            | admin                | settings            | detach                     |
      | attached admin  | "fixture-vpn-guest"  | the other workspace | detach from the network    |
      | network's admin | my workspace's admin | the workspace       | detach the other workspace |

  Scenario Outline: <account> gets <status> for the VPN pages of Northside Bakery
    Given I am signed in as "<account>"
    When I request the VPN sign-in client page of "bakers"
    Then the VPN sign-in client page answers <status>
    When I request the shared network page of "bakers"
    Then the shared network page answers <status>

    Examples:
      | account           | status |
      | north-lead        | 200    |
      | north-contributor | 403    |
      | south-lead        | 403    |
      | no-bakery         | 403    |
