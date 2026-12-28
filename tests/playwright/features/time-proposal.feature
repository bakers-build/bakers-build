@time_proposal
Feature: AI proposals are reviewed before anything is booked

  Background:
    Given I am logged in as the account "north-lead"

  Scenario: A proposal books nothing until the employee saves the week
    Given the AI proposes "1:30" on "2026-09-14" and "2:00" on "2026-09-15" for project "Time capture"
    When the AI sends the proposal again
    Then the repeated proposal is refused as already recorded
    When I open the proposal review link
    Then the week grid row "Time capture No ticket · Bread" shows "1:30" on "Mon 14"
    And the week grid row "Time capture No ticket · Bread" on "Mon 14" is marked Proposed
    And the week grid row "Proposed — not yet recorded" reads "3:30" on "Total"
    And the week shows the card "Time proposal for review" marked "Not booked"
    And the overview total is "3:30"
    And "north-lead" of "Time capture" on "2026-09-14" totals 0 seconds
    When I type "1:15" into the week grid row "Time capture No ticket · Bread" on "Mon 14"
    Then the week grid row "Proposed — not yet recorded" reads "1:15" on "Mon 14"
    And the week grid row "Proposed — not yet recorded" reads "3:15" on "Total"
    And the week grid row "Total" reads "3:15" on "Total"
    And the day column "Mon 14" header shows "1:15"
    And the overview total is "3:15"
    And "north-lead" of "Time capture" on "2026-09-14" totals 0 seconds
    When I save the week
    Then the page shows "2 proposed entries recorded"
    And the week grid row "Time capture No ticket · Bread" on "Mon 14" is not marked Proposed
    And "north-lead" of "Time capture" on "2026-09-14" totals 4500 seconds
    And "north-lead" of "Time capture" on "2026-09-15" totals 7200 seconds
    And the proposal is "draft"
    And the week shows the card "This week is not submitted" marked "Draft"
    When I save the week
    Then "north-lead" of "Time capture" on "2026-09-14" totals 4500 seconds
    When I visit "/bakers/time?mode=week&date=2026-09-14"
    Then the week shows the card "This week is not submitted" marked "Draft"
    When I submit the week
    Then the page shows "Week submitted."
    And the proposal is "submitted"
    And the week shows no card

  Scenario: The week compares a proposal with the schedule on a phone
    Given the AI proposes "1:00" on "2027-11-08" and "0:30" on "2027-11-10" for project "Time capture"
    And I set a personal two-hour schedule as "north-lead"
    And I use a phone-sized screen
    When I open the proposal review link
    Then the day column "Mon 08" header shows "of 2:00"
    And the week grid row "Time capture No ticket · Bread" on "Tue 09" is marked a day off
    And the page does not scroll sideways
    When I type "0:15" into the week grid row "Time capture No ticket · Bread" on "Tue 09"
    Then the day column "Tue 09" header shows "0:15"
    And the overview total is "1:45"

  Scenario: A proposed entry is changed and removed in its dialog
    Given the AI proposes "1:00" on "2028-04-03" and "0:30" on "2028-04-04" for project "Time capture"
    When I open the proposal review link
    And I open the details of the week grid row "Time capture No ticket · Bread" on "Mon 03"
    Then the time dialog leads with "Proposed entry"
    And the time dialog marks the entry "Not booked"
    And the time dialog leads with "Source"
    When I fill the proposed entry with "1:15" and apply it
    Then the week grid row "Time capture No ticket · Bread" shows "1:15" on "Mon 03"
    And the week grid row "Time capture No ticket · Bread" on "Mon 03" is marked Proposed
    And "north-lead" of "Time capture" on "2028-04-03" totals 0 seconds
    When I open the details of the week grid row "Time capture No ticket · Bread" on "Mon 03"
    And I remove the proposed entry in its dialog
    Then the week grid row "Time capture No ticket · Bread" shows "" on "Mon 03"
    When the AI sends the proposal again
    Then the repeated proposal is refused as already recorded

  Scenario: Discarding a whole proposal asks first and is final
    Given the AI proposes "1:00" on "2026-09-21" and "0:30" on "2026-10-05" for project "Time capture"
    When I open the week of "2026-09-21"
    Then the proposal card says "1 of them is in this week. 1 entry (0:30 h) is in 5 – 11 Oct and stays proposed until you save that week."
    When I ask to discard the proposal
    Then the dialog says "The 2 proposed entries (1:30 h, Mon 21 Sep – Mon 5 Oct) are removed. Time you recorded yourself stays as it is."
    When I cancel the dialog with the keyboard
    Then the proposal is "proposed"
    When I ask to discard the proposal
    And I confirm discarding the proposal
    Then the page shows "Proposal discarded: 2 proposed entries removed."
    And the proposal is "discarded"
    And no proposed entry of the proposal is left
    And "north-lead" of "Time capture" on "2026-09-21" totals 0 seconds
    And the address still shows the week of "2026-09-21"
    When the AI sends the proposal again
    Then the repeated proposal is refused as already recorded

  Scenario: Saving one day keeps the rest proposed and what was typed there
    Given the AI proposes "1:30" on "2027-03-01" and "2:00" on "2027-03-02" for project "Time capture"
    When I open the week of "2027-03-01"
    Then only the days "Mon 01, Tue 02" offer Save and Discard
    When I type "1:15" into the week grid row "Time capture No ticket · Bread" on "Mon 01"
    And I type "2:45" into the week grid row "Time capture No ticket · Bread" on "Tue 02"
    And I press "Save Mon 01"
    Then the proposal card says "Mon 01 saved: 1 entry, 1:15 h are recorded. The rest stays proposed."
    And the week grid row "Time capture No ticket · Bread" on "Mon 01" is not marked Proposed
    And the week grid row "Time capture No ticket · Bread" shows "2:45" on "Tue 02"
    And the week grid row "Time capture No ticket · Bread" on "Tue 02" is marked Proposed
    And the overview total is "4:00"
    And "north-lead" of "Time capture" on "2027-03-01" totals 4500 seconds
    And "north-lead" of "Time capture" on "2027-03-02" totals 0 seconds
    And the proposal is "proposed"
    When I press "Save Tue 02"
    Then "north-lead" of "Time capture" on "2027-03-02" totals 9900 seconds
    And the proposal is "draft"
    And the week shows the card "This week is not submitted" marked "Draft"

  Scenario: A wrong value stops only the day it stands on
    Given the AI proposes "1:00" on "2027-03-08" and "2:00" on "2027-03-09" for project "Time capture"
    When I open the week of "2027-03-08"
    And I type "25:61" into the week grid row "Time capture No ticket · Bread" on "Tue 09"
    And I press "Save Tue 09"
    Then the page shows "Tue 09 was not saved."
    And the week grid row "Time capture No ticket · Bread" on "Tue 09" shows the error "Enter duration as whole hours or hours:minutes, for example 8, 0:30 or 1:15."
    When I press "Save Mon 08"
    Then "north-lead" of "Time capture" on "2027-03-08" totals 3600 seconds
    And the week grid row "Time capture No ticket · Bread" shows "25:61" on "Tue 09"

  Scenario Outline: A discarded day comes back with Undo on a <size> screen
    Given I use a <size> screen
    And the AI proposes "1:00" on "<first>" and "0:30" on "<second>" for project "Time capture"
    When I open the week of "<first>"
    And I press "Discard <second day>"
    Then the page announces "<second day> discarded · 1 proposed entry, 0:30 h"
    And the page does not scroll sideways
    When I press "Discard <first day>"
    Then the proposal is "discarded"
    When I press "Undo discarding <first day>"
    Then the proposal is "proposed"
    And the week grid row "Time capture No ticket · Bread" shows "1:00" on "<first day>"
    And the week grid row "Time capture No ticket · Bread" on "<first day>" is marked Proposed
    And "north-lead" of "Time capture" on "<first>" totals 0 seconds

    Examples:
      | size        | first      | first day | second     | second day |
      | desktop     | 2027-03-15 | Mon 15    | 2027-03-16 | Tue 16     |
      | phone-sized | 2027-03-22 | Mon 22    | 2027-03-23 | Tue 23     |

  Scenario: Undo never counts time twice
    Given the AI proposes "1:00" on "2027-04-05" and "0:30" on "2027-04-06" for project "Time capture"
    When I open the week of "2027-04-05"
    And I press "Discard Mon 05"
    And "north-lead" recorded "0:20" on "2027-04-05" for project "Time capture" described as "Typed elsewhere"
    And I press "Undo discarding Mon 05"
    Then the page shows "the discarded entries were not restored. Nothing was changed."
    And "north-lead" of "Time capture" on "2027-04-05" totals 1200 seconds

  Scenario: An outdated Submit week says that the week has changed
    Given the AI proposes "1:00" on "2027-05-03" and "0:30" on "2027-05-04" for project "Time capture"
    When I open the week of "2027-05-03"
    And I press "Save Mon 03"
    And I press "Save Tue 04"
    Then the week shows the card "This week is not submitted" marked "Draft"
    When the AI proposes "1:00" on "2027-05-05" and "0:30" on "2027-05-06" for project "Time capture"
    And I submit the week
    Then the page shows "This week has changed since you opened it."
    And the week shows the card "Time proposal for review" marked "Not booked"

  Scenario: Enter in a cell saves the week, not the first day
    Given the AI proposes "1:00" on "2027-04-12" and "0:30" on "2027-04-13" for project "Time capture"
    When I open the week of "2027-04-12"
    And I press Enter in the week grid row "Time capture No ticket · Bread" on "Tue 13"
    Then the page shows "2 proposed entries recorded"
    And the proposal is "draft"

  @nojs
  Scenario: Days and the whole proposal can be handled without JavaScript
    Given I use a phone-sized screen
    And the AI proposes "1:00" on "2027-01-04" and "0:30" on "2027-01-05" for project "Time capture"
    When I open the week of "2027-01-04"
    And I press "Save Mon 04"
    Then "north-lead" of "Time capture" on "2027-01-04" totals 3600 seconds
    When I follow the link "Discard proposal"
    And I press "Discard proposal"
    Then the page shows "Proposal discarded: 1 proposed entry removed."
    And the proposal is "draft"
    And "north-lead" of "Time capture" on "2027-01-04" totals 3600 seconds

  Scenario: The address of a submission leads to its week
    Given the AI proposes "1:00" on "2027-08-02" and "0:30" on "2027-08-16" for project "Time capture"
    When I open the submission canonical
    Then the address still shows the week of "2027-08-02"
    And the week shows the card "Time proposal for review" marked "Not booked"
    When I follow the link "Open 16 – 22 Aug"
    Then the address still shows the week of "2027-08-16"
    And only the days "Mon 16" offer Save and Discard

  Scenario: Nobody else can see or open a proposal
    Given the AI proposes "1:00" on "2026-09-28" and "0:30" on "2026-09-29" for project "Time capture"
    Given I am logged in as the account "north-member"
    When I open the proposal review link
    Then I do not see the text "Proposed"
    When I open the proposed entry dated "2026-09-28"
    Then the page is not found or forbidden

  Scenario: Another employee cannot open a submission canonical
    Given the AI proposes "1:00" on "2026-11-23" and "0:30" on "2026-11-24" for project "Time capture"
    Given I am logged in as the account "north-member"
    When I open the submission canonical
    Then the page is not found or forbidden
