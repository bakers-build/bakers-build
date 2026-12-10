@functional @api @feature:provisioner-webhooks
Feature: A provisioner connects a webhook to a group it created or was granted
  A provisioner service account creates a group with its key and then that
  group's webhook over JSON:API, so ticket activity of the group reaches its
  bridge. The workspace's lead sees the webhook on the group's Webhooks tab,
  and grants a provisioner the webhooks of a group a person made on that
  group's settings. A group of another workspace stays out of reach. Every
  scenario builds and removes its own workspaces.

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

  Scenario: The provisioner cannot create a webhook for another workspace's group
    When the provisioner creates the webhook "e2e-foreign-hook" for another workspace's group
    Then the provisioner's request answers 422
    And no webhook named "e2e-foreign-hook" exists

  Scenario: A lead grants the provisioner the webhooks of a person's group
    Given I am signed in as the lead of the provisioner's workspace
    When I tick the provisioner under Webhook provisioners on the person's group
    And the provisioner creates the webhook "e2e-granted-hook" for the person's group
    Then the provisioner's request answers 201
    And the provisioner's webhook carries no secret
    When a ticket is filed in the person's group
    Then a delivery to the webhook "e2e-granted-hook" is queued

  Scenario: Without the grant the provisioner cannot touch a person's group's webhooks
    When the provisioner creates the webhook "e2e-ungranted-hook" for the person's group
    Then the provisioner's request answers 422
    And no webhook named "e2e-ungranted-hook" exists
    And the provisioner lists no webhook of the person's group

  Scenario: A lead takes the grant away again
    Given a lead granted the provisioner the webhooks of the person's group
    And the provisioner creates the webhook "e2e-revoked-hook" for the person's group
    And the provisioner's request answers 201
    And I am signed in as the lead of the provisioner's workspace
    When I untick the provisioner under Webhook provisioners on the person's group
    And the provisioner renames the webhook "e2e-revoked-hook"
    Then the provisioner's request answers 403
    And the provisioner lists no webhook of the person's group
