@feature:detail-cards
Feature: An Overview shows the newest activities and leads to all of them
  Project, group, team, machine and runner list their five newest activities on
  the Overview. With more than five, More opens the entity's Activities tab,
  which lists every activity the reader may see.

  Scenario Outline: More on the <entity> Overview opens its Activities tab
    Given I edit a disposable detail world
    And a ticket of the world project moved on without a run
    And the ticket was claimed 6 times at "plan" by a run of the first conductor
    When I open the <entity> detail page
    Then the Activities show 5 entries
    And every activity starts with its ticket and names no System
    When I refresh the Activities
    Then the Activities show 5 entries
    And the document was not reloaded
    When I follow "More" in the "Activities" zone
    Then the tab "Activities" is current
    And the Activities tab lists <all> entries
    And every activity starts with its ticket and names no System
    When I open the ticket of the first activity

    # The ticket's own two activities have no run, so no machine or runner.
    Examples:
      | entity    | all |
      | project   | 8   |
      | group     | 8   |
      | team      | 8   |
      | machine   | 6   |
      | conductor | 6   |

  Scenario: A guest reads the Overview and the Activities tab of a group
    Given I am logged in as the account "north-guest"
    When I open the detail page of fixture "group.home"
    And I request the Activities tab of fixture "group.home"
    Then the Activities tab opens
    And the tab "Activities" is current

  Scenario: A reader of another workspace is refused the Overview and the Activities tab
    Given I am logged in as the account "south-contributor"
    When I request the detail page of fixture "project.home"
    Then the detail page is refused and shows no cards
    When I request the Activities tab of fixture "project.home"
    Then the detail page is refused and shows no cards
