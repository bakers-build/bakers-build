@feature:machines-overview
Feature: User Machines listing and View
  Opening the person mark swaps the rail to Account, Conductors and
  Machines. Machines is this account's machines. Opening a row shows
  View at `/user/{user}/machine/{id}`: the Tickets that hold its places and
  the Activities of its conductors' runs beside one read-only Identity card. The owner's Settings tab edits
  name, max parallel, assignment, the private-network opt-in and the SSH user;
  a service account's machine offers a workspace admin the SSH user and Disable alone. The
  old edit address leads to the View. Navigation
  runs inside the content island, so a navigating
  scenario clicks twice.

  @shell
  Scenario: The user Machines listing renders inside the application shell
    Given I am signed in as a member of the "bakers" workspace
    When I visit my user area
    And I click the rail entry "Machines"
    Then the application shell is present
    And the shell rail is present
    And the rail marks "Machines" as current
    And the page heading is "Machines"
    And the user Machines listing is visible
    And the user Machines listing shows "e2e default host"

  Scenario: Title search narrows the user Machines listing
    Given I am signed in as a member of the "bakers" workspace
    When I visit my machines listing
    And I search the user machines listing for "default"
    Then the user Machines listing shows "e2e default host"
    And the user Machines listing does not show "e2e full-capacity host"
    When I search the user machines listing for "no-such-listing-title"
    Then the user Machines listing is empty
    When I search the user machines listing for ""
    Then the user Machines listing shows "e2e default host"

  Scenario: A lead opens a machine View from the listing
    Given I am signed in as a member of the "bakers" workspace
    When I visit my machines listing
    And I click the machine "e2e default host" in the listing
    Then the address is the detail of the machine "e2e default host"
    And the page heading is "e2e default host"
    And the machine Overview shows its host key, max parallel and current load
    And the tab "Settings" is offered

  Scenario: A lead sees which tickets hold the places of a full machine
    Given I am signed in as a member of the "bakers" workspace
    When I visit the machine "e2e full-capacity host"
    Then the machine has "3 of 3 places taken"
    And the machine lists the ticket "Review comment-event rendering for typed comments" in "review"
    And the machine lists the ticket "Comment feed region in ticket_detail" in "working"
    And the machine counts "1 more ticket you may not see"
    And the page does not name the ticket "API other contract"

  Scenario: The owner reads the machine on its View, edits it on Settings, and the old edit address leads to View
    Given I am signed in as a member of the "bakers" workspace
    When I visit the machine "e2e default host"
    Then the "Identity" card offers no Save and no inputs
    And the "Identity" card shows "Max parallel" as "1"
    When I click the tab "Settings"
    Then the Settings offer "Name"
    And the Settings offer "Max parallel"
    And the Settings offer "Assignment"
    When I visit the former edit address of the machine "e2e default host"
    Then the address is the detail of the machine "e2e default host"
    And the page heading is "e2e default host"
    And the "Identity" card offers no Save and no inputs

  @machine-network
  Scenario: The owner puts the machine into the private network and takes it out again
    Given I am logged in as the account "fixture-claim-owner"
    When I visit the machine "forbid-assignment-host"
    And I click the tab "Settings"
    Then the Settings show "Private network" unticked
    When I tick "Private network" on the Settings
    And I save the Settings
    And I visit the machine "forbid-assignment-host"
    And I click the tab "Settings"
    Then the Settings show "Private network" ticked
    When I untick "Private network" on the Settings
    And I save the Settings
    And I visit the machine "forbid-assignment-host"
    And I click the tab "Settings"
    Then the Settings show "Private network" unticked

  @machine-ssh-user
  Scenario: The owner sets the SSH user of their machine
    Given I am logged in as the account "fixture-claim-owner"
    When I visit the machine "forbid-assignment-host"
    And I click the tab "Settings"
    Then the Settings show "SSH user" as "bakers"
    When I set "SSH user" to "claimer" on the Settings
    And I save the Settings
    And I visit the machine "forbid-assignment-host"
    And I click the tab "Settings"
    Then the Settings show "SSH user" as "claimer"
    When I set "SSH user" to "root" on the Settings
    And I save the Settings
    Then the page says "The SSH user is a plain local user name other than root"

  @machine-ssh-user
  Scenario: A workspace admin sets only the SSH user of a service account's machine
    Given I am logged in as the account "north-lead"
    When I visit the machine "north-bot-runner"
    And I click the tab "Settings"
    Then the Settings show "SSH user" as "bakers"
    And the Settings say "Every developer of the service account's teams signs in as this user and gets its rights, including access to the runners' tokens."
    And the Settings do not offer "Name"
    And the Settings do not offer "Max parallel"
    And the Settings do not offer "Assignment"
    And the Settings do not offer "Private network"
    And the Settings do not offer the action "Delete machine"
    And the Settings offer the action "Disable machine"
    When I set "SSH user" to "coder" on the Settings
    And I save the Settings
    And I visit the machine "north-bot-runner"
    And I click the tab "Settings"
    Then the Settings show "SSH user" as "coder"

  @machine-ssh-user
  Scenario: A workspace admin PATCHes only the SSH user of a service account's machine
    Given the API client is "north-lead"
    When the API client sends "PATCH" to "/jsonapi/bb_machine/bb_machine/b0770000-0000-4000-8000-000000000001":
      """
      {"data":{"type":"bb_machine--bb_machine","id":"b0770000-0000-4000-8000-000000000001","attributes":{"ssh_user":"root"}}}
      """
    Then the API response status is 422
    When the API client sends "PATCH" to "/jsonapi/bb_machine/bb_machine/b0770000-0000-4000-8000-000000000001":
      """
      {"data":{"type":"bb_machine--bb_machine","id":"b0770000-0000-4000-8000-000000000001","attributes":{"name":"admin must not write"}}}
      """
    Then the API response status is 403
    When the API client sends "PATCH" to "/jsonapi/bb_machine/bb_machine/b0770000-0000-4000-8000-000000000001":
      """
      {"data":{"type":"bb_machine--bb_machine","id":"b0770000-0000-4000-8000-000000000001","attributes":{"active":false}}}
      """
    Then the API response status is 403
    When the API client sends "PATCH" to "/jsonapi/bb_machine/bb_machine/b0770000-0000-4000-8000-000000000001":
      """
      {"data":{"type":"bb_machine--bb_machine","id":"b0770000-0000-4000-8000-000000000001","attributes":{"ssh_user":"coder"}}}
      """
    Then the API response status is 200
    And the API document contains:
      """
      {"data":{"attributes":{"ssh_user":"coder","name":"north-bot-runner"}}}
      """

  @machine-ssh-user
  Scenario Outline: <account> cannot PATCH the SSH user of a service account's machine
    Given the API client is "<account>"
    When the API client sends "PATCH" to "/jsonapi/bb_machine/bb_machine/b0770000-0000-4000-8000-000000000001":
      """
      {"data":{"type":"bb_machine--bb_machine","id":"b0770000-0000-4000-8000-000000000001","attributes":{"ssh_user":"intruder"}}}
      """
    Then the API response status is 403

    Examples:
      | account           |
      | north-contributor |
      | south-lead        |
      | site-admin        |

  Scenario: A machine lists the claims of its conductors' runs
    Given I am signed in as a member of the "bakers" workspace
    When I visit the machine "e2e default host"
    Then the Activities list "Started work in Plan" for "BB-142 Add designbook entity view-mode for bb_ticket"

  Scenario: The owner sees its conductors and opens Restart runs behind a confirmation
    Given I am signed in as a member of the "bakers" workspace
    When I visit the machine "e2e default host"
    Then the machine Overview lists the conductor "srv01-bakers" with "Restart runs"
    And the machine Overview lists the conductor "srv01-bakers" in the project "bakers.build Platform"
    When I open "Restart runs" on the machine
    Then a dialog asks "e2e default host"
    When I choose "Cancel" in the dialog
    Then the machine Overview lists the conductor "srv01-bakers" with "Restart runs"
    When I open "Restart runs" on the conductor "srv01-bakers"
    Then a dialog asks "srv01-bakers"
    When I press Escape in the Restart runs dialog
    Then the machine Overview lists the conductor "srv01-bakers" with "Restart runs"

  Scenario Outline: Restart runs is the owner's alone
    Given I am logged in as the account "<account>"
    When I request Restart runs on the machine "e2e default host"
    Then the Restart runs address answers 404

    Examples:
      | account           |
      | north-contributor |
      | north-guest       |

  @machine-connection
  Scenario: A lead sees and selects the connection address saved at start
    Given I am signed in as a member of the "bakers" workspace
    When I register a disposable connection machine with "ssh://christian@100.64.0.10:22"
    And I open my disposable connection machine from the listing
    Then the "Identity" card lets me select the link "ssh://christian@100.64.0.10:22" for "Connection URL"
    And my connection machine API exposes "ssh://christian@100.64.0.10:22"
    When my connection machine sends a heartbeat without an address
    Then the "Identity" card lets me select the link "ssh://christian@100.64.0.10:22" for "Connection URL"
    When I register a disposable connection machine with "https://example.com/connect"
    Then the "Identity" card lets me select the link "https://example.com/connect" for "Connection URL"
    When I register a disposable connection machine with "null"
    Then the "Identity" card shows "Connection URL" as "—"
    And my connection machine API exposes "null"

  @machine-connection
  Scenario Outline: A new machine of <owner> starts with the SSH user its runner works as
    Given I am logged in as the account "north-lead"
    When "<owner>" registers a disposable connection machine as the local user "coder"
    And I open the Settings of my disposable connection machine
    Then the Settings show "SSH user" as "coder"
    Given I am logged in as the account "south-lead"
    Then the Settings of my disposable connection machine are denied

    Examples:
      | owner              |
      | north-lead         |
      | fixture-automation |

  @machine-connection
  Scenario: Who sees a machine copies its SSH command, and nobody else gets it
    Given I am logged in as the account "north-lead"
    When I register a disposable connection machine with "ssh://christian@100.64.0.10:22"
    And I open my disposable connection machine from the listing
    And clipboard writes succeed
    And I press the copy button "Copy the SSH command"
    Then the clipboard holds "ssh christian@100.64.0.10"
    When I register a disposable connection machine with "ssh://coder@100.64.0.10:2222"
    And clipboard writes succeed
    And I press the copy button "Copy the SSH command"
    Then the clipboard holds "ssh -p 2222 coder@100.64.0.10"
    When I register a disposable connection machine with "https://example.com/connect"
    Then the "Identity" card lets me select the link "https://example.com/connect" for "Connection URL"
    And there is no copy button "Copy the SSH command"
    When I register a disposable connection machine with "null"
    Then the "Identity" card shows "Connection URL" as "—"
    And there is no copy button "Copy the SSH command"
    When I register a disposable connection machine with "ssh://christian@100.64.0.10:22"
    Given I am logged in as the account "north-contributor"
    Then my connection machine is denied to me
    Given I am logged in as the account "south-lead"
    Then my connection machine is denied to me

  @machine-connection
  Scenario: The machine offers a command for each way in, the direct one first
    Given I am logged in as the account "north-lead"
    When I register a disposable connection machine with "ssh://christian@100.64.0.10:22"
    And I open my disposable connection machine from the listing
    And my connection machine joins the private network
    Then the machine offers the SSH commands:
      | ssh christian@100.64.0.10 |
      | ssh bakers@<host>         |
    And the page says "Only in the private network. Run bakers tailscale up once on your computer."
    When I register a disposable connection machine with "null"
    And my connection machine joins the private network
    Then the machine offers the SSH commands:
      | ssh bakers@<host> |
    When my connection machine leaves the private network
    Then no SSH command shows
    And the "Identity" card shows "Connection URL" as "—"

  Scenario: A lead finds the team's shared machine and copies its SSH command
    Given I am logged in as the account "north-lead"
    When I visit the team "Automation Crew"
    And I click the tab "Machines"
    Then the address ends with "/machines"
    And the tab "Machines" is current
    And the page shows "north-bot-runner"
    When clipboard writes succeed
    And I press the copy button "Copy the private network SSH command"
    Then the clipboard holds "ssh bakers@bb-north-bot-runner"
    And the page says "Only in the private network. Run bakers tailscale up once on your computer."
    And the address ends with "/machines"
    When I click the machine "north-bot-runner" in the listing
    Then the address is the detail of the machine "north-bot-runner"
    And the tab "Settings" is offered

  Scenario: Who sees the team but none of its machines gets one fixed text
    Given I am logged in as the account "north-contributor"
    When I visit the team "Automation Crew" tab "Machines"
    Then the page shows "This team has no machines that you can see."
    And the page does not show the machine "north-bot-runner"

  Scenario: A guest gets no Machines tab on a team
    Given I am logged in as the account "north-guest"
    When I visit the team "Automation Crew"
    Then the tab "Overview" is current
    And there is no tab "Machines"
    And the team "Automation Crew" tab "Machines" answers 403

  Scenario: Another workspace's lead is denied the team's machines
    Given I am logged in as the account "south-lead"
    Then the team "Automation Crew" tab "Machines" answers 403
