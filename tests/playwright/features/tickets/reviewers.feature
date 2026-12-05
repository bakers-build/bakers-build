@feature:ticket-inline-properties
Feature: Ticket reviewers persist like every multi-value picker
  Reviewers sit after Assignee on the Properties block and show their values
  the way Labels does. Each pick saves itself; unticking one reviewer saves and
  keeps the others.

  # Own fixture ticket (BB-150), separate from ticket-inline-properties.feature's
  # BB-142: four workers run both files at once, and sharing a fixture let their
  # writes race this feature's remember/restore assertions.

  Background:
    Given I am logged in as "Administrator"
    And I visit the ticket "BB-150"
    And I remember the inline properties for cleanup
    And the Properties block exposes the people pickers

  Scenario: Two reviewers survive save and reload
    When I select inline "Reviewers" option "north-member"
    And I select inline "Reviewers" option "north-lead"
    Then the inline "Reviewers" save succeeds without navigation
    When I reload the page
    Then the inline "Reviewers" selection includes "north-member"
    And the inline "Reviewers" selection includes "north-lead"

  Scenario: Unticking one reviewer keeps the other
    When I select inline "Reviewers" option "north-member"
    And I select inline "Reviewers" option "north-lead"
    Then the inline "Reviewers" save succeeds without navigation
    When I reload the page
    And I select inline "Reviewers" option "north-member"
    Then the inline "Reviewers" save succeeds without navigation
    When I reload the page
    Then the inline "Reviewers" selection includes "north-lead"
    And the inline "Reviewers" selection does not include "north-member"

  Scenario: Clearing all reviewers survives reload
    When I select inline "Reviewers" option "north-member"
    Then the inline "Reviewers" save succeeds without navigation
    When I select inline "Reviewers" option "No reviewers"
    Then the inline "Reviewers" save succeeds without navigation
    When I reload the page
    Then the inline "Reviewers" selection is empty

  Scenario: Saving another property preserves earlier reviewer changes
    When I select inline "Reviewers" option "north-member"
    Then the inline "Reviewers" save succeeds without navigation
    When I close the inline "Reviewers" panel
    And I select inline "Priority" option "High"
    Then the inline "Priority" save succeeds without navigation
    When I reload the page
    Then the inline "Reviewers" selection includes "north-member"
    And the inline "Priority" selection is "High"

  Scenario: Picking keeps working after a save replaced the form
    When I select inline "Reviewers" option "north-member"
    Then the inline "Reviewers" save succeeds without navigation
    When I select inline "Reviewers" option "north-member"
    Then the inline "Reviewers" save succeeds without navigation
    When I select inline "Reviewers" option "north-lead"
    Then the inline "Reviewers" save succeeds without navigation
    When I reload the page
    Then the inline "Reviewers" selection includes "north-lead"
    And the inline "Reviewers" selection does not include "north-member"

  Scenario: Another editor's reviewer change survives my unrelated save
    When another editor sets the reviewers of "BB-150" to "north-member"
    And I select inline "Priority" option "High"
    Then the inline "Priority" save succeeds without navigation
    When I reload the page
    Then the inline "Reviewers" selection includes "north-member"
    And the inline "Priority" selection is "High"
