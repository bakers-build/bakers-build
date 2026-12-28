@feature:ticket-inline-properties
Feature: Parent and Blocked by are edited inline within the ticket's project
  The detail view's property rows offer open, visible tickets of the
  ticket's own project as Parent and Blocked by, and a pick is saved like any
  other inline property; a picked ticket shows its identifier. "BB-152" lies
  in "bakers.build Platform"; "GL-E2E-WFI" lies in "bakers-e2e-project",
  which "north-lead" can read too.

  Background:
    Given I am logged in as the account "north-lead"
    And I visit the ticket "BB-152"
    And I remember the inline properties for cleanup

  Scenario: Parent and Blocked by survive reload and offer only the project
    Then the inline "Parent" picker does not offer "GL-E2E-WFI · waiting_for_input E2E ticket"
    And the inline "Blocked by" picker does not offer "GL-E2E-WFI · waiting_for_input E2E ticket"
    When I select inline "Parent" option "BB-100 · Designbook coverage for core bakers.build entities"
    Then the inline "Parent" save succeeds without navigation
    When I select inline "Blocked by" option "BB-110 · Ship data-model schema for bb_ticket bundle"
    Then the inline "Blocked by" save succeeds without navigation
    When I reload the page
    Then the inline "Parent" selection includes "BB-100"
    And the inline "Blocked by" selection includes "BB-110"

  Scenario: Parent and Blocked by link to their tickets
    When I select inline "Parent" option "BB-100 · Designbook coverage for core bakers.build entities"
    Then the inline "Parent" save succeeds without navigation
    When I select inline "Blocked by" option "BB-110 · Ship data-model schema for bb_ticket bundle"
    Then the inline "Blocked by" save succeeds without navigation
    When I close the inline "Blocked by" panel
    Then the inline "Parent" chip "BB-100" links to its ticket
    And the inline "Blocked by" chip "BB-110" links to its ticket
    When I remove the inline "Blocked by" chip "BB-110"
    Then the inline "Blocked by" chips are ""
    When I follow the inline "Parent" chip "BB-100"
    Then the ticket headline ends with "Designbook coverage for core bakers.build entities"

  Scenario: Removing the Parent chip clears the parent
    When I select inline "Parent" option "BB-100 · Designbook coverage for core bakers.build entities"
    Then the inline "Parent" save succeeds without navigation
    When I remove the inline "Parent" chip "BB-100"
    And I reload the page
    Then the inline "Parent" chips are ""

  Scenario: A ticket with its own base branch takes no parent
    Given a disposable "bb_work" ticket in state "qualification"
    And the disposable ticket has the base branch "develop"
    And I visit the disposable ticket
    And I remember the inline properties for cleanup
    When I select inline "Parent" option "BB-100 · Designbook coverage for core bakers.build entities"
    Then the inline "Parent" says "A ticket with a parent is based on the parent's branch, feat/bb-100-designbook-coverag, and cannot have its own. Leave base_branch empty."
    When I reload the page
    Then the inline "Parent" chips are ""
