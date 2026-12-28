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

  Scenario: An editor picks a project type and the dialog shows only its fields
    Given a fresh project "Ledger types" set up like "Time capture"
    And I am signed in as a member of the "bakers" workspace
    When I visit the billing route for the project "Ledger types"
    And I open the new billing account dialog
    Then the billing account dialog offers the types "Time & Materials, Fixed Fee, Non-Billable" with "Time & Materials" chosen
    And the billing account dialog shows the fields "Budget, Hourly rate"
    And the billing account dialog does not show the fields "Fixed fee, Budget resets every month"
    When I pick "Fixed Fee" as "Type" in the billing account dialog
    Then the billing account dialog shows the fields "Fixed fee, Hourly rate"
    When I pick "Amount" as "Budget" in the billing account dialog
    Then the billing account dialog shows the fields "Budget amount"
    And the billing account dialog does not show the fields "Budget resets every month"
    When I pick "Hours" as "Budget" in the billing account dialog
    Then the billing account dialog shows the fields "Budget hours, Budget resets every month"
    When I pick "Non-Billable" as "Type" in the billing account dialog
    Then the billing account dialog does not show the fields "Fixed fee, Budget, Budget hours, Hourly rate"
    When I pick "Fixed Fee" as "Type" in the billing account dialog
    And I fill the billing account field "Name" with "Fixed retainer"
    And I submit the billing account dialog
    Then the billing account dialog marks the field "Fixed fee" as invalid
    When I fill the billing account field "Fixed fee" with "1500"
    And I submit the billing account dialog
    Then the billing account dialog closes with "Billing account created."
    When I click the row of the billing account "Fixed retainer"
    And I open the edit dialog on the billing account page
    And I pick "Time & Materials" as "Type" in the billing account dialog
    And I submit the billing account dialog
    Then the billing account dialog closes with "Billing account saved."
    When I open the edit dialog on the billing account page
    And I pick "Fixed Fee" as "Type" in the billing account dialog
    Then the billing account field "Fixed fee" is empty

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
