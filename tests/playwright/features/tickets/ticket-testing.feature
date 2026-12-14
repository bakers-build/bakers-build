@feature:ticket-testing
Feature: The ticket's Testing tab shows what to test and the testing add-ons
  Every ticket has a Testing tab between Overview and Comments. It shows the
  newest published testing instruction, or says there is nothing to test,
  and beside it the Reviews block above the add-ons that declare the testing
  extension point. An add-on that declares no extension point shows only
  under More → Addons.
  Every scenario works on its own disposable ticket.

  Scenario: A listed reviewer sees Reviews above Share services on the Testing tab
    Given a disposable addons ticket whose conductor runs the ports addon
    And "north-guest" reviews the disposable addons ticket
    And I am logged in as the account "north-guest"
    When I visit the disposable addons ticket's Testing tab
    Then the addons card sits directly below the Reviews block
    And the addons card offers "Share services"

  Scenario: The Testing tab says there is nothing to test
    Given a disposable addons ticket without conductor
    And I am logged in as the account "north-lead"
    When I visit the disposable addons ticket's Testing tab
    Then the page shows "Nothing to test yet."
    And I do not see the addons card

  Scenario: An add-on without extension points shows only under More → Addons
    Given a disposable addons ticket whose conductor runs the loose addon
    And I am logged in as the account "north-lead"
    When I visit the disposable addons ticket
    Then the page offers neither the "Loose" addon nor "Ping loose"
    When I visit the disposable addons ticket's Testing tab
    Then the page offers neither the "Loose" addon nor "Ping loose"
    When I open the ticket's Addons
    Then the addons card offers "Ping loose" from the "Loose" addon
