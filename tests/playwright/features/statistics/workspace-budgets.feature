@feature:workspace-budgets
Feature: Workspace leads see the budgets of their billing accounts
  The Budgets tab of Insights lists every billing account with its budget and
  what is ready to bill. Only a lead of the workspace reaches it.

  These scenarios check function and visibility only. The figures, who sees
  which account and the row texts are covered by PHPUnit; creating a sheet from
  a row is in features/projects/billing-sheets.feature.

  Scenario: A workspace lead opens the Budgets tab
    Given I am logged in as the account "north-lead"
    When I open the Insights of workspace "bakers"
    And I click the tab "Budgets"
    Then the tab "Budgets" is current
    And the page heading is "Insights"
    And the page header describes the screen as "Budget and open billing of every billing account."
    And the rail marks "Insights" as current
    And the page shows "Total ready to bill"

  Scenario: Filters combine in the address and explain an empty list
    Given I am logged in as the account "north-lead"
    When I request the Insights page "budgets" of workspace "bakers"
    And I open the filter "Project"
    And I tick "Statistics demo" in the filter
    Then the address carries "filter[project][]="
    And the filter "Project" reads "Statistics demo"
    And the page shows "1 of"
    When I request the Insights page "budgets?filter[status][]=over" of workspace "bakers"
    And I open the filter "Project"
    And I tick "Statistics demo" in the filter
    Then the address carries "filter[status][]=over"
    And the page shows "No active billing account matches these filters."
    When I follow "Clear filters"
    Then the page shows "Total ready to bill"

  Scenario: Archived accounts have their own list
    Given I am logged in as the account "north-lead"
    When I request the Insights page "budgets" of workspace "bakers"
    And I follow "Archived"
    Then the address carries "state=archived"

  Scenario: A contributor is refused
    Given I am logged in as the account "north-contributor"
    When I request the Insights page "budgets" of workspace "bakers"
    Then the request is answered with 403

  Scenario: A guest is refused
    Given I am logged in as the account "north-guest"
    When I request the Insights page "budgets" of workspace "bakers"
    Then the request is answered with 403

  Scenario: The other bakery's lead meets the workspace boundary
    Given I am logged in as the account "south-lead"
    When I request the Insights page "budgets" of workspace "bakers"
    Then the request is answered with 404
