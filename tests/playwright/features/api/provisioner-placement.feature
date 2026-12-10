@functional @api @feature:provisioner-placement
Feature: A provisioner places projects in a team a person made
  A provisioner service account adopts a team a person made by adding one of
  its bots to it. It may then create a project in that team and add the team
  to an existing project of its workspace, so the team's bots see both. A team
  of another workspace stays out of reach. Every scenario builds and removes
  its own workspaces.

  Background:
    Given a person leads a disposable workspace with a provisioner key
    And the provisioner speaks as the bakers CLI "0.14.0"

  Scenario: The provisioner places two projects in the team it adopted
    When the provisioner adds a bot to the person's team
    And the provisioner creates a project in the person's team
    Then the provisioner's request answers 201
    When the provisioner adds the person's team to the existing project
    Then the provisioner's request answers 200
    And the bot lists the new and the existing project

  Scenario: The provisioner cannot place a project in another workspace's team
    When the provisioner creates a project in another workspace's team
    Then the provisioner's request answers 422
    And the provisioner's error mentions "You may not place this in that tenancy."
    And no project of that name exists
