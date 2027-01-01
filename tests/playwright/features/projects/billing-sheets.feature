@feature:billing-sheets
Feature: Leads bill the open time of a billing account in billing sheets

  Background:
    Given a project "Billing sheets world" set up like "Time capture"
    And "north-member" recorded "1:30" on "2026-12-08" for project "Billing sheets world" described as "Sheet bread"
    And "north-member" recorded "0:30" on "2026-12-09" for project "Billing sheets world" described as "Sheet cake"

  Scenario: A lead bills a draft sheet from its page
    Given I am logged in as the account "north-lead"
    And the lead drafts a billing sheet of project "Billing sheets world" for "2026-12-08"
    When I open that billing sheet
    Then the page shows "north-member"
    And the billing sheet row "No ticket" reads "1.5 h" under "Hours"
    And the page shows "Billing locks the 1 worklog of this sheet."
    When I press "Bill" on the billing sheet and confirm with the reference "INV-418"
    Then the billing sheet is billed with the reference "INV-418"
    And the billing sheet page shows the reference "INV-418"
    And the billing sheet page shows the state "Billed"
    And the billing sheet page offers no "Bill" action

  Scenario: A lead creates a sheet from the Budgets tab
    Given I am logged in as the account "north-lead"
    When I create a sheet for "Billing sheets world" in the Budgets tab
    Then the billing sheet row "No ticket" reads "2.0 h" under "Hours"
    And the billing sheet page shows the state "Draft"
    When I open the Budgets tab
    Then the billing account "Billing sheets world" offers no sheet

  Scenario: A lead voids a billed sheet
    Given I am logged in as the account "north-lead"
    And the lead drafts a billing sheet of project "Billing sheets world" for "2026-12-08"
    And the lead bills that sheet as "INV-419"
    When I open that billing sheet
    And I press "Void" on the billing sheet and confirm
    Then the billing sheet is voided
    And the billing sheet page shows the state "Voided"
    And the worklogs of project "Billing sheets world" are open again

  Scenario: A lead finds a sheet through the list's filters
    Given I am logged in as the account "north-lead"
    And the lead drafts a billing sheet of project "Billing sheets world" for "2026-12-08"
    When I open the billing sheet list
    And I filter the billing sheets by the account of project "Billing sheets world"
    And I show the billing sheets in the state "Draft"
    Then the billing sheet list shows only that sheet
    When I reload the page
    Then the billing sheet list shows only that sheet
    When I show the billing sheets in the state "Billed"
    Then the page shows "There is no billed billing sheet for Billing sheets world"

  Scenario: Billed time is read-only for its author
    Given I am logged in as the account "north-lead"
    And the lead drafts a billing sheet of project "Billing sheets world" for "2026-12-08"
    And the lead bills that sheet as "INV-420"
    Given I am logged in as the account "north-member"
    When I visit "/bakers/time?mode=day&date=2026-12-08"
    Then the day lists "billed · INV-420"
    And the day row "Sheet bread" has no Open link
    When I visit the time entry described as "Sheet bread"
    Then the time form has no Save action
    And the time form has no Delete action
    When I visit "/bakers/time?mode=week&date=2026-12-08"
    Then the page shows "billed · INV-420"

  Scenario: Billing sheets are lead-only
    Given I am logged in as the account "north-contributor"
    Then opening the billing sheet list answers with status 403
    Given I am logged in as the account "south-lead"
    Then opening the billing sheet list answers with status 404

  Scenario: The billing report shows open and billed time
    Given I am logged in as the account "north-lead"
    And the lead drafts a billing sheet of project "Billing sheets world" for "2026-12-08"
    And the lead bills that sheet as "INV-421"
    When I visit "/bakers/insights/billing?filter[period]=month&filter[date]=2026-12-08"
    Then the billing report row "Billing sheets world" reads "0.5 h" under "Open"
    And the billing report row "Billing sheets world" reads "1.5 h" under "Billed"

  Scenario: Time views filter by billing status
    Given "north-contributor" recorded "1:00" on "2026-12-08" for project "Billing sheets world" described as "Crew bread"
    And I am logged in as the account "north-lead"
    And the lead drafts a billing sheet of project "Billing sheets world" for "2026-12-08"
    And the lead bills that sheet as "INV-425"
    And "north-contributor" recorded "0:45" on "2026-12-08" for project "Billing sheets world" described as "Crew pie"
    Given I am logged in as the account "fixture-team-lead"
    When I open the team time view of "North Crew" at "mode=day&date=2026-12-08"
    And I filter the time by billing "Billed"
    Then the day lists "Crew bread"
    And the day does not list "Crew pie"
    Given I am logged in as the account "north-contributor"
    When I visit "/bakers/time?mode=day&date=2026-12-08"
    And I filter the time by billing "Open"
    Then the day lists "Crew pie"
    And the day does not list "Crew bread"
