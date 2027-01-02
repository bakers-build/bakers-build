@feature:ticket-detail-tabs
Feature: The ticket page carries Overview, Testing, Comments, Runs and Activity as tabs
  Each tab is its own address under the ticket; Overview is the ticket page
  itself. Testing shows the newest testing instruction; Comments, Runs and
  Activity each list what the reader may view and narrow it with a row of
  links that count each position, so a count always equals the rows its
  position lists.

  Scenario: The ticket page leads with five tabs, Overview current
    Given I am logged in as the account "north-lead"
    When I visit the ticket "BB-142"
    Then the ticket tabs are "Overview, Testing, Comments, Runs, Activity"
    And the tab "Overview" is current
    And the ticket tab "Comments" shows its count apart from the label

  Scenario Outline: Each tab has its own address and is marked current
    Given I am logged in as the account "north-lead"
    And I visit the ticket "BB-142"
    When I follow the ticket tab "<tab>"
    Then the address ends with "/<suffix>"
    And the ticket tab "<tab>" is current
    And the page heading is "Add designbook entity view-mode for bb_ticket"
    And the page header's breadcrumb ends with "BB-142"
    And the page header offers "Edit" and a More menu
    And the ticket tabs are "Overview, Testing, Comments, Runs, Activity"

    Examples:
      | tab      | suffix   |
      | Testing  | testing  |
      | Comments | comments |
      | Runs     | runs     |
      | Activity | activity |

  Scenario: Picking a comment kind lists that kind alone, as many as it counts
    Given I am logged in as the account "north-lead"
    And I visit the ticket "BB-142" tab "comments"
    Then the filter's "All" count equals the listed comments
    And the filter shows each count apart from its label
    When I pick the filter position after "All"
    Then the picked position is current
    And the picked position's count equals the listed comments

  Scenario: A comment is one link to its page, without Delete
    Given I am logged in as the account "north-lead"
    And I visit the ticket "BB-142" tab "comments"
    Then every listed comment leads to its comment and offers no Delete
    When I open the first listed comment
    Then the page shows "Comment"

  Scenario Outline: A replaced comment is closed, opens in place and leads to the newer version
    Given ticket "BB-142" has the plan "First plan text" replaced by "Second plan text"
    And I am logged in as the account "<persona>"
    When I visit the ticket "BB-142" tab "comments"
    Then the filter's "All" count equals the listed comments
    And the replaced comment "First plan text" is closed and shows "north-lead", "Plan" and its time
    When I open the replaced comment "First plan text" by mouse
    Then the replaced comment "First plan text" is open
    When I close and open the replaced comment "First plan text" by keyboard
    Then the replaced comment "First plan text" is open
    When I follow the newer version of the replaced comment "First plan text"
    Then the page shows "Second plan text"

    Examples:
      | persona     |
      | north-lead  |
      | north-guest |

  Scenario: Oldest first lists the comments in the reverse order
    Given I am logged in as the account "north-lead"
    And I visit the ticket "BB-142" tab "comments"
    When I remember the listed comments
    And I pick the order "Oldest first"
    Then the listed comments are the remembered ones reversed

  Scenario: The runs table names step, status, start, duration and tokens
    Given I am logged in as the account "north-lead"
    When I visit the ticket "BB-142" tab "runs"
    Then the runs table has the columns "Step, Status, Started, Duration, Tokens"
    And the filter offers "All, Running, Failed, Done"
    And the filter's "All" count equals the listed runs

  Scenario: A failed run carries its failure line beneath its row
    Given a run of ticket "BB-142" that failed with "PHPUnit: 3 failures"
    And I am logged in as the account "north-lead"
    When I visit the ticket "BB-142" tab "runs?status=failed"
    Then the picked position's count equals the listed runs
    And a run row carries the detail line "PHPUnit: 3 failures"

  Scenario: A running run names its step and offers Cancel run to whom may cancel it
    Given a running run of ticket "BB-142" that started in "working"
    And I am logged in as the account "north-lead"
    When I visit the ticket "BB-142" tab "runs?status=running"
    Then the running run row reads "Working" and offers "Cancel run"
    Given I am logged in as the account "north-guest"
    When I visit the ticket "BB-142" tab "runs?status=running"
    Then the running run row reads "Working" and offers "Open run"

  Scenario: The activity lists the ticket's events by day and narrows to state changes
    Given I am logged in as the account "north-lead"
    When I visit the ticket "BB-142" tab "activity"
    Then the filter offers "All, State, Assignment"
    And the listed activity sits under a day heading
    And every listed activity shows its clock time and no ticket
    When I pick the filter position "State"
    Then the picked position's count equals the listed activities

  Scenario: A guest reads every tab and is offered no edit control
    Given I am logged in as the account "north-guest"
    When I visit the ticket "BB-142" tab "comments"
    Then the ticket tabs are "Overview, Testing, Comments, Runs, Activity"
    And the filter's "All" count equals the listed comments
    And the page header offers no Edit
    When I visit the ticket "BB-142" tab "runs"
    Then the filter's "All" count equals the listed runs
    When I visit the ticket "BB-142" tab "activity"
    Then the filter offers "All, State, Assignment"

  Scenario Outline: A reader outside the ticket's workspace is refused every tab
    Given I am logged in as the account "<persona>"
    When I request the ticket "BB-142" tab "<suffix>" in the workspace "bakers"
    Then the response status is 403

    Examples:
      | persona           | suffix   |
      | no-bakery         | testing  |
      | no-bakery         | comments |
      | no-bakery         | runs     |
      | no-bakery         | activity |
      | south-contributor | testing  |
      | south-contributor | comments |
      | south-contributor | runs     |
      | south-contributor | activity |
