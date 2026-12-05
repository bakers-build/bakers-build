@feature:runner-redirect
Feature: Former conductor addresses lead to the runner pages
  The runner was called conductor. Its pages moved from /{workspace}/conductor/{id}
  to /{workspace}/runner/{id}. Bookmarks and links in tickets and comments keep
  working through a permanent redirect, and the runner page alone decides access.

  Scenario: A lead opening a former conductor address lands on the runner page
    Given I am logged in as the account "north-lead"
    Then the fixture conductor "conductor.properties" answers 301 at its former address
    When I visit the former address of the fixture conductor "conductor.properties"
    Then the address is the page of the fixture conductor "conductor.properties"
    And the page heading is the label of the fixture conductor "conductor.properties"

  Scenario: A guest is denied at the former and the current address
    Given I am logged in as the account "north-guest"
    Then the fixture conductor "conductor.properties" answers 403 at its former address after the redirect
    And the fixture conductor "conductor.properties" answers 403 at its current address
