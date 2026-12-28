@week_sheet
Feature: Employees record their week in an editable grid

  Background:
    Given I am logged in as the account "north-lead"

  Scenario: Hours typed into the week are saved together
    When I visit "/bakers/time?mode=week&date=2026-09-07"
    Then the week grid row "Time capture No ticket · Bread" on "Mon 07" opens its entries in a dialog
    When I type "0:45" into the week grid row "Time capture No ticket · Bread" on "Tue 08"
    And I save the week
    Then the page shows "Week saved: 1 change, 0 proposed entries recorded."
    And the week grid row "Time capture No ticket · Bread" shows "0:45" on "Tue 08"
    And "north-lead" of "Time capture" on "2026-09-08" totals 2700 seconds
    When I reload the page
    Then the week grid row "Time capture No ticket · Bread" shows "0:45" on "Tue 08"

  Scenario: A bare hour typed into the week becomes whole hours
    When I visit "/bakers/time?mode=week&date=2026-09-07"
    And I type "02" into the week grid row "Time capture No ticket · Bread" on "Fri 11" and leave it
    Then the week grid row "Time capture No ticket · Bread" shows "2:00" on "Fri 11"
    When I save the week
    And I reload the page
    Then the week grid row "Time capture No ticket · Bread" shows "2:00" on "Fri 11"
    And "north-lead" of "Time capture" on "2026-09-11" totals 7200 seconds

  Scenario: An invalid cell saves nothing and keeps every typed value
    When I visit "/bakers/time?mode=week&date=2026-09-07"
    And I type "25:61" into the week grid row "Time capture No ticket · Bread" on "Wed 09"
    And I type "0:30" into the week grid row "Time capture No ticket · Bread" on "Thu 10"
    And I save the week
    Then the week grid row "Time capture No ticket · Bread" on "Wed 09" shows the error "Enter duration as whole hours or hours:minutes, for example 8, 0:30 or 1:15."
    And the week grid row "Time capture No ticket · Bread" shows "0:30" on "Thu 10"
    And the page shows "The week was not saved. Correct the marked cells; nothing was changed."
    And the page shows "1 cell · your other changes are kept in the form until you save again."
    And "north-lead" of "Time capture" on "2026-09-10" totals 0 seconds

  Scenario: Details opens the entry in a dialog and the week follows the save
    Given "north-lead" recorded "1:00" on "2026-10-20" for project "Time capture" described as "Dialog details"
    When I visit "/bakers/time?mode=week&date=2026-10-19"
    And I open the details of the week grid row "Time capture No ticket · Bread" on "Tue 20"
    Then the time dialog leads with "Tue 20 Oct · Bread · Time capture"
    And the time dialog marks the entry "Recorded"
    When I fill duration "1:45" and description "Dialog details"
    And I save the time entry
    Then the week grid row "Time capture No ticket · Bread" shows "1:45" on "Tue 20"
    And the address still shows the week of "2026-10-19"
    And the stored duration for description "Dialog details" is 6300 seconds

  Scenario: Add row opens a dialog and the chosen row joins the grid
    When I visit "/bakers/time?mode=week&date=2026-10-26"
    And I add the week row for project "Time capture two" in the dialog
    Then the week grid has a row "Time capture two No ticket · Bread"
    When I type "0:30" into the week grid row "Time capture two No ticket · Bread" on "Wed 28"
    And I save the week
    Then "north-lead" of "Time capture two" on "2026-10-28" totals 1800 seconds
    When I add the week row for project "Time capture" and ticket "Capture demo" in the dialog
    Then the week grid has a row for the ticket "Capture demo"

  Scenario: All entries of one cell are edited together
    Given "north-lead" has no time on "2028-03-07" for project "Time capture"
    And "north-lead" recorded "0:45" on "2028-03-07" for project "Time capture" described as "Cell first"
    And "north-lead" recorded "0:15" on "2028-03-07" for project "Time capture" described as "Cell second"
    When I visit "/bakers/time?mode=week&date=2028-03-06"
    Then the week grid row "Time capture No ticket · Bread" shows "1:00" on "Tue 07"
    When I open the entries of the week grid row "Time capture No ticket · Bread" on "Tue 07"
    Then the time dialog leads with "Tue 07 Mar 2028 · 2 entries · 1:00 h"
    When I fill entry 1 of the cell with "3:75" described as "Cell first"
    And I apply the entries
    Then entry 1 of the cell has the focus and shows "Enter duration as whole hours or hours:minutes, for example 8, 0:30 or 1:15."
    And "north-lead" of "Time capture" on "2028-03-07" totals 3600 seconds
    When I fill entry 1 of the cell with "1:30" described as "Cell first"
    And I mark entry 1 of the cell as non-billable
    And I add an entry to the cell
    And I fill entry 3 of the cell with "0:20" described as "Cell third"
    And I remove entry 2 of the cell
    Then "north-lead" of "Time capture" on "2028-03-07" totals 3600 seconds
    When I apply the entries
    Then the page shows "Entries saved."
    And the address still shows the week of "2028-03-06"
    And the week grid row "Time capture No ticket · Bread" shows "1:50" on "Tue 07"
    And "north-lead" of "Time capture" on "2028-03-07" totals 6600 seconds

  Scenario: The entries of a cell are edited with the keyboard on a phone
    Given I use a phone-sized screen
    And "north-lead" recorded "0:45" on "2028-03-14" for project "Time capture" described as "Phone first"
    And "north-lead" recorded "0:15" on "2028-03-14" for project "Time capture" described as "Phone second"
    When I visit "/bakers/time?mode=week&date=2028-03-13"
    And I open the entries of the week grid row "Time capture No ticket · Bread" on "Tue 14" with the keyboard
    Then the time dialog fits the screen
    When I remove entry 2 of the cell with the keyboard
    And I type "0:50" into entry 1 of the cell and press Enter
    Then the page shows "Entries saved."
    And the week grid row "Time capture No ticket · Bread" shows "0:50" on "Tue 14"
    And "north-lead" of "Time capture" on "2028-03-14" totals 3000 seconds
    And the page does not scroll sideways

  Scenario: Nobody opens the entries of another person's cell
    Given "north-lead" recorded "0:45" on "2028-03-21" for project "Time capture" described as "Private first"
    And "north-lead" recorded "0:15" on "2028-03-21" for project "Time capture" described as "Private second"
    Given I am logged in as the account "north-member"
    When I visit the entries of "Time capture" on "2028-03-21"
    Then the page is not found or forbidden
    Given I am logged in as the account "south-lead"
    When I visit the entries of "Time capture" on "2028-03-21"
    Then the page is not found or forbidden

  Scenario: A day filtered by project can drop its filters
    When I visit the day "2026-09-07" filtered by project "Time capture"
    Then the address filters by project
    When I clear the filters
    Then the address keeps the day "2026-09-07" without filters

  Scenario: Record time and the week work with the keyboard on a phone
    Given I use a phone-sized screen
    When I visit "/time/add"
    And I record with the keyboard only "0:40" on project "Time capture" dated "2027-01-12" described as "Keyboard entry"
    Then the stored duration for description "Keyboard entry" is 2400 seconds
    And the time entry described as "Keyboard entry" is dated "2027-01-12"
    And the page does not scroll sideways
    When I visit "/time/add"
    And I record with the keyboard only "0:00" on project "Time capture" dated "2027-01-12" described as "Keyboard refused"
    Then the focus is on the "Duration (hours:minutes)" field and its error is announced
    And no time entry is stored with description "Keyboard refused"
    When I visit "/bakers/time?mode=week&date=2027-01-11"
    And I type "0:15" with the keyboard into the week grid row "Time capture No ticket · Bread" on "Wed 13" and save the week with Enter
    Then "north-lead" of "Time capture" on "2027-01-13" totals 900 seconds
    And the page does not scroll sideways

  Scenario: Today's column says so, also on a phone
    Given I use a phone-sized screen
    When I visit "/bakers/time?mode=week"
    Then the week grid marks only today's column as "Today"
    And the page does not scroll sideways
