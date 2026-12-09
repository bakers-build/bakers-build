@feature:machine-remove @machine-remove
Feature: Owners delete or disable machines they no longer use
  The owner of a machine deletes it, with its runners, while none of them
  ever ran or holds a ticket; a machine with history is disabled instead.
  Both are refused while a runner is online. Nobody else may do either.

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
