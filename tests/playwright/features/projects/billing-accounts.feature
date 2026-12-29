@feature:billing-accounts
Feature: Managing a project's billing accounts
  A project keeps several billing accounts on its Billing tab, exactly one
  of them the Default. New accounts are created in a dialog. A row opens its
  account's page, which holds Edit, Make default and Archive. The default
  offers no Archive (make another account the default first), and an account
  that tickets link offers no Make default. Only project editors reach the tab
  at all.

  Each scenario works on a project of its own (`a fresh project ... set up
  like ...` deletes and recreates it), so a second run starts from the same
  state as the first and no seeded account is renamed or archived.

  Scenario: A project created in the dialog starts with a default with no External ID
    Given no project is named "Default ledger"
    And I am logged in as "Administrator"
    And I am on the projects screen
    When I open the create-project dialog
    And I fill in "Default ledger" as the project name
    And I pick the group "Bread"
    And I pick the team "Platform Crew"
    And I submit the create-project dialog
    Then the projects list contains "Default ledger"
    And the project "Default ledger" has exactly one active default billing account with external ID ""

  Scenario: An editor creates an account with an External ID, edits and clears it, makes it the default and archives the old one
    Given a fresh project "Ledger editor" set up like "Time capture"
    And I am signed in as a member of the "bakers" workspace
    When I visit the project "Ledger editor"
    And I click the tab "Billing"
    And I click the tab "Overview"
    And I click the tab "Billing"
    Then the tab "Billing" is current
    And the billing account "Ledger editor" is listed as the default
    When I create the billing account "Ledger retainer" with external ID "00123" in the dialog
    Then the billing account "Ledger retainer" is listed without the default mark
    And the row of the billing account "Ledger retainer" shows "Time & materials"
    When I click the row of the billing account "Ledger retainer"
    Then the billing account page offers the actions "Make default, Archive, Edit"
    And the billing account page shows the property "External ID" with "00123"
    When I edit the billing account on its page to external ID "<b>evil</b>"
    Then the billing account page shows the property "External ID" with "<b>evil</b>"
    When I edit the billing account on its page to external ID ""
    Then the billing account page shows the property "External ID" with "—"
    When I make the billing account the default on its page
    Then a toast confirms "Default billing account changed. Existing bookings keep their account."
    And the billing account page offers the actions "Edit"
    When I visit the billing route for the project "Ledger editor"
    Then the billing account "Ledger retainer" is listed as the default
    When I open the billing account "Ledger editor" with the keyboard
    And I archive the billing account on its page
    Then a toast confirms "Billing account archived. Existing bookings keep their account; its tickets use the inherited account."
    And the billing account page offers the actions ""
    When I visit the billing route for the project "Ledger editor"
    Then the archived billing account "Ledger editor" is still listed

  Scenario: The dialog shows the fields of each account type and stores them
    Given a fresh project "Ledger types" set up like "Time capture"
    And I am logged in as the account "north-lead"
    When I visit the billing route for the project "Ledger types"
    And I open the new billing account dialog
    Then the billing account dialog offers the types "Time & materials, Fixed fee, Non-billable" with "Time & materials" chosen
    And the billing account dialog shows the fields "Hourly rate in €"
    And the billing account dialog does not show the fields "Fee in €, Budget in €, Budget resets every month"
    And the billing account dialog explains "Recorded time is billed at the hourly rate."
    When I fill the billing account field "Name" with "Retainer"
    And I fill the billing account field "Hourly rate in €" with "95"
    And I pick "Amount" as "Budget" in the billing account dialog
    Then the billing account dialog shows the fields "Budget in €, Budget resets every month"
    When I fill the billing account field "Budget in €" with "9000"
    And I submit the billing account dialog
    Then the billing account dialog closes with "Billing account created."
    When I click the row of the billing account "Retainer"
    And I open the edit dialog on the billing account page
    Then "Amount" is chosen as "Budget" in the billing account dialog
    And the billing account field "Budget in €" has the value "9000"
    When I pick "Fixed fee" as "Type" in the billing account dialog
    Then the billing account field "Name" has the value "Retainer"
    And the billing account field "Internal hourly rate in €" has the value "95"
    And the billing account dialog does not show the fields "Budget in €"
    And the billing account dialog explains "The fee is ready to bill as one amount"
    When I submit the billing account dialog
    Then the billing account dialog marks the field "Fee in €" as invalid
    When I fill the billing account field "Fee in €" with "1500"
    And I fill the billing account field "Planned billing" with "2027-03-31"
    And I submit the billing account dialog
    Then the billing account dialog closes with "Billing account saved."
    When I open the edit dialog on the billing account page
    Then "Single" is chosen as "Fee" in the billing account dialog
    And the billing account field "Planned billing" has the value "2027-03-31"
    When I pick "Monthly" as "Fee" in the billing account dialog
    Then the billing account dialog explains "Each month is ready to bill once it has ended"
    When I fill the billing account field "Fee per month in €" with "800"
    And I fill the billing account field "First month" with "2027-01"
    And I submit the billing account dialog
    Then the billing account dialog closes with "Billing account saved."
    When I open the edit dialog on the billing account page
    Then the billing account field "Fee per month in €" has the value "800"
    And the billing account field "First month" has the value "2027-01"
    And the billing account field "Last month" is empty
    When I pick "Non-billable" as "Type" in the billing account dialog
    Then the billing account dialog does not show the fields "Fee per month in €, Hourly rate in €"
    And the billing account dialog explains "Time on this account is never billed and has no rate."
    When I pick "Hours" as "Budget" in the billing account dialog
    And I fill the billing account field "Budget in hours" with "20"
    And I fill the billing account field "Name" with "Internal"
    And I submit the billing account dialog
    Then the billing account dialog closes with "Billing account saved."
    When I open the edit dialog on the billing account page
    Then the billing account field "Budget in hours" has the value "20"

  Scenario: Milestones are edited as rows and stored together
    Given a fresh project "Ledger milestones" set up like "Time capture"
    And I am logged in as the account "north-lead"
    When I visit the billing route for the project "Ledger milestones"
    And I open the new billing account dialog
    And I fill the billing account field "Name" with "Relaunch"
    And I pick "Fixed fee" as "Type" in the billing account dialog
    And I pick "Milestones" as "Fee" in the billing account dialog
    Then the billing account dialog explains "The milestone fees are the budget."
    When I add the milestone "Concept" with the fee "1200" and the date "2027-02-28"
    And I add the milestone "Launch" with the fee "2300.50" and the date ""
    Then the milestones add up to "2 milestones · €3,500.50"
    When I set the fee of milestone 2 to "2300"
    Then the milestones add up to "2 milestones · €3,500"
    When I add the milestone "concept" with the fee "1" and the date ""
    And I submit the billing account dialog
    Then milestone 3 says "Milestone concept is listed twice."
    And the focus is on the name of milestone 3
    And the billing account field "Name" has the value "Relaunch"
    When I remove the milestone "concept"
    Then the milestones add up to "2 milestones · €3,500"
    When I submit the billing account dialog
    Then the billing account dialog closes with "Billing account created."
    When I click the row of the billing account "Relaunch"
    And I open the edit dialog on the billing account page
    Then milestone 1 is "Concept" with the fee "1200"
    And milestone 2 is "Launch" with the fee "2300"

  Scenario: A released fee is locked and says why, other fields still save
    Given a fresh project "Ledger locks" set up like "Time capture"
    And I am logged in as the account "north-lead"
    When I visit the billing route for the project "Ledger locks"
    And I open the new billing account dialog
    And I fill the billing account field "Name" with "Released fee"
    And I pick "Fixed fee" as "Type" in the billing account dialog
    And I fill the billing account field "Fee in €" with "1500"
    And I submit the billing account dialog
    Then the billing account dialog closes with "Billing account created."
    Given the single fee of the billing account "Released fee" is released
    When I click the row of the billing account "Released fee"
    And I open the edit dialog on the billing account page
    Then the billing account field "Fee in €" is locked because the fee is released
    When I fill the billing account field "Internal hourly rate in €" with "90"
    And I submit the billing account dialog
    Then the billing account dialog closes with "Billing account saved."
    When I open the edit dialog on the billing account page
    Then the billing account field "Internal hourly rate in €" has the value "90"
    And the billing account field "Fee in €" has the value "1500"

  Scenario: A dialog save the server never answers says so in the dialog
    Given a fresh project "Ledger failure" set up like "Time capture"
    And I am signed in as a member of the "bakers" workspace
    When I visit the billing route for the project "Ledger failure"
    And I open the new billing account dialog
    And I fill the billing account field "Name" with "Lost retainer"
    And the next save on this page fails on the server
    And I submit the billing account dialog
    Then the form says "Not saved. Try again."
    And the billing account dialog shows the fields "Name"

  @nojs
  Scenario: Without JavaScript an editor creates, makes default and archives
    Given a fresh project "Retainer nojs" set up like "Time capture"
    And I am signed in as a member of the "bakers" workspace
    When I visit the billing route for the project "Retainer nojs"
    And I create the billing account "Retainer, no JS" on its own page
    And I click the row of the billing account "Retainer, no JS"
    Then the billing account page offers the actions "Make default, Archive, Edit"
    When I make the billing account the default on its page
    Then the billing account page offers the actions "Edit"
    When I visit the billing route for the project "Retainer nojs"
    And I click the row of the billing account "Retainer nojs"
    And I archive the billing account on its page
    And I visit the billing route for the project "Retainer nojs"
    Then the archived billing account "Retainer nojs" is still listed

  @nojs
  Scenario: Without JavaScript Save shows the fields of a new type first
    Given a fresh project "Types nojs" set up like "Time capture"
    And I am signed in as a member of the "bakers" workspace
    When I visit the billing route for the project "Types nojs"
    And I click the row of the billing account "Types nojs"
    And I open the edit page on the billing account page
    And I choose "Fixed fee" as "Type" on the billing account page
    And I press "Save changes" on the billing account page
    Then the billing account page says "The fee is ready to bill as one amount"
    When I choose "Milestones" as "Fee" on the billing account page
    And I press "Save changes" on the billing account page
    And I add the milestone "Concept" with the fee "1200" and the date ""
    And I press "Save changes" on the billing account page
    Then the billing account page says "Billing account saved."
    When I open the edit page on the billing account page
    Then milestone 1 is "Concept" with the fee "1200"

  Scenario: A denied contributor gets neither the tab nor the face, even after an editor warmed the page
    Given a fresh project "Guarded ledger" set up like "Time capture"
    And I am signed in as a member of the "bakers" workspace
    When I visit the project "Guarded ledger"
    Then the tab "Billing" is offered
    When I request the billing route for the project "Guarded ledger"
    Then the billing route answers 200
    Given I am logged in as the account "north-guest"
    When I visit the project "Guarded ledger"
    Then there is no tab "Billing"
    When I request the billing route for the project "Guarded ledger"
    Then the billing route answers 403
    Given I am logged in as the account "south-lead"
    When I request the billing route for the project "Guarded ledger"
    Then the billing route answers 403

  Scenario: An editor reads an account's page, edits the account there and releases a milestone
    Given a fresh project "Ledger page" set up like "Time capture"
    And the project "Ledger page" has the account "Page milestones" with the milestone fees "Backend: 900, Go-live: 100"
    And I am logged in as the account "north-lead"
    When I visit the page of the billing account "Page milestones"
    Then the billing account page shows the key figure "Ready to bill" with "€0"
    When I edit the billing account on its page to external ID "PO-77"
    Then the billing account page shows the property "External ID" with "PO-77"
    When I release the fee "Backend" on the billing account page
    Then a toast confirms "Fee released."
    And the fee "Backend" offers no release
    And the billing account page shows the key figure "Ready to bill" with "€900"

  Scenario Outline: <account> is denied the accounts and an account's page and sees no price
    Given a fresh project "Guarded page" set up like "Time capture"
    And the project "Guarded page" has the account "Guarded milestones" with the milestone fees "Backend: 900"
    And I am logged in as the account "<account>"
    When I request the page of the billing account "Guarded milestones"
    Then the billing route answers 403
    And the answer shows no price
    When I request the billing route for the project "Guarded page"
    Then the billing route answers 403
    And the answer shows no price

    Examples:
      | account     |
      | north-guest |
      | south-lead  |

  Scenario: An anonymous visitor is sent to sign in
    Given a fresh project "Guarded ledger" set up like "Time capture"
    And I am logged in as "Anonymous"
    When I request the billing route for the project "Guarded ledger"
    Then the billing route redirects to sign-in
