@feature:ticket-link-entry
Feature: A person opens a project link through the ticket's entry point
  A project's links (`hooks.links`) open at `<ticket url>/link/<key>?<args>`.
  The entry point checks that the clicker may update the ticket, asks the
  ticket's runner for a fresh link through the inbox and redirects to it. The
  runner is simulated: a disposable runner registers the `links` addon and
  answers the inbox message the click left. Every scenario works on its own
  disposable ticket and runner.

  Scenario: The lead's entry point redirects to the link the runner created
    Given a disposable link ticket whose runner is online
    And I am logged in as the account "north-lead"
    When I open the ticket's login link for "north-lead" and the runner answers
    Then I land on the link the runner answered with

  Scenario: An offline runner shows a notice instead of a link
    Given a disposable link ticket whose runner is offline
    And I am logged in as the account "north-lead"
    When I open the ticket's login link for "north-lead"
    Then the link entry point shows "The runner of this ticket is offline."
    And no link message was sent

  Scenario: A person without a bakery is denied
    Given a disposable link ticket whose runner is online
    And I am logged in as the account "no-bakery"
    When I open the ticket's login link for "north-lead"
    Then the link entry point is denied
    And no link message was sent
