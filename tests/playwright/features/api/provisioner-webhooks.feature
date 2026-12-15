@functional @api @feature:provisioner-webhooks
Feature: A provisioner connects a webhook to any group of its workspace
  A provisioner service account creates the webhook of a group of its
  workspace over JSON:API, whether it created the group or a person did, so
  ticket activity of the group reaches its bridge. The workspace's lead sees
  the webhook on the group's Webhooks tab. A group of another workspace stays
  out of reach. Every scenario builds and removes its own workspaces.

  Background:
    Given a person leads a disposable workspace with a provisioner key
    And the provisioner speaks as the bakers CLI "0.14.0"
    And the provisioner creates a group

  Scenario: The provisioner creates the webhook of its own group
    When the provisioner creates the webhook "e2e-provisioner-hook" for its group
    Then the provisioner's request answers 201
    And the provisioner's webhook carries no secret
    Given I am signed in as the lead of the provisioner's workspace
    When I open the Webhooks tab of the provisioner's group
    Then the page shows "e2e-provisioner-hook"

  Scenario: The provisioner connects a person's group and receives its tickets
    When the provisioner creates the webhook "e2e-persons-hook" for the person's group
    Then the provisioner's request answers 201
    And the provisioner's webhook carries no secret
    When a ticket is filed in the person's group
    Then a delivery to the webhook "e2e-persons-hook" is queued

  Scenario: The provisioner cannot reach another workspace's group
    Given a lead made the webhook "e2e-foreign-lead-hook" for another workspace's group
    When the provisioner creates the webhook "e2e-foreign-hook" for another workspace's group
    Then the provisioner's request answers 422
    And no webhook named "e2e-foreign-hook" exists
    And the provisioner lists no webhook of another workspace's group
