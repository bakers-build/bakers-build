@feature:team-members
Feature: Managing a team's members keeps focus and says what happened
  Every action on the team Members tab re-renders the members island only,
  puts focus where the action left the user and confirms its result with a
  toast, spoken once. Adding opens a dialog from the page header's Add member;
  removing asks first, in place. Each action has a keyboard-only variant. `both-bakeries` is a workspace member who is not on Design Crew;
  every scenario removes them again, so the feature is re-runnable.

  Scenario: Adding a member returns focus to Add member and announces it
    Given I am signed in as "north-lead"
    And the team "Design Crew" has no member "both-bakeries"
    And I visit the team "Design Crew" tab "Members"
    When I add the member "both-bakeries"
    Then Add member has focus
    And a toast confirms "Added both-bakeries as Member."
    And the screen reader hears "Added both-bakeries as Member."
    And the document was not reloaded
    And the add dialog does not offer "both-bakeries"
    When I remove the member "both-bakeries"
    Then the members list has no member "both-bakeries"

  # Two people in one submit: Tab takes the highlighted match as a chip and
  # stays in the field; with nothing typed, Tab moves on to the role, Cancel
  # and Add member. `fixture-profile` is a workspace member on no team.
  Scenario: Adding two members with the keyboard only
    Given I am signed in as "north-lead"
    And the team "Design Crew" has no member "both-bakeries"
    And the team "Design Crew" has no member "fixture-profile"
    And I visit the team "Design Crew" tab "Members"
    When I move focus to Add member
    And I press the key "Enter"
    Then the add dialog is open
    When I type the name "both-bakeries"
    And I press the key "Tab"
    And I type the name "fixture-profile"
    And I press the key "Tab"
    And I press the key "Tab"
    And I press the key "Tab"
    And I press the key "Tab"
    And I press the key "Enter"
    Then Add member has focus
    And a toast confirms "Added 2 members as Member."
    And the screen reader hears "Added 2 members as Member."
    And the members list has the member "both-bakeries"
    And the members list has the member "fixture-profile"
    When I remove the member "both-bakeries"
    And I remove the member "fixture-profile"
    Then the members list has no member "both-bakeries"
    And the members list has no member "fixture-profile"

  Scenario: Changing a role keeps focus on that member's role control
    Given I am signed in as "north-lead"
    And the team "Design Crew" has no member "both-bakeries"
    And I visit the team "Design Crew" tab "Members"
    And I add the member "both-bakeries"
    When I pick the role "lead" for the member "both-bakeries"
    Then the member "both-bakeries" shows the role "Lead"
    And the role control of the member "both-bakeries" has focus
    And a toast confirms "both-bakeries is now Lead."
    And the screen reader hears "both-bakeries is now Lead."
    When I remove the member "both-bakeries"
    Then the members list has no member "both-bakeries"

  Scenario: The newest member comes first and a role change keeps the order
    Given I am signed in as "north-lead"
    And the team "Design Crew" has no member "both-bakeries"
    And I visit the team "Design Crew" tab "Members"
    And I add the member "both-bakeries"
    Then the first member is "both-bakeries"
    When I note the order of the members
    And I pick the role "lead" for the member "both-bakeries"
    Then the member "both-bakeries" shows the role "Lead"
    And the members keep the noted order
    When I remove the member "both-bakeries"
    Then the members list has no member "both-bakeries"

  Scenario: Changing a role with the keyboard only
    Given I am signed in as "north-lead"
    And the team "Design Crew" has no member "both-bakeries"
    And I visit the team "Design Crew" tab "Members"
    And I add the member "both-bakeries"
    When I move focus to the role control of the member "both-bakeries"
    And I press the key "Enter"
    And I press the key "ArrowDown"
    And I press the key "Enter"
    Then the member "both-bakeries" shows the role "Lead"
    And the role control of the member "both-bakeries" has focus
    And a toast confirms "both-bakeries is now Lead."
    And the screen reader hears "both-bakeries is now Lead."
    When I remove the member "both-bakeries"
    Then the members list has no member "both-bakeries"

  Scenario: Removing asks first, and Escape cancels back to the remove control
    Given I am signed in as "north-lead"
    And the team "Design Crew" has no member "both-bakeries"
    And I visit the team "Design Crew" tab "Members"
    And I add the member "both-bakeries"
    When I open the remove confirmation for the member "both-bakeries"
    Then a confirmation asks "Remove both-bakeries?"
    And the confirmation Cancel has focus
    When I press the key "Escape"
    Then no confirmation is open
    And the remove control of the member "both-bakeries" has focus
    And the member "both-bakeries" shows the role "Member"
    When I remove the member "both-bakeries"
    Then the members list has no member "both-bakeries"

  Scenario: Removing a member with the keyboard only
    Given I am signed in as "north-lead"
    And the team "Design Crew" has no member "both-bakeries"
    And I visit the team "Design Crew" tab "Members"
    And I add the member "both-bakeries"
    When I move focus to the remove control of the member "both-bakeries"
    And I press the key "Enter"
    Then the confirmation Cancel has focus
    When I press the key "Tab"
    And I press the key "Enter"
    Then the members list has no member "both-bakeries"
    And focus is on a member control or Add member
    And a toast confirms "Removed both-bakeries."
    And the screen reader hears "Removed both-bakeries."
    And the document was not reloaded

  Scenario: A team lead without the workspace rank sees the roster without controls
    Given I am signed in as "fixture-team-lead"
    When I visit the team "North Crew" tab "Members"
    Then the members list offers no controls

  Scenario: A workspace guest sees the roster without controls
    Given I am signed in as "north-guest"
    When I visit the team "Platform Crew" tab "Members"
    Then the members list offers no controls

  Scenario: On a phone every member row still shows the name
    Given I am signed in as "north-lead"
    And I visit the team "Design Crew" tab "Members"
    When I set the viewport to 390 by 844
    Then every member row shows the person's name beside the mark

  Scenario: A role pick the server never answers says so at the list
    Given I am signed in as "north-lead"
    And the team "Design Crew" has no member "both-bakeries"
    And I visit the team "Design Crew" tab "Members"
    And I add the member "both-bakeries"
    When the next save on this page fails on the server
    And I pick the role "lead" for the member "both-bakeries"
    Then the form says "Not saved. Try again."
    When I visit the team "Design Crew" tab "Members"
    Then the member "both-bakeries" shows the role "Member"
    When I remove the member "both-bakeries"
    Then the members list has no member "both-bakeries"
