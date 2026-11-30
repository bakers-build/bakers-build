@feature:group-team-create
Feature: Creating groups and teams through one workspace dialog
  Scenario Outline: Create twice from the real workspace action
    Given I am logged in as the account "fixture-north-creator"
    When I open the "<type>" creation action in "bakers"
    Then the shared creation dialog shows only its identity fields
    When I create two "<type>" entries through the shared dialog
    Then the created entries have the current owner and workspace
    Examples:
      | type  |
      | group |
      | team  |

  Scenario Outline: Reject invalid names, retain input, and recover
    Given I am logged in as "Administrator"
    When I open the "<type>" creation action in "bakers"
    Then the shared creation dialog shows only its identity fields
    When I submit invalid names and then a 255 character name
    Then the created entries have the current owner and workspace
    Examples:
      | type  |
      | group |
      | team  |

  Scenario Outline: Dismissal never creates an entry
    Given I am logged in as the account "fixture-north-creator"
    When I open the "<type>" creation action in "bakers"
    Then cancel, close, and Escape each leave no new entry
    Examples:
      | type  |
      | group |
      | team  |

  # BB-462 F5: this outline used to bundle a LOCAL member with a FOREIGN
  # lead, both denied — correct under the old model, where the implicit
  # `member` rank granted nothing at all. D1 still empties that implicit
  # rank, but the ticket's own AC ("any workspace member may create
  # projects and groups, not only the workspace lead") makes an explicit
  # local `contributor` an ALLOWED case now, so the outline splits: local
  # is its own scenario below, and only the foreign rank stays denied here.
  Scenario: A foreign lead rank does not grant creation
    Given I am logged in as the account "fixture-south-creator"
    Then both create actions and direct routes are denied in "bakers"

  Scenario Outline: A local contributor creates a <type> too
    Given I am logged in as the account "north-contributor"
    When I open the "<type>" creation action in "bakers"
    Then the shared creation dialog shows only its identity fields
    When I create two "<type>" entries through the shared dialog
    Then the created entries have the current owner and workspace
    Examples:
      | type  |
      | group |
      | team  |

  Scenario: A workspace guest gets no create action
    Given I am logged in as the account "north-guest"
    Then both create actions and direct routes are denied in "bakers"

  # BB-462 F5: the confirmed test plan named this scenario as one that "must
  # change" — it assumed the revoked account would remain a `contributor` and
  # keep the right. It does not. Fixture
  # `recipes/bb_e2e/content/og_membership/c6966291-c2b8-5456-86eb-4e8ec44f42f6.yml`
  # gives "fixture-revocable" the `bb_workspace-bb_workspace-lead` role and
  # nothing else, so under D1's emptied implicit `member` rank revoking `lead`
  # leaves the membership carrying no permission at all. The step already
  # revokes exactly what carries the right; it is unchanged on purpose.
  Scenario Outline: Revoking the rank after opening prevents the write
    Given I am logged in as the account "fixture-revocable"
    When I open the "<type>" creation action in "bakers"
    Then revoking the workspace lead rank prevents submission
    Examples:
      | type  |
      | group |
      | team  |
