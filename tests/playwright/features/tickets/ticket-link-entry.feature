@feature:ticket-link-entry
Feature: A person opens a project link through the ticket's entry point
  A project's links (`hooks.links`) open at `<ticket url>/link/<key>?<args>`.
  The entry point checks that the clicker may update the ticket, asks the
  ticket's runner for a fresh link through the inbox and shows at once that the
  link is being generated; when the runner has answered, the page goes to the
  link. Every other end is explained on the same page. The runner is
  simulated: a disposable runner registers the `links` addon and answers the
  inbox message the click left. Every scenario works on its own disposable
  ticket and runner.

  Scenario: The lead waits on one page and lands on the link
    Given a disposable link ticket whose runner is online
    And I am logged in as the account "north-lead"
    When I open the ticket's login link for "north-lead"
    Then the gate chrome is present
    And the link is being generated with the status "Waiting for the runner"
    And the signpost moves
    When the runner starts on the link
    Then the link is being generated with the status "Starting the environment and creating the link"
    And the status changed in place
    And 1 link message was sent
    When the runner answers with a link
    Then I land on the link the runner answered with

  Scenario: A link that answers slowly is asked for once and opens
    Given a disposable link ticket whose runner is online
    And I am logged in as the account "north-lead"
    When I open the ticket's login link for "north-lead"
    And the runner answers with a link that needs 8 seconds to load
    Then I land on the link the runner answered with
    And the link was asked for once

  @nojs
  Scenario: Without JavaScript the page still lands on the link
    Given a disposable link ticket whose runner is online
    And I am logged in as the account "north-lead"
    When I open the ticket's login link for "north-lead"
    Then the link is being generated with the status "Waiting for the runner"
    When the runner answers with a link
    Then I land on the link the runner answered with

  Scenario: With reduced motion the waiting page stands still
    Given a disposable link ticket whose runner is online
    And I am logged in as the account "north-lead"
    And I prefer reduced motion
    When I open the ticket's login link for "north-lead"
    Then the link is being generated with the status "Waiting for the runner"
    And nothing on the page moves

  Scenario: An offline runner is explained
    Given a disposable link ticket whose runner is offline
    And I am logged in as the account "north-lead"
    When I open the ticket's login link for "north-lead"
    Then the gate chrome is present
    And the link page is titled "The runner is offline"
    And 0 link messages were sent

  Scenario: A link nobody set up is explained
    Given a disposable link ticket whose runner is online
    And I am logged in as the account "north-lead"
    When I open the ticket's link "docs"
    Then the gate chrome is present
    And the link page is titled "This link is not set up"
    And 0 link messages were sent

  Scenario: An unknown account is explained
    Given a disposable link ticket whose runner is online
    And I am logged in as the account "north-lead"
    When I open the ticket's login link for "nobody"
    Then the gate chrome is present
    And the link page is titled "This link cannot be opened"
    And 0 link messages were sent

  Scenario: A failed answer shows its reason and can be tried again
    Given a disposable link ticket whose runner is online
    And I am logged in as the account "north-lead"
    When I open the ticket's login link for "north-lead"
    And the runner fails with "The ticket has no worktree on this runner."
    Then the link page is titled "The runner could not create the link"
    And the gate chrome is present
    And the link page shows "The ticket has no worktree on this runner."
    When I choose "Try again" on the link page
    Then the link is being generated with the status "Waiting for the runner"
    And 2 link messages were sent

  Scenario: A runner that does not answer is explained and can be tried again
    Given a disposable link ticket whose runner is online
    And I am logged in as the account "north-lead"
    When I open the ticket's login link for "north-lead"
    And the runner leaves the request unanswered for 181 seconds
    Then the link page is titled "The runner did not answer in time"
    And the gate chrome is present
    When I choose "Try again" on the link page
    Then the link is being generated with the status "Waiting for the runner"

  Scenario: A local-only link is explained and still opens on this machine
    Given a disposable link ticket whose runner is online
    And I am logged in as the account "north-lead"
    When I open the ticket's login link for "north-lead"
    And the runner answers with a local-only link
    Then the link page is titled "This link works only on the runner's machine"
    And the gate chrome is present
    When I choose "Open on this machine" on the link page
    Then I land on the link the runner answered with

  Scenario Outline: <account> is denied
    Given a disposable link ticket whose runner is online
    And I am logged in as the account "<account>"
    When I open the ticket's login link for "north-lead"
    Then the link entry point is denied
    And 0 link messages were sent

    Examples:
      | account     |
      | north-guest |
      | no-bakery   |
