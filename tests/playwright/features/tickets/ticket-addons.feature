@feature:ticket-addons
Feature: A reviewer shares a ticket's preview through the ticket's Addons card
  A runner runs addons whose messages a person sends from the ticket's
  Addons card, opened from Addons in the ticket header's More menu; a ticket
  whose runner runs no addon offers no Addons. Ports offers one message, Share tunnels, that
  shares every service of the worktree and answers with a Markdown list. The
  conductor is simulated: it answers the inbox message the click left, the
  way a real conductor does in its next tick. Every scenario works on its own
  disposable ticket.

  Scenario: A ticket without conductor shows no addons card
    Given a disposable addons ticket without conductor
    And I am logged in as the account "north-lead"
    When I visit the disposable addons ticket
    Then the ticket page does not offer "Addons"
    And I do not see the addons card

  Scenario: A guest reviewer shares the worktree's services
    Given a disposable addons ticket whose conductor runs the ports addon
    And I am logged in as the account "north-guest"
    When I visit the disposable addons ticket
    And I open the ticket's Addons
    Then the addons card offers "Share tunnels"
    When I click "Share tunnels" in the addons card
    Then a pending "ports.tunnel" message exists
    When the conductor answers it with the shared URL "https://e2e-demo.trycloudflare.com"
    Then the addons card shows the link "https://e2e-demo.trycloudflare.com"

  Scenario: Another requester's newer answer never replaces my own
    Given a disposable addons ticket whose conductor runs the ports addon
    And I am logged in as the account "north-guest"
    When I visit the disposable addons ticket
    And I open the ticket's Addons
    And I click "Share tunnels" in the addons card
    And the conductor answers it with the shared URL "https://reviewer.trycloudflare.com"
    And I am logged in as the account "north-lead"
    When I visit the disposable addons ticket
    And I open the ticket's Addons
    Then I do not see the link "https://reviewer.trycloudflare.com"
    And the addons card shows "You have not sent a message to this addon."

  Scenario: A lead logs in through the Links form and keeps the answer private
    Given a disposable addons ticket whose conductor runs the links addon
    And I am logged in as the account "north-lead"
    When I visit the disposable addons ticket
    And I open the ticket's Addons
    And I open the "Links" tab of the addons card
    Then the addons card offers the "user" choices "Lead in team North" and "Guest in team North"
    When I choose "Lead in team North" as the "user" and press "Log in to the preview" in the addons card
    Then a pending "links.login" message exists
    When the conductor answers "links.login" with the link "https://e2e-demo.trycloudflare.com/login" labelled "Log in to the preview"
    Then the addons card shows the link "https://e2e-demo.trycloudflare.com/login"
    When I am logged in as the account "north-guest"
    And I visit the disposable addons ticket
    And I open the ticket's Addons
    And I open the "Links" tab of the addons card
    Then I do not see the link "https://e2e-demo.trycloudflare.com/login"
    And the addons card shows "You have not sent a message to this addon."

  Scenario: A guest sees the Links tab without its form
    Given a disposable addons ticket whose conductor runs the links addon
    And I am logged in as the account "north-guest"
    When I visit the disposable addons ticket
    And I open the ticket's Addons
    And I open the "Links" tab of the addons card
    Then the addons card shows "You have not sent a message to this addon."
    And the addons card has no "user" field and no "Log in to the preview" button
