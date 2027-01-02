@feature:machine-remove @machine-remove
Feature: Owners and workspace admins remove machines they no longer use
  The owner of a machine deletes it, with its runners, while none of them
  ever ran or holds a ticket; a machine with history is disabled instead.
  Delete is refused while a runner is online, Disable is not. Nobody else may
  do either, but a workspace admin disables and enables a service account's
  machines and runners.

  Scenario: The owner deletes an idle machine once its runner is offline
    Given "north-contributor" owns a throwaway machine "retire idle" with an online runner
    And I am logged in as the account "north-contributor"
    When I open "delete" of the throwaway machine "retire idle"
    Then the confirmation names the runner of "retire idle" as in use
    When the runner of the throwaway machine "retire idle" goes offline
    And I open "delete" of the throwaway machine "retire idle"
    Then the confirmation names the runner of "retire idle"
    When I confirm with "Delete"
    Then the Machines listing does not show the throwaway machine "retire idle"

  Scenario: The owner disables a machine whose runner holds a ticket
    Given "north-contributor" owns a throwaway machine "retire used" with an offline runner that holds a ticket
    And I am logged in as the account "north-contributor"
    When I open "delete" of the throwaway machine "retire used"
    Then the confirmation refuses the delete and offers "Disable machine"
    When I follow "Disable machine" in the confirmation
    Then the confirmation names the runner of "retire used"
    When I confirm with "Disable machine"
    Then the Machines listing marks the throwaway machine "retire used" as "Disabled"

  Scenario: A workspace admin disables and enables a service account's machine that is in use
    Given "fixture-automation" owns a throwaway machine "retire bot" with an online runner
    And I am logged in as the account "north-lead"
    When I open "delete" of the throwaway machine "retire bot"
    Then the address answers 403
    When I open "settings" of the throwaway machine "retire bot"
    And I open "Disable machine"
    Then a dialog asks "Work already in flight is not cancelled"
    When I choose "Disable machine" in the dialog
    Then the "Identity" card shows "Availability" as "Disabled"
    And the throwaway machine "retire bot" marks its runner as "Machine disabled"
    When I open "Enable machine"
    Then a dialog asks "Each runner returns to its own state"
    When I choose "Enable machine" in the dialog
    Then the throwaway machine "retire bot" marks its runner as "Online" alone

  Scenario: A workspace admin disables and enables a service account's runner
    Given "fixture-automation" owns a throwaway machine "retire runner" with an online runner
    And I am logged in as the account "north-lead"
    When I open the page of the throwaway machine "retire runner"
    And I open "Disable runner"
    And I close the dialog with its close button
    Then the address is the page of the throwaway machine "retire runner"
    When I open "Disable runner"
    And I press Escape in the dialog
    Then the address is the page of the throwaway machine "retire runner"
    When I open "Disable runner"
    And I choose "Keep enabled" in the dialog
    Then the address is the page of the throwaway machine "retire runner"
    When I open "Disable runner"
    And I choose "Disable runner" in the dialog
    Then the page says "is disabled."
    And the address is the page of the throwaway machine "retire runner"
    And the throwaway machine "retire runner" marks its runner as "Disabled"
    When I open "Enable runner"
    And I choose "Enable runner" in the dialog
    Then the throwaway machine "retire runner" marks its runner as "Online" alone

  Scenario Outline: <account> may not disable a service account's machine
    Given "fixture-automation" owns a throwaway machine "retire refused" with an online runner
    And I am logged in as the account "<account>"
    When I open "disable" of the throwaway machine "retire refused"
    Then the address answers 403

    Examples:
      | account           |
      | north-contributor |
      | north-guest       |
      | south-lead        |

  Scenario Outline: Another account may neither delete nor disable the machine
    Given "north-contributor" owns a throwaway machine "retire foreign" with an offline runner
    And I am logged in as the account "<account>"
    When I open "<operation>" of the throwaway machine "retire foreign"
    Then the address answers 403

    Examples:
      | account     | operation |
      | north-lead  | delete    |
      | north-lead  | disable   |
      | north-guest | delete    |
      | north-guest | disable   |

  Scenario Outline: An anonymous visitor is sent to sign in instead of removing the machine
    Given "north-contributor" owns a throwaway machine "retire anonymous" with an offline runner
    And I am logged in as "Anonymous"
    When I open "<operation>" of the throwaway machine "retire anonymous"
    Then the address redirects to sign-in

    Examples:
      | operation |
      | delete    |
      | disable   |
