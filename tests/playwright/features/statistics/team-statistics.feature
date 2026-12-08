@feature:team-statistics
Feature: Team viewers read the Insights of a team
  A team's Stats tab is the workspace Insights page limited to the team's
  projects: the period range, four tiles, New vs. done, and the Project and
  Person filters. The team is fixed by the tab, so there is no Team filter.
  Every workspace member reaches the tab; the figures stay lead-only, and an
  account of another workspace or of none is refused.

  These scenarios check function and visibility only. Exact figures and their
  equality with the workspace Insights are kernel-tested.

  Scenario: A workspace lead opens the team's Insights by its tab
    Given the fixture dates follow today
    And I am logged in as the account "north-lead"
    And I visit the team "Platform Crew"
    When I click the tab "Insights"
    Then the document was not reloaded
    And the page shows "Throughput"
    And the page shows "New vs. done"
    And the page does not show "Tickets trend"
    When I click the tab "Runs"
    Then the document was not reloaded
    When I click the tab "Insights"
    Then the document was not reloaded
    And the page shows "Throughput"
    And the page shows "New vs. done"

  Scenario: The project filter offers the team's projects and the team stays fixed
    Given the fixture dates follow today
    And I am logged in as the account "north-lead"
    When I visit the team "Platform Crew" tab "Insights"
    Then the page has no filter "Team"
    When I open the filter "Project"
    Then the open filter offers "bakers.build Platform"
    And the open filter does not offer "Statistics demo"
    When I tick "bakers.build Platform" in the filter
    Then the address carries "filter[project][]="
    And the filter "Project" reads "bakers.build Platform"
    When I reload the page
    Then the filter "Project" reads "bakers.build Platform"
    When I follow "Clear filters"
    Then the filter "Project" reads "All"
    And the page shows "Throughput"

  Scenario: A contributor reaches the tab without the lead figures
    Given the fixture dates follow today
    And I am logged in as the account "north-contributor"
    When I request the Stats of team "Platform Crew"
    Then the request is answered with 200
    And the page does not show "Throughput"

  Scenario Outline: An account outside the workspace is refused
    Given I am logged in as the account "<account>"
    When I request the Stats of team "Platform Crew"
    Then the request is answered with 403

    Examples:
      | account           |
      | south-contributor |
      | no-bakery         |
