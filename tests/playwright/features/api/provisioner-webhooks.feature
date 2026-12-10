@functional @api @feature:provisioner-webhooks
Feature: A provisioner connects a webhook to a group it created
  A provisioner service account creates a group with its key and then that
  group's webhook over JSON:API, so ticket activity of the group reaches its
  bridge. The workspace's lead sees the webhook on the group's Webhooks tab. A
  group of another workspace stays out of reach. Delivery itself is covered by
  the Kernel tests. Every scenario builds and removes its own workspaces.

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
