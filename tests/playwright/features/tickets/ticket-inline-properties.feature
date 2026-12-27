@feature:ticket-inline-properties
Feature: Ticket properties save each pick on their own
  A pick is the write: the Details have no Save button while JavaScript runs,
  the field says "Saved" or names the error, and the page stays put. A pick on
  a field someone changed since the page loaded writes nothing and the page
  shows their value.

  Background:
    Given I am logged in as "Administrator"
    And I visit the ticket "BB-142"
    And I remember the inline properties for cleanup
    And the property block holds the property pickers

  Scenario: A conductor selection survives reload and can be cleared
    When I select inline "Runner" option "srv01-bakers"
    Then the inline "Runner" save succeeds without navigation
    And the property block holds the property pickers
    When I reload the page
    Then the inline "Runner" selection is "srv01-bakers"
    When I select inline "Runner" option "No runner"
    Then the inline "Runner" save succeeds without navigation
    When I reload the page
    Then the inline "Runner" selection is empty

  Scenario Outline: Existing properties survive reload and support clearing
    When I select inline "<property>" option "<value>"
    Then the inline "<property>" save succeeds without navigation
    When I reload the page
    Then the inline "<property>" selection includes "<value>"
    When I select inline "<property>" option "<clear>"
    Then the inline "<property>" save succeeds without navigation
    When I reload the page
    Then the inline "<property>" selection is empty

    Examples:
      | property  | value          | clear        |
      | Assignee  | north-member   | Unassigned   |
      | Priority  | High           | No priority  |
      | Labels    | bug            | No labels    |
      | Type      | Chore          | No type      |
      | Milestone | Spring release | No milestone |

  Scenario: Saving another property preserves earlier inline changes
    When I select inline "Priority" option "High"
    Then the inline "Priority" save succeeds without navigation
    When I select inline "Labels" option "bug"
    Then the inline "Labels" save succeeds without navigation
    When I reload the page
    Then the inline "Priority" selection is "High"
    And the inline "Labels" selection includes "bug"

  Scenario: Dismissing a property does not write
    Then dismissing the current priority sends no save and leaves it unchanged

  Scenario: A pick saves itself
    Then the property form shows no Save button
    When I select inline "Priority" option "High"
    Then the inline "Priority" save succeeds without navigation
    When I reload the page
    Then the inline "Priority" selection is "High"

  Scenario: A concurrent change of the same field is refused
    When another editor sets the priority of "BB-142" to "Low"
    And I select inline "Priority" option "High"
    Then the inline "Priority" says "Someone changed this meanwhile. The page shows their value."
    And the inline "Priority" selection is "Low"
    When I select inline "Priority" option "High"
    Then the inline "Priority" save succeeds without navigation
    When I reload the page
    Then the inline "Priority" selection is "High"

  Scenario: A rejected save retains the attempted selection and can be corrected
    Given the next conductor save contains an invalid reference
    When I select inline "Runner" option "srv01-bakers"
    Then the inline "Runner" shows an unsaved error with the attempted value "Unavailable selection (2147483647)"
    And the property block holds the property pickers
    And the stored conductor is unchanged
    When I correct the inline "Runner" selection
    Then the inline "Runner" save succeeds without navigation
    When I reload the page
    Then the inline "Runner" selection is "srv01-bakers"

  Scenario: A denied save clears prior success and can be picked again after a reload
    When I select inline "Priority" option "High"
    Then the inline "Priority" save succeeds without navigation
    Given browser authentication is removed without reloading
    When I save denied inline "Priority" option "Low"
    Then the inline property save is rejected with HTTP 403
    And the inline "Priority" shows an unsaved error with the attempted value "Low"
    And an authenticated reload shows stored inline "Priority" option "High"
    When I reload the page
    And I select inline "Priority" option "Low"
    Then the inline "Priority" save succeeds without navigation
    When I reload the page
    Then the inline "Priority" selection is "Low"

  Scenario: Inline writes enforce the field boundary and reference constraints
    Then invalid inline property requests are rejected without changing the ticket

  Scenario: Inline writes require update access and a session CSRF token
    Then the inline save refuses missing CSRF tokens and users without update access

  Scenario: Explicit Save is reusable on an ordinary non-ticket form
    Then an ordinary form saves only on Save through HTMX after each replacement

  Scenario: Label choices and their selection markers fit the viewport
    Then the inline Labels menu fits the viewport at desktop and mobile sizes

  Scenario: Multiple labels survive reload and removing one preserves the others
    When I select inline "Labels" option "No labels"
    Then the inline "Labels" save succeeds without navigation
    When I select inline "Labels" option "ui"
    Then the inline "Labels" save succeeds without navigation
    When I select inline "Labels" option "bug"
    Then the inline "Labels" save succeeds without navigation
    When I reload the page
    Then the selected inline labels are "ui, bug"
    When I select inline "Labels" option "ui"
    Then the inline "Labels" save succeeds without navigation
    When I reload the page
    Then the selected inline labels are "bug"

  Scenario: Two labels are picked in one opening of the panel
    When I select inline "Labels" option "No labels"
    And I select inline "Labels" options "ui, bug" in one opening
    Then the inline "Labels" save succeeds without navigation
    When I reload the page
    Then the selected inline labels are "ui, bug"

  Scenario: A stale form preserves another editor's property change
    Then separate stale property submissions preserve both editors changes

  Scenario: A second pick after the replacement persists without repeating an in-flight save
    Then a second pick after the replacement persists and an in-flight save is not repeated

  Scenario: A cached property form cannot be replayed to another ticket
    Then a saved property form refuses a different ticket route

  Scenario: The estimate is typed in hours, saved on its own and cleared
    When I type the inline estimate "6:30"
    Then the inline estimate save succeeds without navigation
    When I reload the page
    Then the inline estimate is "6:30"
    When I type the inline estimate ""
    Then the inline estimate save succeeds without navigation
    When I reload the page
    Then the inline estimate is ""

  Scenario: An estimate that is no duration is refused and kept for correction
    When I type the inline estimate "6:30"
    Then the inline estimate save succeeds without navigation
    When I type the inline estimate "abc"
    Then the inline estimate says "Enter whole hours or hours:minutes, for example 8, 0:30 or 1:15."
    And the inline estimate is "abc"
    When I reload the page
    Then the inline estimate is "6:30"

  Scenario: A reader without edit rights sees the estimate but cannot change it
    Given another editor sets the estimate of "BB-142" to 23400 seconds
    And I am logged in as the account "north-guest"
    When I visit the ticket "BB-142"
    Then the Properties show the estimate "6 h 30 min" without an input

  Scenario: A reader without edit rights sees no picker
    Given I am logged in as the account "north-guest"
    When I visit the ticket "BB-142"
    Then the Properties offer no picker

  # The origin writes run on BB-146: ticket-detail.feature reads BB-142's origin
  # from another worker at the same time.
  Scenario: The origin is typed as a URL, saved on its own and cleared
    Given I visit the ticket "BB-146"
    And I remember the inline properties for cleanup
    When I type the inline origin "https://github.com/acme/app/issues/7"
    Then the inline origin save succeeds without navigation
    When I reload the page
    Then the inline origin is "https://github.com/acme/app/issues/7"
    When I type the inline origin ""
    Then the inline origin save succeeds without navigation
    When I reload the page
    Then the inline origin is ""

  Scenario: An origin that is no http or https URL is refused and kept for correction
    Given I visit the ticket "BB-146"
    And I remember the inline properties for cleanup
    When I type the inline origin "ftp://example.com/1"
    Then the inline origin says "Enter a full http or https URL."
    And the inline origin is "ftp://example.com/1"
    When I reload the page
    Then the inline origin is "https://gitlab.example.com/bakers/bakers/-/issues/146"

  Scenario: A reader without edit rights sees the origin but cannot change it
    Given I am logged in as the account "north-guest"
    When I visit the ticket "BB-142"
    Then the Properties show the origin "https://gitlab.example.com/bakers/bakers/-/issues/142" without an input

  # A done ticket cannot be reopened, so these run on a disposable one.
  Scenario: A closed ticket keeps the estimate and the origin editable
    Given a disposable "bb_work" ticket in state "done"
    And I am logged in as the account "north-lead"
    And I visit the disposable ticket
    And I remember the inline properties for cleanup
    Then the Properties offer no picker
    When I type the inline estimate "6:30"
    Then the inline estimate save succeeds without navigation
    When I type the inline origin "https://github.com/acme/app/issues/7"
    Then the inline origin save succeeds without navigation
    When I reload the page
    Then the inline estimate is "6:30"
    And the inline origin is "https://github.com/acme/app/issues/7"

  Scenario: A reader cannot change a closed ticket's estimate or origin
    Given a disposable "bb_work" ticket in state "done"
    And the disposable ticket has the estimate 23400 seconds and the origin "https://github.com/acme/app/issues/7"
    And I am logged in as the account "north-guest"
    And I visit the disposable ticket
    Then the Properties show the estimate "6 h 30 min" without an input
    And the Properties show the origin "https://github.com/acme/app/issues/7" without an input
