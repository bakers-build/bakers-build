@feature:preview-server @preview-server
Feature: A runner shares a preview through the shared preview server
  The server runs frps behind the nginx gate. A runner logs in with its own
  preview token and shares its web service under the name the server assigned
  to it, as the ports add-on does; the ticket's login link answers on it. Only people who may update the ticket get through the gate,
  and the app behind it sees neither the gate cookie nor credentials. The
  runner is a real frpc against the stack's frps; the app it shares echoes the
  request headers. Runs only in the CI e2e stack, which has the preview server.

  Background:
    Given a disposable link ticket whose runner is online
    And the ticket's runner has a preview token

  Scenario: The lead opens the preview at its clean path behind the gate
    Given the runner shares its web service as the preview
    And I am logged in as the account "north-lead"
    When I open the ticket's login link for "north-lead"
    And the runner answers with its preview at "/some/page?x=1"
    Then I land on the preview at "/some/page?x=1"
    And the preview app received no credentials and no gate cookie
    And the preview is marked noindex

  Scenario: Someone who may not update the ticket does not reach the preview
    Given the runner shares its web service as the preview
    And I am logged in as the account "south-lead"
    When I open the ticket's login link for "north-lead"
    Then the link entry point is denied

  Scenario: A visitor without the gate cookie is sent to the entry point
    Given the runner shares its web service as the preview
    When I open the preview at "/deep" without signing in
    Then I am sent to the entry point of the preview to sign in

  Scenario: Only the runner's current token logs in
    Then a runner with the token "not-a-token" is refused at login
    When the runner's preview token is revoked
    Then the runner is refused at login

  Scenario: Only assigned http names are shared
    Then the runner cannot share the name "my-free-name"
    And the runner cannot share another runner's name for the link
    And the runner cannot share a TCP port

  Scenario: The runner's route limit holds
    Then the runner shares 2 of 3 previews over its route limit of 2

  Scenario: A runner without any frp setup shares its preview through its own server
    Given the runner runs its managed preview tunnel
    Then the runner check reports "tunnel: ok — frpc running, logged in, zone"
    When the managed tunnel shares its web service
    And I am logged in as the account "north-lead"
    And I open the ticket's login link for "north-lead"
    And the runner answers with its preview at "/managed"
    Then I land on the preview at "/managed"
    And the preview app received no credentials and no gate cookie
    And the runner's token file and frpc config are private

  Scenario: A revoked runner's managed tunnel reports the refused login
    Given the runner runs its managed preview tunnel
    When the runner's preview token is revoked
    And the managed frpc exits
    Then the runner check fails with "unknown or revoked token"
