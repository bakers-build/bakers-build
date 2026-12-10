@feature:review-flow
Feature: Reviewers write private reviews the assignee publishes
  The ticket sidebar holds a Reviews block above Properties. An assigned
  reviewer writes a review from it in a dialog. Every review the viewer may
  see is listed there compactly, as its author and its state widget: the
  current state plus only the transitions this viewer may perform. A draft
  stays with its author and is editable. Submitting hands it to the current
  assignee, who accepts it for every reader or rejects it.
  Other readers see a review only once it is accepted, and see no block
  before that. Being a reviewer grants no right to change the ticket. Every
  scenario works on its own disposable ticket in the seeded workspace: the
  assignee is "north-lead", the reviewer is the read-only guest
  "north-guest", and "fixture-agent" is an ordinary reader of the same
  workspace.

  Background:
    Given a disposable review ticket assigned to "north-lead" with reviewer "north-guest"

  Scenario: A draft stays with its author, editable, until submitted
    Given I am logged in as the account "north-guest"
    When I visit the disposable review ticket
    Then the Reviews block sits above the property rows
    And no review surface is left in the main column
    When I write the review "Chips lose focus" and save it as a draft
    Then the review dialog is closed
    And the Reviews block lists a "Draft" review by "north-guest" offering "Submit"
    Given I am logged in as the account "north-lead"
    When I visit the disposable review ticket
    Then I see no Reviews block
    And I do not see the review "Chips lose focus"
    Given I am logged in as the account "north-guest"
    When I visit the disposable review ticket
    And I change my draft review to "Chips lose focus after Save" and submit it
    Then the review dialog is closed
    And the Reviews block lists a "Submitted" review by "north-guest" offering nothing
    And the review by "north-guest" offers no edit

  Scenario: The review dialogs close without saving
    Given I am logged in as the account "north-guest"
    When I visit the disposable review ticket
    And I start writing a review
    And I close the review dialog by its close control
    Then the review dialog is closed
    When I start writing a review
    And I close the review dialog with Escape
    Then the review dialog is closed
    And the Reviews block lists no review
    When I write the review "Kept draft" and save it as a draft
    And I start editing my draft review and type "Discarded"
    And I close the review dialog by its close control
    Then the review dialog is closed
    When I start editing my draft review and type "Discarded"
    And I close the review dialog with Escape
    Then the review dialog is closed
    And my draft review still reads "Kept draft"

  Scenario: Submitting a draft from its state widget
    Given I am logged in as the account "north-guest"
    When I visit the disposable review ticket
    And I write the review "Submit from the widget" and save it as a draft
    And I press "Submit" on the review by "north-guest"
    Then the Reviews block lists a "Submitted" review by "north-guest" offering nothing

  Scenario: Accepting publishes the review to every reader
    Given "north-guest" submitted the review "Ship it with the empty state"
    And I am logged in as the account "fixture-agent"
    When I visit the disposable review ticket
    Then I see no Reviews block
    And I do not see the review "Ship it with the empty state"
    Given I am logged in as the account "north-lead"
    When I visit the disposable review ticket
    Then the Reviews block lists a "Submitted" review by "north-guest" offering "Accept, Reject"
    When I press "Accept" on the review by "north-guest"
    Then the Reviews block lists a "Accepted" review by "north-guest" offering nothing
    Given I am logged in as the account "fixture-agent"
    When I visit the disposable review ticket
    Then the Reviews block lists a "Accepted" review by "north-guest" offering nothing

  Scenario: Rejecting keeps the review private to its author
    Given "north-guest" submitted the review "Rename every variable"
    And I am logged in as the account "north-lead"
    When I visit the disposable review ticket
    And I press "Reject" on the review by "north-guest"
    Then the Reviews block lists a "Rejected" review by "north-guest" offering nothing
    Given I am logged in as the account "fixture-agent"
    When I visit the disposable review ticket
    Then I see no Reviews block
    And I do not see the review "Rename every variable"
    Given I am logged in as the account "north-guest"
    When I visit the disposable review ticket
    Then the Reviews block lists a "Rejected" review by "north-guest" offering nothing

  Scenario: A user of another workspace cannot reach the ticket or its reviews
    Given "north-guest" submitted the review "Foreign eyes only"
    And I am logged in as the account "south-contributor"
    When I visit the disposable review ticket
    Then the disposable review ticket answers 403 without the review "Foreign eyes only"

  Scenario: Saving yourself as a reviewer offers Write a review without a manual reload
    Given I am logged in as the account "north-lead"
    When I visit the disposable review ticket
    Then I am not offered "Write a review"
    When I select inline "Reviewers" option "north-lead"
    Then I am offered "Write a review" without leaving the page

  Scenario: Reviewer assignment grants no authority over the ticket
    Given I am logged in as the account "north-guest"
    When I visit the disposable review ticket
    Then the Properties block offers no Save
    And I am offered "Write a review"
    When "north-guest" tries to clear the reviewers of the disposable review ticket over JSON:API
    Then that write is refused with status 403
    And the disposable review ticket still has the reviewer "north-guest"

  Scenario: A reviewer finds a ticket ready to test, what is due and how to answer
    Given the disposable review ticket gets a testing instruction
    And I am logged in as the account "north-guest"
    When I visit my Review requests
    Then my Review requests list the disposable review ticket with the badge "ready-to-test"
    And the "Tickets" tab holds the current sub-tab "Review requests"
    When I visit the disposable review ticket
    Then the Your review panel says "Test the result." and links the Testing tab
    When I start writing a review
    Then the review dialog says "it confirms no verdict and authorizes no merge"
    Given I am logged in as the account "north-lead"
    When I visit my Review requests
    Then my Review requests do not list the disposable review ticket
    When I visit the disposable review ticket
    Then I see no Your review panel
