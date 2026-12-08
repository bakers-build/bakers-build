@feature:private-project
Feature: A project without a team is private to its creator
  A project saved with no team is private: only its creator lists and opens
  it, and a "Private" badge marks it in the projects list and the page header.
  Every other account is refused its address, the workspace lead included,
  and no group Overview or Projects tab lists it to them.

  Scenario: The creator makes a private project that nobody else reaches
    Given no project is named "Solo bake"
    And I am signed in as "north-lead"
    And I am on the projects screen
    When I open the create-project dialog
    And I fill in "Solo bake" as the project name
    And I pick the group "Bread"
    And I submit the create-project dialog
    Then the projects list contains "Solo bake"
    And the projects list marks "Solo bake" as private
    When I visit the project "Solo bake"
    Then the page header marks the project as private
    And "fixture-lead" neither lists nor opens the project "Solo bake"
    And "north-contributor" neither lists nor opens the project "Solo bake"
    And "south-contributor" neither lists nor opens the project "Solo bake"
    And "no-bakery" neither lists nor opens the project "Solo bake"
