@functional @api @feature:provisioner-hand-over
Feature: A lead hands a provisioner's groups and teams to its successor
  Ownership stays with the account that created a group. When a provisioner
  is replaced, the workspace's lead hands what it owns to the successor on the
  Service Accounts screen; the successor then manages the group's webhooks and
  the old account no longer does. Every scenario builds and removes its own
  workspaces.

  Background:
    Given a person leads a disposable workspace with a provisioner key
    And the provisioner speaks as the bakers CLI "0.14.0"
    And the provisioner creates a group
    And a second provisioner key exists in that workspace

  Scenario: The successor takes over the webhooks of the provisioner's group
    Given I am signed in as the lead of the provisioner's workspace
    When I hand over what the provisioner owns to the successor
    And the successor creates the webhook "e2e-successor-hook" for the provisioner's group
    Then the successor's request answers 201
    When the provisioner creates the webhook "e2e-predecessor-hook" for its group
    Then the provisioner's request answers 403

  Scenario: A contributor cannot hand over a provisioner's groups
    Given I am signed in as a contributor of the provisioner's workspace
    When I request the provisioner's hand-over page
    Then the hand-over page is denied
