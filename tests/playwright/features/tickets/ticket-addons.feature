@feature:ticket-addons
Feature: A reviewer shares a ticket's preview through the ticket's Addons card
  A runner runs addons whose messages a person sends from the ticket's
  Addons card. Test services (the ports addon) declares the testing extension
  point, so its card sits on the Testing tab, directly below the Reviews block,
  where a reviewer starts; Addons in the ticket header's More menu opens a
  second copy in a dialog. A ticket whose runner runs no addon shows no card and
  offers no Addons. Links declares no extension point, so it shows only in the
  dialog. Test services offers one message, Share services, that
  shares every service of the worktree and answers with a Markdown list under
  Preview links, each protected service with its user and password. Test as
  lets a lead pick a test account and answers with a login link for it. The
  conductor is simulated: it answers the inbox message the click left, the
  way a real conductor does in its next tick. Every scenario works on its own
  disposable ticket.

  Scenario: A ticket without conductor shows no addons card
    Given a disposable addons ticket without conductor
    And I am logged in as the account "north-lead"
    When I visit the disposable addons ticket
    Then the ticket page does not offer "Addons"
    And I do not see the addons card

  Scenario: The Overview shows no Test services card
    Given a disposable addons ticket whose conductor runs the ports addon
    And I am logged in as the account "north-guest"
    When I visit the disposable addons ticket
    Then the page offers neither the "Test services" addon nor "Share services"

  Scenario: A guest reviewer shares the worktree's services
    Given a disposable addons ticket whose conductor runs the ports addon
    And the disposable addons ticket is ready to test
    And I am logged in as the account "north-guest"
    When I visit the disposable addons ticket's Testing tab
    Then the addons card offers "Share services"
    When I click "Share services" in the addons card
    Then a pending "ports.tunnel" message exists
    When the conductor answers it with the shared URL "https://e2e-demo.trycloudflare.com"
    Then the addons card shows the link "https://e2e-demo.trycloudflare.com"

  Scenario: A lead shares a protected service and sees its access
    Given a disposable addons ticket whose conductor runs the ports addon
    And the disposable addons ticket is ready to test
    And I am logged in as the account "north-lead"
    When I visit the disposable addons ticket's Testing tab
    And I click "Share services" in the addons card
    Then a pending "ports.tunnel" message exists
    When the conductor answers "ports.tunnel" with:
      """
      ## Preview links

      - [web](https://protected.trycloudflare.com) — user `qa` · password `s3cret`
      - [mail](https://open.trycloudflare.com)
      """
    Then the addons card shows the link "https://protected.trycloudflare.com"
    And the addons card shows "Preview links"
    And the addons card shows "user qa · password s3cret"
    And the addons card shows the link "https://open.trycloudflare.com"

  Scenario: A lead shares the services from the Addons dialog
    Given a disposable addons ticket whose conductor runs the ports addon
    And I am logged in as the account "north-lead"
    When I visit the disposable addons ticket
    And I open the ticket's Addons
    And I click "Share services" in the addons card
    Then a pending "ports.tunnel" message exists
    When the conductor answers it with the shared URL "https://dialog.trycloudflare.com"
    Then the addons card shows the link "https://dialog.trycloudflare.com"

  Scenario: Another requester's newer answer never replaces my own
    Given a disposable addons ticket whose conductor runs the ports addon
    And the disposable addons ticket is ready to test
    And I am logged in as the account "north-guest"
    When I visit the disposable addons ticket's Testing tab
    And I click "Share services" in the addons card
    And the conductor answers it with the shared URL "https://reviewer.trycloudflare.com"
    And I am logged in as the account "north-lead"
    When I visit the disposable addons ticket's Testing tab
    Then I do not see the link "https://reviewer.trycloudflare.com"
    And the addons card shows "You have not sent a message to this addon."

  Scenario: A stranger cannot open the ticket's addons
    Given a disposable addons ticket whose conductor runs the ports addon
    And I am logged in as the account "no-bakery"
    Then I cannot open the disposable addons ticket

  Scenario: A lead logs in through the Links form in the Addons dialog and keeps the answer private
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

  Scenario: A guest sees Links in the Addons dialog without its form
    Given a disposable addons ticket whose conductor runs the links addon
    And I am logged in as the account "north-guest"
    When I visit the disposable addons ticket
    And I open the ticket's Addons
    And I open the "Links" tab of the addons card
    Then the addons card shows "You have not sent a message to this addon."
    And the addons card has no "user" field and no "Log in to the preview" button

  Scenario: A lead picks a test account and gets its login link
    Given a disposable addons ticket whose conductor runs the test_accounts addon
    And I am logged in as the account "north-lead"
    When I visit the disposable addons ticket
    And I open the ticket's Addons
    And I open the "Test as" tab of the addons card
    And I choose "Northside lead" as the "account" and press "Test as" in the addons card
    Then a pending "test_accounts.test_as" message exists
    When the conductor answers "test_accounts.test_as" with "Test here as Northside lead (`north-lead`) with this login link: [Log in to the preview](https://e2e-demo.trycloudflare.com/login)"
    Then the addons card shows "Test here as Northside lead"
    And the addons card shows the link "https://e2e-demo.trycloudflare.com/login"

  Scenario: A guest sees the Test as tab without its form
    Given a disposable addons ticket whose conductor runs the test_accounts addon
    And I am logged in as the account "north-guest"
    When I visit the disposable addons ticket
    And I open the ticket's Addons
    And I open the "Test as" tab of the addons card
    Then the addons card has no "account" field and no "Test as" button
