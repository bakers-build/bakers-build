@feature:ticket-inline-properties
Feature: Ticket properties persist inline without JavaScript
  Own fixture ticket (BB-145), separate from ticket-inline-properties.feature's
  BB-142: the `@nojs` tag schedules this scenario as its own concurrent
  Playwright project, and sharing a fixture with the js-project scenarios let
  their writes race this one's whole-map restore assertion.

  Background:
    Given I am logged in as "Administrator"
    And I visit the ticket "BB-145"
    And I remember the inline properties for cleanup
    And the property block holds the property pickers

  @nojs
  Scenario: Manual Save remains available without JavaScript
    Then the property form has a usable manual Save button

  @nojs
  Scenario: The estimate is saved with the manual Save button without JavaScript
    Then saving the estimate "2:00" with the manual Save button persists it

  @nojs
  Scenario: The origin is saved with the manual Save button without JavaScript
    Then saving the origin "https://github.com/acme/app/issues/8" with the manual Save button persists it

  @nojs
  Scenario: A submitted milestone is saved and cleared without JavaScript
    Then submitting the property form with the milestone "Spring release" persists it
    And submitting the property form with the milestone "No milestone" persists it
